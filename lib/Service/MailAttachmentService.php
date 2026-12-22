<?php

declare(strict_types=1);

/**
 * Mail-ready bundle assembly for comment-bound attachments (spec FM-03).
 *
 * Loads the comment's attachment rows, resolves each file through
 * AttachmentDeliveryService only (never a path built from DB strings —
 * NN-04), applies the admin size budget, and reports every omission
 * honestly. A disabled policy must never look like "everything was sent":
 * every row lands in `omitted` with reason 'disabled' and zero disk reads.
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\AttachmentMapper;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

final class MailAttachmentService
{
    public const CONFIG_ENABLED = 'email_attachments_enabled';
    public const CONFIG_MAX_TOTAL_BYTES = 'email_attachments_max_total_bytes';
    public const DEFAULT_MAX_TOTAL_BYTES = 8388608;   // 8 MiB
    public const MAX_ALLOWED_TOTAL_BYTES = 26214400;  // 25 MiB
    private const MAX_FILENAME_LENGTH = 180;
    private const MIME_PATTERN = '/^[a-z0-9.+-]+\/[a-z0-9.+-]+$/';

    /** Function refs for the read-side — injectable so tests can spy. */
    /** @var callable(string): int|false */
    private $filesizeFn;
    /** @var callable(string): string|false */
    private $readFn;

    public function __construct(
        private AttachmentMapper $attachmentMapper,
        private AttachmentDeliveryService $deliveryService,
        private IConfig $config,
        private LoggerInterface $logger,
        private string $appName = 'ticketcheck',
        ?callable $filesizeFn = null,
        ?callable $readFn = null,
    ) {
        $this->filesizeFn = $filesizeFn ?? static fn (string $p) => @filesize($p);
        $this->readFn = $readFn ?? static fn (string $p) => @file_get_contents($p);
    }

    /**
     * @return array{
     *   items: list<array{filename: string, mime: string, data: string}>,
     *   omitted: list<array{filename: string, reason: 'too_large'|'unavailable'|'disabled'}>,
     *   totalBytes: int
     * }
     */
    public function forComment(int $ticketId, int $commentId): array
    {
        $rows = $this->attachmentMapper->findByCommentId($commentId);
        // Defense in depth: a merge/re-point race must never attach another
        // ticket's bytes (NN-04).
        $rows = array_values(array_filter(
            $rows,
            static fn ($row): bool => (int)$row->getTicketId() === $ticketId
        ));

        $omitted = [];
        $items = [];
        $totalBytes = 0;

        if (!$this->policyEnabled()) {
            foreach ($rows as $row) {
                $omitted[] = [
                    'filename' => $this->sanitizeFilename((string)$row->getFileName()),
                    'reason' => 'disabled',
                ];
            }
            return ['items' => [], 'omitted' => $omitted, 'totalBytes' => 0];
        }

        $budget = $this->budgetBytes();
        $finfo = $this->openFinfo();
        try {
            foreach ($rows as $row) {
                $name = $this->sanitizeFilename((string)$row->getFileName());

                $path = $this->deliveryService->resolveFilesystemPath($ticketId, $row);
                if ($path === null) {
                    $omitted[] = ['filename' => $name, 'reason' => 'unavailable'];
                    continue;
                }

                $size = ($this->filesizeFn)($path);
                if ($size === false) {
                    $omitted[] = ['filename' => $name, 'reason' => 'unavailable'];
                    continue;
                }

                // Size gate BEFORE the read — never pull bytes we would drop
                // (NN-06). Per-file 10 MiB upload cap stays the hard ceiling.
                if ($size > $budget - $totalBytes) {
                    $omitted[] = ['filename' => $name, 'reason' => 'too_large'];
                    continue;
                }

                $data = ($this->readFn)($path);
                if ($data === false) {
                    // Deleted between size check and read — race is normal.
                    $omitted[] = ['filename' => $name, 'reason' => 'unavailable'];
                    continue;
                }

                // The §13 budget contract is on strlen(data): a file grown
                // between the size gate and the read must not push the
                // bundle over budget — re-check on the actual bytes.
                if (strlen($data) > $budget - $totalBytes) {
                    $omitted[] = ['filename' => $name, 'reason' => 'too_large'];
                    continue;
                }

                $mime = $this->sniffMime($finfo, $data, (string)$row->getMimeType());
                $items[] = ['filename' => $name, 'mime' => $mime, 'data' => $data];
                $totalBytes += strlen($data);
            }
        } finally {
            if (is_resource($finfo) || $finfo instanceof \finfo) {
                finfo_close($finfo);
            }
        }

        return ['items' => $items, 'omitted' => $omitted, 'totalBytes' => $totalBytes];
    }

    /**
     * Policy gate (FM-03/FM-07): disabled when the toggle is off or the
     * configured budget is 0 — both mean "no attachments by mail".
     */
    public function policyEnabled(): bool
    {
        return $this->config->getAppValue($this->appName, self::CONFIG_ENABLED, 'yes') === 'yes'
            && $this->budgetBytes() > 0;
    }

    /** Configured budget in bytes, clamped to the allowed 0–25 MiB range. */
    public function budgetBytes(): int
    {
        $raw = $this->config->getAppValue($this->appName, self::CONFIG_MAX_TOTAL_BYTES, (string)self::DEFAULT_MAX_TOTAL_BYTES);
        if (preg_match('/^-?\d+$/', trim((string)$raw)) !== 1) {
            return self::DEFAULT_MAX_TOTAL_BYTES;
        }
        return max(0, min(self::MAX_ALLOWED_TOTAL_BYTES, (int)trim((string)$raw)));
    }

    /**
     * Mail header/body safe filename (FM-03): no CR/LF/NUL/quotes, basename
     * so a stored relative path can never shape the part name, ≤180 chars.
     */
    private function sanitizeFilename(string $name): string
    {
        $name = str_replace(["\r", "\n", "\0", '"'], '', $name);
        $name = basename(str_replace('\\', '/', $name));
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..') {
            return 'file';
        }
        return mb_strcut($name, 0, self::MAX_FILENAME_LENGTH, 'UTF-8');
    }

    /** @return \finfo|false */
    private function openFinfo(): mixed
    {
        if (!function_exists('finfo_open')) {
            return false;
        }
        return @finfo_open(FILEINFO_MIME_TYPE);
    }

    /**
     * Re-sniff on the loaded bytes; the stored mime_type is only the
     * fallback when finfo is unavailable — a file whose bytes changed after
     * upload must not leave under a stale label (FM-03).
     */
    private function sniffMime(mixed $finfo, string $data, string $stored): string
    {
        if ($finfo !== false && $finfo !== null) {
            $sniffed = finfo_buffer($finfo, $data);
            if (is_string($sniffed)) {
                $normalized = $this->normalizeMime($sniffed);
                if ($normalized !== null) {
                    return $normalized;
                }
            }
        }
        return $this->normalizeMime($stored) ?? 'application/octet-stream';
    }

    private function normalizeMime(string $mime): ?string
    {
        $mime = strtolower(trim($mime));
        return preg_match(self::MIME_PATTERN, $mime) === 1 ? $mime : null;
    }
}
