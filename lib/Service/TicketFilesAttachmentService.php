<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use Psr\Log\LoggerInterface;

/**
 * Actor-scoped Nextcloud Files browsing/copy for ticket attachments.
 * Copies bytes into helpdesk attachment storage; never creates a live reference.
 */
class TicketFilesAttachmentService
{
    public function __construct(
        private readonly IRootFolder $rootFolder,
        private readonly AttachmentUploadService $uploadService,
        private readonly SafeFilenameService $safeFilename,
        private readonly LoggerInterface $logger,
        private readonly ?TicketService $ticketService = null,
    ) {
    }

    /**
     * List a directory in the actor's own Files scope using the companion
     * wire shape. Files are metadata-filtered by size/extension; byte-level
     * MIME validation remains mandatory on attach.
     *
     * @return array{path:string,parent:?string,folders:list<array{name:string,path:string}>,files:list<array{id:int,name:string,mime:string,size:int,path:string}>}
     */
    public function listDirectory(string $userId, string $path = '', int $limit = 200): array
    {
        $limit = max(1, min(200, $limit));
        $folder = $this->resolveFolder($userId, $path);
        $folders = [];
        $files = [];
        foreach ($folder->getDirectoryListing() as $node) {
            $isDir = $node instanceof Folder;
            if (!$isDir && !($node instanceof File)) {
                continue;
            }
            $name = $node->getName();
            if ($name === '' || str_starts_with($name, '.')) {
                continue;
            }
            $relative = $this->relativePath($userId, $node->getPath());
            if ($isDir) {
                $folders[] = ['name' => $name, 'path' => $relative];
                continue;
            }
            $size = (int)$node->getSize();
            if (!$this->uploadService->isFileNameAndSizePotentiallyAllowed($name, $size)) {
                continue;
            }
            $files[] = [
                'id' => (int)$node->getId(),
                'name' => $name,
                'mime' => (string)$node->getMimeType(),
                'size' => $size,
                'path' => $relative,
            ];
        }
        $sorter = static fn(array $a, array $b): int => strnatcasecmp((string)$a['name'], (string)$b['name']);
        usort($folders, $sorter);
        usort($files, $sorter);
        $normalized = $this->normalizePath($path);
        $parent = null;
        if ($normalized !== '') {
            $parts = explode('/', $normalized);
            array_pop($parts);
            $parent = implode('/', $parts);
        }
        return [
            'path' => $normalized,
            'parent' => $parent,
            'folders' => array_slice($folders, 0, $limit),
            'files' => array_slice($files, 0, $limit),
        ];
    }

    /**
     * Strict parser for the form-level `attachment_file_ids` JSON contract.
     * Empty input means no Files copies; malformed JSON, duplicates, non-positive
     * ids, or more than ten entries are validation failures.
     *
     * @return list<int>
     */
    public function parseFileIdsJson(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (!is_string($raw)) {
            throw new \InvalidArgumentException('invalid_attachment_file_ids');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded) === false) {
            throw new \InvalidArgumentException('invalid_attachment_file_ids');
        }
        if (count($decoded) > 10) {
            throw new \InvalidArgumentException('upload_limit_exceeded');
        }
        $out = [];
        foreach ($decoded as $value) {
            if (!is_int($value) || $value < 1 || in_array($value, $out, true)) {
                throw new \InvalidArgumentException('invalid_attachment_file_ids');
            }
            $out[] = $value;
        }
        return $out;
    }

    /**
     * Copy and validate a batch exactly once before any ticket mutation.
     * Count/byte caps include equivalent device uploads supplied by the caller.
     * On any failure every temporary copy made by this method is removed.
     *
     * @param list<int> $fileIds
     * @return list<array{fileId:int,tmpPath:string,originalName:string,size:int,mimeType:string}>
     */
    public function copyBatchToTemp(string $actorUid, array $fileIds, int $existingCount = 0, int $existingBytes = 0): array
    {
        if (count($fileIds) + max(0, $existingCount) > 10) {
            throw new \InvalidArgumentException('upload_limit_exceeded');
        }
        $staged = [];
        $runningBytes = max(0, $existingBytes);
        try {
            foreach ($fileIds as $fileId) {
                $source = $this->resolveReadableAttachmentFile($actorUid, $fileId);
                $copied = $this->copyFileNodeToTemp($source);
                $tmp = (string)$copied['tmpPath'];
                try {
                    if ($runningBytes + (int)$copied['size'] > 25 * 1024 * 1024) {
                        throw new \InvalidArgumentException('upload_limit_exceeded');
                    }
                    $validation = $this->uploadService->validateUploadedFile([
                        'name' => $copied['originalName'],
                        'tmp_name' => $tmp,
                        'size' => $copied['size'],
                    ]);
                    if (!($validation['success'] ?? false)) {
                        throw new \InvalidArgumentException('invalid_attachment');
                    }
                    $runningBytes += (int)$copied['size'];
                    $staged[] = [
                        'fileId' => $fileId,
                        'tmpPath' => $tmp,
                        'originalName' => (string)$validation['originalName'],
                        'size' => (int)$copied['size'],
                        'mimeType' => (string)$validation['mimeType'],
                    ];
                    $tmp = '';
                } finally {
                    if ($tmp !== '' && is_file($tmp)) {
                        @unlink($tmp);
                    }
                }
            }
            return $staged;
        } catch (\Throwable $e) {
            foreach ($staged as $item) {
                if (is_file($item['tmpPath'])) {
                    @unlink($item['tmpPath']);
                }
            }
            throw $e;
        }
    }

    /**
     * Persist a prevalidated copied batch through the workflow-locked attachment
     * path. The batch is all-or-nothing: if any row fails, earlier rows from
     * this batch are compensation-deleted exactly like upload batch failures.
     *
     * @param list<array{fileId:int,tmpPath:string,originalName:string,size:int,mimeType:string}> $staged
     * @return list<\OCA\Ticketcheck\Db\Attachment>
     */
    public function attachBatchToTicket(
        int $ticketId,
        array $staged,
        ?int $commentId,
        ?callable $assertAuthorized,
        bool $requireOpen = false,
        bool $rejectInternalComments = false
    ): array {
        if ($this->ticketService === null) {
            throw new \RuntimeException('files_attach_unavailable');
        }
        $attachments = [];
        $pending = [];
        try {
            foreach ($staged as $item) {
                $tmp = (string)$item['tmpPath'];
                $pending[] = $tmp;
                $attachment = $this->ticketService->addAttachmentFromStoredFile(
                    $ticketId,
                    $tmp,
                    (string)$item['originalName'],
                    (int)$item['size'],
                    (string)$item['mimeType'],
                    $commentId,
                    $requireOpen,
                    $assertAuthorized,
                    $rejectInternalComments
                );
                // Persistence consumed the temp file.
                $pending = array_values(array_filter($pending, static fn(string $path): bool => $path !== $tmp));
                $attachments[] = $attachment;
            }
            return $attachments;
        } catch (\Throwable $e) {
            foreach ($attachments as $attachment) {
                try {
                    $this->ticketService->deleteAttachmentWherever((int)$attachment->getId());
                } catch (\Throwable $cleanup) {
                    $this->logger->error('Files attachment batch compensation delete failed', [
                        'attachment_id' => (int)$attachment->getId(),
                        'ticket_id' => $ticketId,
                        'exception' => $cleanup,
                    ]);
                }
            }
            throw $e;
        } finally {
            foreach ($pending as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    /**
     * Resolve a readable file strictly inside the actor's own Files scope.
     * Inaccessible, foreign, missing, and non-file ids intentionally collapse
     * to uniform InvalidArgumentException keys for callers to map.
     */
    public function resolveReadableAttachmentFile(string $actorUid, int $fileId): File
    {
        if ($fileId < 1) {
            throw new \InvalidArgumentException('files_attach_invalid_file_id');
        }
        $userFolder = $this->rootFolder->getUserFolder($actorUid);
        foreach ($userFolder->getById($fileId) as $candidate) {
            if ($candidate instanceof File && $candidate->isReadable()) {
                return $candidate;
            }
        }
        throw new \InvalidArgumentException('files_attach_not_found');
    }

    /**
     * Copy one actor-readable Files node into ticket attachment storage through
     * the same workflow-locked persistence path as device uploads.
     *
     * The optional authorization assertion is re-executed by TicketService
     * inside the ticket workflow lock; callers use it for role and CAS checks.
     */
    public function attachFileToTicket(
        int $ticketId,
        string $actorUid,
        int $fileId,
        ?int $commentId,
        ?callable $assertAuthorized,
        bool $requireOpen = false,
        bool $rejectInternalComments = false
    ): \OCA\Ticketcheck\Db\Attachment {
        if ($this->ticketService === null) {
            throw new \RuntimeException('files_attach_unavailable');
        }
        // Resolve first so unreadable/foreign ids fail before any ticket mutation.
        $source = $this->resolveReadableAttachmentFile($actorUid, $fileId);
        $copied = $this->copyFileNodeToTemp($source);
        $tmp = (string)$copied['tmpPath'];
        try {
            $validation = $this->uploadService->validateUploadedFile([
                'name' => $copied['originalName'],
                'tmp_name' => $tmp,
                'size' => $copied['size'],
            ]);
            if (!($validation['success'] ?? false)) {
                throw new \InvalidArgumentException('invalid_attachment');
            }
            $attachment = $this->ticketService->addAttachmentFromStoredFile(
                $ticketId,
                $tmp,
                (string)$validation['originalName'],
                (int)$copied['size'],
                (string)$validation['mimeType'],
                $commentId,
                $requireOpen,
                $assertAuthorized,
                $rejectInternalComments
            );
            $tmp = '';
            return $attachment;
        } finally {
            if ($tmp !== '' && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Copy a file selected by numeric Files node id. Lookup is performed inside
     * the actor's user folder (including their visible shares/mounts), so an id
     * for somebody else's private file is indistinguishable from a missing file.
     *
     * @return array{tmpPath:string, originalName:string, size:int, mimeType:string, fileId:int}
     */
    public function copyToTempById(string $userId, int $fileId): array
    {
        if ($fileId < 1) {
            throw new \InvalidArgumentException('files_attach_invalid_file_id');
        }
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $nodes = $userFolder->getById($fileId);
        $node = null;
        foreach ($nodes as $candidate) {
            if ($candidate instanceof File && $candidate->isReadable()) {
                $node = $candidate;
                break;
            }
        }
        if ($node === null) {
            // Uniform opacity: an inaccessible id and a nonexistent id collapse.
            throw new \InvalidArgumentException('files_attach_not_found');
        }
        $copy = $this->copyFileNodeToTemp($node);
        $copy['fileId'] = $fileId;
        return $copy;
    }

    /** @return array{tmpPath:string, originalName:string, size:int, mimeType:string} */
    private function copyFileNodeToTemp(File $node): array
    {
        if (!$node->isReadable()) {
            throw new NotPermittedException('files_attach_not_readable');
        }
        $size = (int)$node->getSize();
        $maxBytes = $this->uploadService->getMaxUploadBytes();
        if ($size > $maxBytes) {
            throw new \InvalidArgumentException('file_too_large');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tc-ncfile-');
        if ($tmp === false) {
            throw new \RuntimeException('tmp_file_failed');
        }
        $stream = $node->fopen('rb');
        if ($stream === false || !is_resource($stream)) {
            @unlink($tmp);
            throw new \RuntimeException('files_attach_read_failed');
        }
        $out = fopen($tmp, 'wb');
        if ($out === false) {
            if (is_resource($stream)) { fclose($stream); }
            @unlink($tmp);
            throw new \RuntimeException('tmp_file_failed');
        }
        try {
            $copiedBytes = stream_copy_to_stream($stream, $out);
        } finally {
            if (is_resource($stream)) { fclose($stream); }
            fclose($out);
        }
        $actualSize = filesize($tmp);
        if ($copiedBytes === false || $actualSize === false || $size < 0 || $copiedBytes !== $size || (int)$actualSize !== $size) {
            @unlink($tmp);
            throw new \RuntimeException('files_attach_read_failed');
        }
        if ((int)$actualSize > $maxBytes) {
            @unlink($tmp);
            throw new \InvalidArgumentException('file_too_large');
        }
        $name = basename((string)$node->getName());
        $name = preg_replace('/[\r\n\x00]/', '', $name) ?? '';
        $name = str_replace(['"', '\\', "'"], '', $name);
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..') {
            $name = 'attachment';
        }
        return [
            'tmpPath' => $tmp,
            'originalName' => $name,
            'size' => (int)$actualSize,
            'mimeType' => (string)$node->getMimeType(),
        ];
    }

    private function resolveFolder(string $userId, string $path): Folder
    {
        $node = $this->resolveNode($userId, $path);
        if (!($node instanceof Folder)) {
            throw new \InvalidArgumentException('files_attach_not_a_directory');
        }
        return $node;
    }

    private function resolveNode(string $userId, string $path): \OCP\Files\Node
    {
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $normalized = $this->normalizePath($path);
        try {
            $node = $normalized === '' ? $userFolder : $userFolder->get($normalized);
        } catch (NotFoundException $e) {
            throw new \InvalidArgumentException('files_attach_not_found');
        }
        // Ownership/scope is enforced by resolving inside the actor's user folder.
        return $node;
    }

    private function normalizePath(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));
        $path = trim($path, '/');
        if ($path === '' || $path === '.') {
            return '';
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                throw new \InvalidArgumentException('files_attach_invalid_path');
            }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    private function relativePath(string $userId, string $absolutePath): string
    {
        $userFolder = $this->rootFolder->getUserFolder($userId);
        $base = rtrim($userFolder->getPath(), '/');
        if ($absolutePath === $base) {
            return '';
        }
        $prefix = $base . '/';
        if (str_starts_with($absolutePath, $prefix)) {
            return substr($absolutePath, strlen($prefix));
        }
        // Fallback: return basename only (should not happen for user-folder nodes).
        return basename($absolutePath);
    }
}
