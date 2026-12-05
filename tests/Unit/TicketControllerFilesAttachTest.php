<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\TicketController;
use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\Comment;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\ActivityEventService;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\DeletionService;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\MergeService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\SafeFilenameService;
use OCA\Ticketcheck\Service\SplitService;
use OCA\Ticketcheck\Service\TicketFilesAttachmentService;
use OCA\Ticketcheck\Service\TicketLinkService;
use OCA\Ticketcheck\Service\TicketNotificationDispatcher;
use OCA\Ticketcheck\Service\TicketService;
use OCA\Ticketcheck\Service\TicketWatcherService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Focused staff Files-attach contract tests for form batches, compensation,
 * reply binding, and the exact singular standalone endpoint.
 */
final class TicketControllerFilesAttachTest extends TestCase
{
    /** @var TicketService&MockObject */
    private TicketService $ticketService;
    /** @var PermissionService&MockObject */
    private PermissionService $permissionService;
    /** @var AttachmentUploadService&MockObject */
    private AttachmentUploadService $attachmentUploadService;
    /** @var TicketFilesAttachmentService&MockObject */
    private TicketFilesAttachmentService $filesAttachments;
    /** @var TicketNotificationDispatcher&MockObject */
    private TicketNotificationDispatcher $notificationDispatcher;
    /** @var IUserSession&MockObject */
    private IUserSession $userSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ticketService = $this->createMock(TicketService::class);
        $this->permissionService = $this->createMock(PermissionService::class);
        $this->attachmentUploadService = $this->createMock(AttachmentUploadService::class);
        $this->filesAttachments = $this->createMock(TicketFilesAttachmentService::class);
        $this->notificationDispatcher = $this->createMock(TicketNotificationDispatcher::class);
        $this->userSession = $this->createMock(IUserSession::class);

        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('canViewHelpdeskOverview')->willReturn(true);
        $this->permissionService->method('canViewTicketWithProjectAccess')->willReturn(true);
        $this->permissionService->method('canEditTicket')->willReturn(true);
        $this->permissionService->method('canMoveTicketToProject')->willReturn(true);
        $this->permissionService->method('canCommentOnTicket')->willReturn(true);
        $this->permissionService->method('canCreateInternalNotes')->willReturn(true);
        $this->permissionService->method('getCurrentUserId')->willReturn('agent1');
        $this->permissionService->method('getCurrentUserEmail')->willReturn('agent@example.com');
        $this->permissionService->method('getCurrentUserDisplayName')->willReturn('Agent');
        $this->attachmentUploadService->method('validateUploadedFilesBatch')->willReturn([
            'success' => true,
            'fileCount' => 0,
            'totalSize' => 0,
        ]);

        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('agent1');
        $this->userSession->method('getUser')->willReturn($user);
    }

    /** @param array<string,mixed> $params */
    private function controller(array $params): TicketController
    {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name, $default = null) => $params[$name] ?? $default
        );
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $key): string => $key);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        return new TicketController(
            'ticketcheck',
            $request,
            $this->ticketService,
            $this->permissionService,
            $this->createMock(MergeService::class),
            $this->createMock(ProjectService::class),
            $this->createMock(DeletionService::class),
            $this->createMock(TicketMapper::class),
            $this->createMock(AttachmentMapper::class),
            $this->createMock(IURLGenerator::class),
            $this->userSession,
            $this->createMock(SafeFilenameService::class),
            $l10nFactory,
            $this->createMock(IConfig::class),
            $this->createMock(IGroupManager::class),
            $this->createMock(IUserManager::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(TicketLinkService::class),
            $this->createMock(TicketWatcherService::class),
            $this->createMock(SplitService::class),
            $this->createMock(ActivityEventService::class),
            $this->attachmentUploadService,
            $this->createMock(LocaleFormatService::class),
            $this->createMock(NavigationContextService::class),
            $this->createMock(FrontEndAssetService::class),
            $this->createMock(AttachmentDeliveryService::class),
            null,
            null,
            null,
            null,
            $this->notificationDispatcher,
            null,
            null,
            null,
            null,
            $this->filesAttachments,
        );
    }

    private function ticket(int $id): Ticket
    {
        $ticket = new Ticket();
        $ticket->setId($id);
        $ticket->setTicketNumber('T-' . $id);
        $ticket->setStatus(Ticket::STATUS_IN_PROGRESS);
        return $ticket;
    }

    private function attachment(int $id, string $name): Attachment
    {
        $attachment = new Attachment();
        $attachment->setId($id);
        $attachment->setFileName($name);
        $attachment->setFileSize(100 + $id);
        return $attachment;
    }

    /** @return list<array{fileId:int,tmpPath:string,originalName:string,size:int,mimeType:string}> */
    private function staged(array $ids): array
    {
        return array_map(static fn (int $id): array => [
            'fileId' => $id,
            'tmpPath' => '/tmp/ticketcheck-staff-test-' . $id,
            'originalName' => 'file-' . $id . '.pdf',
            'size' => 100,
            'mimeType' => 'application/pdf',
        ], $ids);
    }

    /** @return array<string,mixed> */
    private function storeParams(array $extra = []): array
    {
        return array_merge([
            'title' => 'Hello',
            'description' => 'World',
            'customer_id' => null,
            'customer_email' => 'c@example.com',
            'customer_name' => 'Customer',
            'project_id' => null,
            'category' => Ticket::CATEGORY_GENERAL,
            'priority' => Ticket::PRIORITY_NORMAL,
            'assigned_to' => null,
            'status' => 'new',
        ], $extra);
    }

    /** @return array<string,mixed> */
    private function updateParams(array $extra = []): array
    {
        return array_merge([
            'project_id' => null,
            'title' => 'New title',
            'description' => 'Body',
            'category' => Ticket::CATEGORY_GENERAL,
            'priority' => Ticket::PRIORITY_NORMAL,
            'status' => null,
            'assigned_to' => null,
        ], $extra);
    }

    public function testStoreAttachesFilesBatchBeforeSuccess(): void
    {
        $created = $this->ticket(42);
        $this->ticketService->method('createTicket')->willReturn($created);
        $ids = [11, 12];
        $staged = $this->staged($ids);
        $this->filesAttachments->method('parseFileIdsJson')->with('[11,12]')->willReturn($ids);
        $this->filesAttachments->expects(self::once())->method('copyBatchToTemp')
            ->with('agent1', $ids, 0, 0)
            ->willReturn($staged);
        $this->filesAttachments->expects(self::once())->method('attachBatchToTicket')
            ->with(42, $staged, null, self::anything(), false, false)
            ->willReturn([$this->attachment(91, 'file-11.pdf'), $this->attachment(92, 'file-12.pdf')]);

        $response = $this->controller($this->storeParams([
            'attachment_file_ids' => '[11,12]',
        ]))->store();

        self::assertSame(200, $response->getStatus());
        self::assertTrue($response->getData()['success'] ?? false);
        self::assertCount(2, $response->getData()['uploaded_files'] ?? []);
    }

    public function testStoreDeletesTicketWhenFilesBatchFails(): void
    {
        $created = $this->ticket(42);
        $this->ticketService->method('createTicket')->willReturn($created);
        $ids = [11];
        $staged = $this->staged($ids);
        $this->filesAttachments->method('parseFileIdsJson')->willReturn($ids);
        $this->filesAttachments->method('copyBatchToTemp')->willReturn($staged);
        $this->filesAttachments->method('attachBatchToTicket')
            ->willThrowException(new \InvalidArgumentException('invalid_attachment'));
        $this->ticketService->expects(self::once())->method('deleteTicket')->with(42);
        $this->notificationDispatcher->expects(self::never())->method('ticketCreatedFromCurrentActor');

        $response = $this->controller($this->storeParams([
            'attachment_file_ids' => '[11]',
        ]))->store();

        self::assertSame(400, $response->getStatus());
        self::assertSame('file_upload_failed_try_again', $response->getData()['message'] ?? null);
    }

    public function testUpdatePostAttachesFilesBeforeFieldMutation(): void
    {
        $ticket = $this->ticket(55);
        $updated = $this->ticket(55);
        $this->ticketService->method('getActiveTicket')->with(55)->willReturn($ticket);
        $ids = [21];
        $staged = $this->staged($ids);
        $this->filesAttachments->method('parseFileIdsJson')->willReturn($ids);
        $this->filesAttachments->method('copyBatchToTemp')->willReturn($staged);
        $this->filesAttachments->expects(self::once())->method('attachBatchToTicket')
            ->with(55, $staged, null, self::anything(), false, false)
            ->willReturn([$this->attachment(93, 'file-21.pdf')]);
        $this->ticketService->expects(self::once())->method('updateTicket')->willReturn($updated);

        $response = $this->controller($this->updateParams([
            'attachment_file_ids' => '[21]',
        ]))->updatePost(55);

        self::assertSame(200, $response->getStatus());
        self::assertTrue($response->getData()['success'] ?? false);
        self::assertCount(1, $response->getData()['uploaded_files'] ?? []);
    }

    public function testUpdatePostCompensatesFilesWhenFieldMutationFails(): void
    {
        $ticket = $this->ticket(55);
        $this->ticketService->method('getActiveTicket')->with(55)->willReturn($ticket);
        $ids = [21];
        $staged = $this->staged($ids);
        $attachment = $this->attachment(93, 'file-21.pdf');
        $this->filesAttachments->method('parseFileIdsJson')->willReturn($ids);
        $this->filesAttachments->method('copyBatchToTemp')->willReturn($staged);
        $this->filesAttachments->method('attachBatchToTicket')->willReturn([$attachment]);
        $this->ticketService->method('updateTicket')
            ->willThrowException(new \Exception('update failed'));
        $this->ticketService->expects(self::once())->method('deleteAttachmentWherever')->with(93);

        $response = $this->controller($this->updateParams([
            'attachment_file_ids' => '[21]',
        ]))->updatePost(55);

        self::assertSame(400, $response->getStatus());
        self::assertSame('an_error_occurred', $response->getData()['message'] ?? null);
    }

    public function testAddCommentBindsFilesBatchToNewComment(): void
    {
        $ticket = $this->ticket(7);
        $this->ticketService->method('getActiveTicket')->with(7)->willReturn($ticket);
        $comment = new Comment();
        $comment->setId(44);
        $comment->setAuthorName('Agent');
        $comment->setContent('reply');
        $comment->setCreatedAt(new \DateTime('2026-12-05 12:00:00'));
        $this->ticketService->method('addComment')->willReturn($comment);
        $ids = [31, 32];
        $staged = $this->staged($ids);
        $this->filesAttachments->method('parseFileIdsJson')->with('[31,32]')->willReturn($ids);
        $this->filesAttachments->expects(self::once())->method('copyBatchToTemp')
            ->with('agent1', $ids, 0, 0)
            ->willReturn($staged);
        $this->filesAttachments->expects(self::once())->method('attachBatchToTicket')
            ->with(7, $staged, 44, self::anything(), false, false)
            ->willReturn([$this->attachment(94, 'file-31.pdf'), $this->attachment(95, 'file-32.pdf')]);
        $this->notificationDispatcher->expects(self::once())->method('commentAddedFromCurrentActor')
            ->with($ticket, 'Agent', 'reply', false);

        $response = $this->controller([
            'content' => 'reply',
            'attachment_file_ids' => '[31,32]',
        ])->addComment(7);

        self::assertSame(200, $response->getStatus());
        self::assertTrue($response->getData()['success'] ?? false);
        self::assertCount(2, $response->getData()['uploaded_files'] ?? []);
    }

    public function testAddCommentDeletesCommentWhenFilesBatchFails(): void
    {
        $ticket = $this->ticket(7);
        $this->ticketService->method('getActiveTicket')->with(7)->willReturn($ticket);
        $comment = new Comment();
        $comment->setId(44);
        $comment->setCreatedAt(new \DateTime('2026-12-05 12:00:00'));
        $this->ticketService->method('addComment')->willReturn($comment);
        $ids = [31];
        $staged = $this->staged($ids);
        $this->filesAttachments->method('parseFileIdsJson')->willReturn($ids);
        $this->filesAttachments->method('copyBatchToTemp')->willReturn($staged);
        $this->filesAttachments->method('attachBatchToTicket')
            ->willThrowException(new \Exception('storage failed'));
        $this->ticketService->expects(self::once())->method('deleteComment')->with(7, 44);
        $this->notificationDispatcher->expects(self::never())->method('commentAddedFromCurrentActor');

        $response = $this->controller([
            'content' => 'reply',
            'attachment_file_ids' => '[31]',
        ])->addComment(7);

        self::assertSame(400, $response->getStatus());
        self::assertSame('an_error_occurred', $response->getData()['message'] ?? null);
    }

    public function testStandaloneEndpointUsesSingularExactContract(): void
    {
        $ticket = $this->ticket(7);
        $this->ticketService->method('getActiveTicket')->with(7)->willReturn($ticket);
        $attachment = $this->attachment(99, 'chosen.pdf');
        $this->filesAttachments->expects(self::once())->method('attachFileToTicket')
            ->with(7, 'agent1', 55, null, self::anything(), false, false)
            ->willReturn($attachment);

        $response = $this->controller(['fileId' => 55])->attachFileFromNextcloud(7);

        self::assertSame(201, $response->getStatus());
        $data = $response->getData();
        self::assertTrue($data['success'] ?? false);
        self::assertSame('file_uploaded', $data['message'] ?? null);
        self::assertSame(['id' => 99, 'fileName' => 'chosen.pdf', 'fileSize' => 199], $data['attachment'] ?? null);
    }

    public function testStandaloneEndpointRejectsInvalidFileIdBeforeLookup(): void
    {
        $ticket = $this->ticket(7);
        $this->ticketService->method('getActiveTicket')->with(7)->willReturn($ticket);
        $this->filesAttachments->expects(self::never())->method('attachFileToTicket');

        $response = $this->controller(['fileId' => 0])->attachFileFromNextcloud(7);

        self::assertSame(422, $response->getStatus());
        self::assertSame('invalid_file_id', $response->getData()['error_code'] ?? null);
    }
}
