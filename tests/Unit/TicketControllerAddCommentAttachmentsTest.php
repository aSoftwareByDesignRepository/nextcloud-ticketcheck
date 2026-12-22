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
use OCA\Ticketcheck\Service\CommentAttachmentUploadService;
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
 * FM-06 (email-attachment-fidelity): the staff reply is ONE request —
 * comment + device files + deferred notification that carries the files.
 * The reply JSON surfaces `mail_attachments` so a partial delivery can
 * never look like a bare success.
 */
class TicketControllerAddCommentAttachmentsTest extends TestCase
{
	/** @var IRequest&MockObject */
	private $request;
	/** @var TicketService&MockObject */
	private $ticketService;
	/** @var PermissionService&MockObject */
	private $permissionService;
	/** @var TicketMapper&MockObject */
	private $ticketMapper;
	/** @var AttachmentUploadService&MockObject */
	private $attachmentUploadService;
	private CommentAttachmentUploadService $commentAttachmentUploads;
	/** @var TicketFilesAttachmentService&MockObject */
	private $filesAttachments;
	/** @var TicketNotificationDispatcher&MockObject */
	private $notificationDispatcher;
	/** @var ActivityEventService&MockObject */
	private $activityEventService;
	/** @var IUserSession&MockObject */
	private $userSession;
	private TicketController $controller;

	protected function setUp(): void
	{
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->ticketService = $this->createMock(TicketService::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->ticketMapper = $this->createMock(TicketMapper::class);
		$this->attachmentUploadService = $this->createMock(AttachmentUploadService::class);
		// Final class — the real service over mocked storage collaborators.
		$this->commentAttachmentUploads = new CommentAttachmentUploadService(
			$this->attachmentUploadService,
			$this->ticketService,
			$this->createMock(LoggerInterface::class),
		);
		$this->filesAttachments = $this->createMock(TicketFilesAttachmentService::class);
		$this->notificationDispatcher = $this->createMock(TicketNotificationDispatcher::class);
		$this->activityEventService = $this->createMock(ActivityEventService::class);
		$this->userSession = $this->createMock(IUserSession::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $key): string => $key);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->with('ticketcheck')->willReturn($l10n);

		$this->controller = new TicketController(
			'ticketcheck',
			$this->request,
			$this->ticketService,
			$this->permissionService,
			$this->createMock(MergeService::class),
			$this->createMock(ProjectService::class),
			$this->createMock(DeletionService::class),
			$this->ticketMapper,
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
			$this->activityEventService,
			$this->attachmentUploadService,
			$this->createMock(LocaleFormatService::class),
			$this->createMock(NavigationContextService::class),
			$this->createMock(FrontEndAssetService::class),
			new AttachmentDeliveryService($this->createMock(IConfig::class), new SafeFilenameService()),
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
			null,
			$this->commentAttachmentUploads,
		);
	}

	protected function tearDown(): void
	{
		unset($_FILES['attachments']);
		parent::tearDown();
	}

	private function authorizeComment(bool $internalAllowed = false): Ticket
	{
		$ticket = new Ticket();
		$ticket->setId(39);
		$this->ticketService->method('getActiveTicket')->with(39)->willReturn($ticket);
		$this->permissionService->method('canViewTicketWithProjectAccess')->with($ticket)->willReturn(true);
		$this->permissionService->method('canCommentOnTicket')->with($ticket)->willReturn(true);
		$this->permissionService->method('canCreateInternalNotes')->willReturn($internalAllowed);
		$this->permissionService->method('getCurrentUserId')->willReturn('agent1');
		return $ticket;
	}

	private function makeSavedComment(int $id = 77): Comment
	{
		$comment = new Comment();
		$comment->setId($id);
		$comment->setAuthorName('Agent');
		$comment->setContent('reply body');
		$comment->setCreatedAt(new \DateTime('2026-12-21 12:00:00'));
		return $comment;
	}

	private function stubDeviceUploads(array $validation): void
	{
		$_FILES['attachments'] = [
			'name' => ['a.png'],
			'type' => ['image/png'],
			'tmp_name' => ['/tmp/phpfake1'],
			'error' => [UPLOAD_ERR_OK],
			'size' => [100],
		];
		$this->attachmentUploadService->method('validateUploadedFilesBatch')->willReturn($validation);
	}

	public function testMultipartReplyDefersDispatchAndReturnsMailAttachments(): void
	{
		$this->authorizeComment();
		$this->stubDeviceUploads(['success' => true, 'fileCount' => 1, 'totalSize' => 100]);
		$this->filesAttachments->method('parseFileIdsJson')->willReturn([]);

		$this->request->method('getParam')->willReturnCallback(static function (string $key, $default = null) {
			return match ($key) {
				'content' => 'reply body',
				'is_internal' => false,
				'attachment_file_ids' => null,
				default => $default,
			};
		});

		// Notification must be deferred so the persisted files are already
		// rows on the comment when the mail bundle is assembled.
		$this->ticketService->expects(self::once())
			->method('addComment')
			->with(39, 'reply body', false, false, self::anything(), null, true)
			->willReturn($this->makeSavedComment());

		$this->attachmentUploadService->method('validateUploadedFile')
			->willReturn(['success' => true, 'mimeType' => 'image/png', 'originalName' => 'a.png']);
		$savedAttachment = new Attachment();
		$savedAttachment->setId(501);
		$savedAttachment->setTicketId(39);
		$savedAttachment->setCommentId(77);
		$savedAttachment->setFileName('a.png');
		$savedAttachment->setFileSize(100);
		$this->ticketService->expects(self::once())
			->method('addAttachmentFromUploadedFile')
			->with(39, '/tmp/phpfake1', 'a.png', 100, 'image/png', 77)
			->willReturn($savedAttachment);

		$this->notificationDispatcher->expects(self::once())
			->method('commentAddedFromCurrentActor')
			->with(self::isInstanceOf(Ticket::class), 'Agent', 'reply body', false, 77)
			->willReturnCallback(
				static function ($ticket, $author, $content, $isCustomer, $commentId, &$report): void {
					$report = ['included' => ['a.png'], 'omitted' => []];
				}
			);

		$response = $this->controller->addComment(39);

		self::assertSame(200, $response->getStatus());
		$data = $response->getData();
		self::assertTrue($data['success']);
		self::assertSame([['id' => 501, 'fileName' => 'a.png', 'fileSize' => 100]], $data['uploaded_files']);
		self::assertSame(['included' => ['a.png'], 'omitted' => []], $data['mail_attachments']);
	}

	public function testAttachmentPersistFailureDeletesOrphanComment(): void
	{
		$this->authorizeComment();
		$this->stubDeviceUploads(['success' => true, 'fileCount' => 1, 'totalSize' => 100]);
		$this->filesAttachments->method('parseFileIdsJson')->willReturn([]);

		$this->request->method('getParam')->willReturnCallback(static function (string $key, $default = null) {
			return match ($key) {
				'content' => 'reply body',
				'is_internal' => false,
				'attachment_file_ids' => null,
				default => $default,
			};
		});

		$this->ticketService->expects(self::once())
			->method('addComment')
			->willReturn($this->makeSavedComment());
		$this->attachmentUploadService->method('validateUploadedFile')
			->willReturn(['success' => true, 'mimeType' => 'image/png', 'originalName' => 'a.png']);
		$this->ticketService->expects(self::once())
			->method('addAttachmentFromUploadedFile')
			->willThrowException(new \Exception('disk full'));
		// Compensation: the comment row must not survive without its files.
		$this->ticketService->expects(self::once())
			->method('deleteComment')
			->with(39, 77);
		$this->notificationDispatcher->expects(self::never())
			->method('commentAddedFromCurrentActor');

		$response = $this->controller->addComment(39);

		self::assertSame(400, $response->getStatus());
		self::assertFalse($response->getData()['success']);
	}

	public function testInternalNoteWithFilesSkipsMailDispatch(): void
	{
		// NN-01/FM-05 AC-3: internal notes never trigger customer mail —
		// the files persist, but no bundle is assembled and no report field
		// leaks into the reply payload.
		$this->authorizeComment(true);
		$this->stubDeviceUploads(['success' => true, 'fileCount' => 1, 'totalSize' => 100]);
		$this->filesAttachments->method('parseFileIdsJson')->willReturn([]);

		$this->request->method('getParam')->willReturnCallback(static function (string $key, $default = null) {
			return match ($key) {
				'content' => 'internal note',
				'is_internal' => '1',
				'attachment_file_ids' => null,
				default => $default,
			};
		});

		$this->ticketService->expects(self::once())
			->method('addComment')
			->with(39, 'internal note', true, false, self::anything(), null, true)
			->willReturn($this->makeSavedComment());
		$this->attachmentUploadService->method('validateUploadedFile')
			->willReturn(['success' => true, 'mimeType' => 'image/png', 'originalName' => 'a.png']);
		$savedAttachment = new Attachment();
		$savedAttachment->setId(502);
		$savedAttachment->setTicketId(39);
		$savedAttachment->setCommentId(77);
		$savedAttachment->setFileName('a.png');
		$savedAttachment->setFileSize(100);
		$this->ticketService->expects(self::once())
			->method('addAttachmentFromUploadedFile')
			->willReturn($savedAttachment);
		$this->notificationDispatcher->expects(self::never())
			->method('commentAddedFromCurrentActor');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('agent1');
		$this->userSession->method('getUser')->willReturn($user);

		$response = $this->controller->addComment(39);

		self::assertSame(200, $response->getStatus());
		$data = $response->getData();
		self::assertTrue($data['success']);
		self::assertArrayNotHasKey('mail_attachments', $data);
	}

	public function testCombinedDeviceAndStagedLimitIsRejectedBeforeMutation(): void
	{
		// AC: device uploads + Files selections share ONE budget — the
		// combined over-limit must fail before the comment row exists.
		$this->authorizeComment();
		$this->stubDeviceUploads(['success' => true, 'fileCount' => 1, 'totalSize' => 100]);
		$this->filesAttachments->method('parseFileIdsJson')->willReturn([9]);
		$this->filesAttachments->expects(self::once())
			->method('copyBatchToTemp')
			->with('agent1', [9], 1, 100)
			->willThrowException(new \InvalidArgumentException('upload_limit_exceeded'));

		$this->request->method('getParam')->willReturnCallback(static function (string $key, $default = null) {
			return match ($key) {
				'content' => 'reply body',
				'is_internal' => false,
				'attachment_file_ids' => '[9]',
				default => $default,
			};
		});

		$this->ticketService->expects(self::never())->method('addComment');
		$this->ticketService->expects(self::never())->method('addAttachmentFromUploadedFile');
		$this->notificationDispatcher->expects(self::never())
			->method('commentAddedFromCurrentActor');

		$response = $this->controller->addComment(39);

		self::assertSame(422, $response->getStatus());
		self::assertFalse($response->getData()['success']);
		self::assertSame('upload_limit_exceeded', $response->getData()['error_code']);
	}

	public function testPlainReplyWithoutFilesKeepsInlineDispatch(): void
	{
		// No $_FILES: the legacy path — TicketService dispatches inside
		// addComment (defer=false) and no report field appears.
		$this->authorizeComment();
		$this->filesAttachments->method('parseFileIdsJson')->willReturn([]);

		$this->request->method('getParam')->willReturnCallback(static function (string $key, $default = null) {
			return match ($key) {
				'content' => 'plain reply',
				'is_internal' => false,
				'attachment_file_ids' => null,
				default => $default,
			};
		});

		$this->ticketService->expects(self::once())
			->method('addComment')
			->with(39, 'plain reply', false, false, self::anything(), null, false)
			->willReturn($this->makeSavedComment());
		$this->ticketService->expects(self::never())
			->method('addAttachmentFromUploadedFile');
		$this->notificationDispatcher->expects(self::never())
			->method('commentAddedFromCurrentActor');

		$response = $this->controller->addComment(39);

		self::assertSame(200, $response->getStatus());
		$data = $response->getData();
		self::assertTrue($data['success']);
		self::assertSame([], $data['uploaded_files']);
		self::assertArrayNotHasKey('mail_attachments', $data);
	}
}
