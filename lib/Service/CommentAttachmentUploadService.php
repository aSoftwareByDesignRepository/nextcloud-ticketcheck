<?php

declare(strict_types=1);

/**
 * Shared persist helper for comment-bound `attachments[]` uploads (FM-06).
 *
 * Extracted from CustomerPortalController::handleMultipleReplyFileUploads so
 * the staff reply (TicketController::addComment) and the portal reply use
 * ONE implementation. Callers batch-validate via
 * AttachmentUploadService::validateUploadedFilesBatch BEFORE any mutation;
 * this helper only persists. Fails closed: every UPLOAD_ERR_OK file must
 * persist and the count must reach $expectedCount — partial rows are
 * compensation-deleted before the error propagates, so a failed batch never
 * leaves a half-attached comment behind.
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use Psr\Log\LoggerInterface;

final class CommentAttachmentUploadService
{
    public function __construct(
        private AttachmentUploadService $attachmentUploadService,
        private TicketService $ticketService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Persist the already batch-validated `attachments[]` upload set bound
     * to a comment, inside the same workflow-locked unit per file.
     *
     * @param array $files the $_FILES['attachments'] superglobal entry
     * @param int $expectedCount number of UPLOAD_ERR_OK files already batch-validated
     * @param callable(\OCA\Ticketcheck\Db\Ticket):void $assertAuthorized
     * @param null|callable(\Throwable):bool $isTicketNotFound exceptions that
     *        must propagate unchanged (uniform-404 collapse) instead of
     *        becoming an upload failure
     * @return list<array{id: int, fileName: string, fileSize: int|string}>
     */
    public function persistPendingCommentUploads(
        int $ticketId,
        int $commentId,
        array $files,
        int $expectedCount,
        bool $requireOpen,
        callable $assertAuthorized,
        bool $rejectInternalComments,
        ?callable $isTicketNotFound = null,
    ): array {
        $uploadedFiles = [];
        if (!is_array($files['name'] ?? null)) {
            throw new \InvalidArgumentException('file_upload_failed_try_again');
        }

        try {
            $fileCount = count($files['name']);
            for ($i = 0; $i < $fileCount; $i++) {
                if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                try {
                    $fileData = [
                        'name' => $files['name'][$i],
                        'type' => $files['type'][$i],
                        'tmp_name' => $files['tmp_name'][$i],
                        'error' => $files['error'][$i],
                        'size' => $files['size'][$i]
                    ];

                    $validation = $this->attachmentUploadService->validateUploadedFile($fileData);
                    if (($validation['success'] ?? false) !== true) {
                        throw new \InvalidArgumentException('file_upload_failed_try_again');
                    }

                    $mimeType = (string)($validation['mimeType'] ?? '');
                    $originalName = (string)($validation['originalName'] ?? '');
                    if ($mimeType === '' || $originalName === '') {
                        throw new \InvalidArgumentException('file_upload_failed_try_again');
                    }

                    $attachment = $this->ticketService->addAttachmentFromUploadedFile(
                        $ticketId,
                        (string)$fileData['tmp_name'],
                        $originalName,
                        (int)$fileData['size'],
                        $mimeType,
                        $commentId,
                        $requireOpen,
                        $assertAuthorized,
                        $rejectInternalComments
                    );

                    $uploadedFiles[] = [
                        'id' => (int)$attachment->getId(),
                        'fileName' => (string)$attachment->getFileName(),
                        'fileSize' => $attachment->getFileSize(),
                    ];
                } catch (\InvalidArgumentException $e) {
                    throw $e;
                } catch (\Exception $e) {
                    // Uniform-404 collapse must propagate unchanged — wrapping
                    // it as an upload failure would leak the distinction.
                    if ($isTicketNotFound !== null && $isTicketNotFound($e)) {
                        throw $e;
                    }
                    $this->logger->warning('Comment attachment upload failed', [
                        'ticket_id' => $ticketId,
                        'comment_id' => $commentId,
                        'file' => $files['name'][$i] ?? 'unknown',
                        'exception' => $e,
                    ]);
                    throw new \InvalidArgumentException('file_upload_failed_try_again', 0, $e);
                }
            }

            if (count($uploadedFiles) < $expectedCount) {
                throw new \InvalidArgumentException('file_upload_failed_try_again');
            }

            return $uploadedFiles;
        } catch (\Throwable $e) {
            // Match portal parity: compensate on any failure mode (Error
            // included), not only InvalidArgumentException.
            $this->compensate($ticketId, $uploadedFiles);
            throw $e;
        }
    }

    /**
     * Best-effort delete of attachment rows created in this batch.
     *
     * @param list<array{id?: int}> $uploadedFiles
     */
    private function compensate(int $ticketId, array $uploadedFiles): void
    {
        foreach ($uploadedFiles as $file) {
            $attachmentId = (int)($file['id'] ?? 0);
            if ($attachmentId <= 0) {
                continue;
            }
            try {
                // Merge-safe: the row may already live on the survivor.
                $this->ticketService->deleteAttachmentWherever($attachmentId);
            } catch (\Throwable $cleanup) {
                $this->logger->error('Comment attachment batch compensation delete failed', [
                    'ticket_id' => $ticketId,
                    'attachment_id' => $attachmentId,
                    'exception' => $cleanup,
                ]);
            }
        }
    }
}
