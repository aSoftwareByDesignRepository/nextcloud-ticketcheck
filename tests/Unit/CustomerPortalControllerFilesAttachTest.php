<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Theming\Service\ThemesService;
use OCA\Ticketcheck\Controller\CustomerPortalController;
use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\Comment;
use OCA\Ticketcheck\Db\KBArticleMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCA\Ticketcheck\Service\GuestLayoutParamsProvider;
use OCA\Ticketcheck\Service\GuestPasswordPolicyService;
use OCA\Ticketcheck\Service\GuestPortalPageService;
use OCA\Ticketcheck\Service\HtmlSanitizerService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\PortalTicketListFilterService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\SafeFilenameService;
use OCA\Ticketcheck\Service\SurveyService;
use OCA\Ticketcheck\Service\TicketFilesAttachmentService;
use OCA\Ticketcheck\Service\TicketLinkService;
use OCA\Ticketcheck\Service\TicketService;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Focused portal Files-attach contract tests: eligibility before lookup,
 * form batch wiring, and compensation of the just-created comment/ticket.
 */
final class CustomerPortalControllerFilesAttachTest extends TestCase
{
    /** @var TicketService&MockObject */
    private TicketService $ticketService;
    /** @var PermissionService&MockObject */
    private PermissionService $permissionService;
    /** @var AttachmentUploadService&MockObject */
    private AttachmentUploadService $attachmentUploadService;
    /** @var TicketMapper&MockObject */
    private TicketMapper $ticketMapper;
    /** @var NavigationContextService&MockObject */
    private NavigationContextService $navigationContext;
    /** @var TicketFilesAttachmentService&MockObject */
    private TicketFilesAttachmentService $filesAttachments;
    /** @var IUserSession&MockObject */
    private IUserSession $userSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ticketService = $this->createMock(TicketService::class);
        $this->permissionService = $this->createMock(PermissionService::class);
        $this->attachmentUploadService = $this->createMock(AttachmentUploadService::class);
        $this->ticketMapper = $this->createMock(TicketMapper::class);
        $this->navigationContext = $this->createMock(NavigationContextService::class);
        $this->filesAttachments = $this->createMock(TicketFilesAttachmentService::class);
        $this->userSession = $this->createMock(IUserSession::class);

        $this->ticketService->method('withGuestActivityGate')->willReturnCallback(
            static fn (string $userId, callable $callback) => $callback()
        );
        $this->ticketService->method('countRecentPortalActionsByUser')->willReturn(0);
        $this->permissionService->method('checkRateLimit')->willReturn(true);
        $this->attachmentUploadService->method('validateUploadedFilesBatch')->willReturn([
            'success' => true,
            'fileCount' => 0,
            'totalSize' => 0,
        ]);
    }

    private function buildController(IRequest $request): CustomerPortalController
    {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $key): string => $key);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);
        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRoute')->willReturn('/portal/tickets/9');

        return new CustomerPortalController(
            'ticketcheck',
            $request,
            $this->ticketService,
            $this->permissionService,
            $this->createMock(ProjectService::class),
            $this->ticketMapper,
            $this->createMock(KBArticleMapper::class),
            $this->createMock(AttachmentMapper::class),
            $urlGenerator,
            $this->userSession,
            $this->createMock(IGroupManager::class),
            $this->createMock(IUserManager::class),
            $this->createMock(ThemesService::class),
            $this->createMock(\OCP\ISession::class),
            $this->createMock(EmailPreferencesService::class),
            $this->createMock(SafeFilenameService::class),
            $this->createMock(IConfig::class),
            $l10nFactory,
            $this->createMock(HtmlSanitizerService::class),
            $this->createMock(IMailer::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(GuestLayoutParamsProvider::class),
            $this->createMock(SurveyService::class),
            $this->createMock(TicketLinkService::class),
            $this->attachmentUploadService,
            $this->navigationContext,
            $this->createMock(GuestPortalPageService::class),
            new GuestPasswordPolicyService(),
            new PortalTicketListFilterService(),
            new AttachmentDeliveryService($this->createMock(IConfig::class), new SafeFilenameService()),
            null,
            null,
            null,
            null,
            $this->filesAttachments,
        );
    }

    /** @param array<string,mixed> $params */
    private function request(array $params): IRequest
    {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name, $default = null) => $params[$name] ?? $default
        );
        return $request;
    }

    private function useAuthenticatedRequester(string $uid = 'alice'): void
    {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn($uid);
        $this->userSession->method('getUser')->willReturn($user);
        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('getCurrentUserId')->willReturn($uid);
        $this->permissionService->method('getCurrentUserDisplayName')->willReturn('Alice');
        $this->permissionService->method('getCurrentUserEmail')->willReturn('alice@example.com');
        $this->permissionService->method('isRequesterGroupMember')->with($uid)->willReturn(true);
        $this->permissionService->method('canUsePortalFilesPicker')->willReturn(true);
    }

    private function ticket(int $id = 7): Ticket
    {
        $ticket = new Ticket();
        $ticket->setId($id);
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
            'tmpPath' => '/tmp/ticketcheck-test-' . $id,
            'originalName' => 'file-' . $id . '.pdf',
            'size' => 100,
            'mimeType' => 'application/pdf',
        ], $ids);
    }

    public function testGuestReplyFilesIdsDeniedBeforeAnyFilesLookup(): void
    {
        $this->permissionService->method('isGuest')->willReturn(true);
        $this->permissionService->method('canPortalViewTicket')->willReturn(true);
        $this->permissionService->method('canUsePortalFilesPicker')->willReturn(false);
        $ticket = $this->ticket();
        $this->ticketMapper->method('find')->with(7)->willReturn($ticket);
        $this->ticketService->method('getActiveTicket')->with(7)->willReturn($ticket);
        $this->filesAttachments->method('parseFileIdsJson')->willReturn([55]);
        $this->filesAttachments->expects(self::never())->method('copyBatchToTemp');
        $this->ticketService->expects(self::never())->method('addComment');

        $response = $this->buildController($this->request([
            'comment' => 'reply',
            'attachment_file_ids' => '[55]',
        ]))->addReply(7);

        self::assertSame(403, $response->getStatus());
        self::assertSame('files_attach_requires_account', $response->getData()['error_code'] ?? null);
    }

    public function testGuestCreateFilesIdsDeniedBeforeAnyFilesLookup(): void
    {
        $this->permissionService->method('isGuest')->willReturn(true);
        $this->permissionService->method('canUsePortalFilesPicker')->willReturn(false);
        $this->navigationContext->method('canGuestCreateTicket')->willReturn(true);
        $this->filesAttachments->method('parseFileIdsJson')->willReturn([55]);
        $this->filesAttachments->expects(self::never())->method('copyBatchToTemp');
        $this->ticketService->expects(self::never())->method('createTicket');

        $response = $this->buildController($this->request([
            'title' => 'Help',
            'description' => 'Please help',
            'attachment_file_ids' => '[55]',
        ]))->storeTicket();

        self::assertSame(403, $response->getStatus());
        self::assertSame('files_attach_requires_account', $response->getData()['error_code'] ?? null);
    }

    public function testAuthenticatedReplyAttachesFilesBatchToNewComment(): void
    {
        $this->useAuthenticatedRequester('alice');
        $this->permissionService->method('canPortalViewTicket')->willReturn(true);
        $ticket = $this->ticket();
        $this->ticketMapper->method('find')->with(7)->willReturn($ticket);
        $this->ticketService->method('getActiveTicket')->with(7)->willReturn($ticket);
        $this->ticketService->method('isTicketOpenForWorkflow')->willReturn(true);

        $comment = new Comment();
        $comment->setId(44);
        $this->ticketService->method('addComment')->willReturn($comment);
        $ids = [11, 12];
        $staged = $this->staged($ids);
        $this->filesAttachments->method('parseFileIdsJson')->with('[11,12]')->willReturn($ids);
        $this->filesAttachments->expects(self::once())->method('copyBatchToTemp')
            ->with('alice', $ids, 0, 0)
            ->willReturn($staged);
        $this->filesAttachments->expects(self::once())->method('attachBatchToTicket')
            ->with(7, $staged, 44, self::anything(), true, true)
            ->willReturn([$this->attachment(91, 'file-11.pdf'), $this->attachment(92, 'file-12.pdf')]);

        $response = $this->buildController($this->request([
            'comment' => 'reply',
            'attachment_file_ids' => '[11,12]',
        ]))->addReply(7);

        self::assertSame(200, $response->getStatus());
        self::assertTrue($response->getData()['success'] ?? false);
        self::assertCount(2, $response->getData()['uploaded_files'] ?? []);
    }

    public function testAuthenticatedReplyDeletesCommentWhenFilesBatchFails(): void
    {
        $this->useAuthenticatedRequester('alice');
        $this->permissionService->method('canPortalViewTicket')->willReturn(true);
        $ticket = $this->ticket();
        $this->ticketMapper->method('find')->with(7)->willReturn($ticket);
        $this->ticketService->method('getActiveTicket')->with(7)->willReturn($ticket);
        $this->ticketService->method('isTicketOpenForWorkflow')->willReturn(true);

        $comment = new Comment();
        $comment->setId(44);
        $this->ticketService->method('addComment')->willReturn($comment);
        $ids = [11];
        $staged = $this->staged($ids);
        $this->filesAttachments->method('parseFileIdsJson')->willReturn($ids);
        $this->filesAttachments->method('copyBatchToTemp')->willReturn($staged);
        $this->filesAttachments->method('attachBatchToTicket')
            ->willThrowException(new \Error('storage engine failed'));
        $this->ticketService->expects(self::once())->method('deleteComment')->with(7, 44);

        $response = $this->buildController($this->request([
            'comment' => 'reply',
            'attachment_file_ids' => '[11]',
        ]))->addReply(7);

        self::assertSame(400, $response->getStatus());
        self::assertSame('an_error_occurred', $response->getData()['error'] ?? null);
    }

    public function testAuthenticatedCreateAttachesFilesBatchBeforeSuccess(): void
    {
        $this->useAuthenticatedRequester('alice');
        $created = $this->ticket(9);
        $this->ticketService->method('createTicket')->willReturn($created);
        $ids = [21];
        $staged = $this->staged($ids);
        $this->filesAttachments->method('parseFileIdsJson')->with('[21]')->willReturn($ids);
        $this->filesAttachments->expects(self::once())->method('copyBatchToTemp')
            ->with('alice', $ids, 0, 0)
            ->willReturn($staged);
        $this->filesAttachments->expects(self::once())->method('attachBatchToTicket')
            ->with(9, $staged, null, self::anything(), false, true)
            ->willReturn([$this->attachment(93, 'file-21.pdf')]);

        $response = $this->buildController($this->request([
            'title' => 'Help',
            'description' => 'Please help',
            'attachment_file_ids' => '[21]',
        ]))->storeTicket();

        self::assertSame(200, $response->getStatus());
        self::assertTrue($response->getData()['success'] ?? false);
        self::assertCount(1, $response->getData()['uploaded_files'] ?? []);
    }

    public function testAuthenticatedCreateDeletesTicketWhenFilesBatchFails(): void
    {
        $this->useAuthenticatedRequester('alice');
        $created = $this->ticket(9);
        $this->ticketService->method('createTicket')->willReturn($created);
        $ids = [21];
        $staged = $this->staged($ids);
        $this->filesAttachments->method('parseFileIdsJson')->willReturn($ids);
        $this->filesAttachments->method('copyBatchToTemp')->willReturn($staged);
        $this->filesAttachments->method('attachBatchToTicket')
            ->willThrowException(new \Error('storage engine failed'));
        $this->ticketService->expects(self::once())->method('deleteTicket')->with(9);

        $response = $this->buildController($this->request([
            'title' => 'Help',
            'description' => 'Please help',
            'attachment_file_ids' => '[21]',
        ]))->storeTicket();

        self::assertSame(400, $response->getStatus());
        self::assertSame('an_error_occurred', $response->getData()['error'] ?? null);
    }
}
