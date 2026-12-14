<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\ProjectController;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Exception\ValidationException;
use OCA\Ticketcheck\Service\DeletionService;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectMemberService;
use OCA\Ticketcheck\Service\ProjectService;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-20/AM-1 (spec mail-and-access-controls-2026-12-13): the shared-mailbox
 * fields (notification_email / notification_delivery) are writable only by
 * settings managers. A project manager carrying either param gets a 422
 * fields rejection with nothing persisted; without the params the update
 * proceeds untouched; a settings manager with an invalid address gets the
 * service-layer 422 fields map translated through l10n.
 */
final class ProjectControllerNotificationTest extends TestCase
{
    /** @var ProjectService&MockObject */
    private $projectService;
    /** @var PermissionService&MockObject */
    private $permissionService;
    /** @var ProjectMemberService&MockObject */
    private $projectMemberService;
    /** @var array<string, mixed> */
    private array $requestParams = [];
    private bool $canManageSettings = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requestParams = [];
        $this->canManageSettings = false;
        $this->projectService = $this->createMock(ProjectService::class);
        $this->permissionService = $this->createMock(PermissionService::class);
        $this->projectMemberService = $this->createMock(ProjectMemberService::class);
    }

    private function buildController(): ProjectController
    {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(function (string $name, $default = null) {
            return array_key_exists($name, $this->requestParams)
                ? $this->requestParams[$name]
                : $default;
        });

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $key): string => $key);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        // Project managers (canManageProjectMembers) may edit name/customer/
        // description; only settings managers may touch notification_*.
        $this->permissionService->method('canManageProjectMembers')->willReturn(true);
        $this->permissionService->method('canManageSettings')
            ->willReturnCallback(fn (): bool => $this->canManageSettings);
        // Shell chrome used by PageRenderTrait on edit().
        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('isHelpdeskAdmin')->willReturn(false);
        $this->permissionService->method('isAgent')->willReturn(true);
        $this->permissionService->method('canExportData')->willReturn(false);
        $this->permissionService->method('isKnowledgeBaseIndexAvailable')->willReturn(false);
        $this->permissionService->method('isKnowledgeBasePortalContentEnabled')->willReturn(false);

        $localeFormat = $this->createMock(LocaleFormatService::class);
        $localeFormat->method('clientHints')->willReturn([
            'locale' => 'en',
            'htmlLang' => 'en',
            'timezone' => 'UTC',
        ]);

        $navigationContext = $this->createMock(NavigationContextService::class);
        $navigationContext->method('buildDefaultHeaderActions')->willReturn('');
        $navigationContext->method('buildCanonicalUrls')->willReturn([]);
        $navigationContext->method('buildNavigation')->willReturn([]);
        $navigationContext->method('buildScopeContext')->willReturn([]);
        $navigationContext->method('buildSidebarFooterStats')->willReturn(null);

        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('mgr1');
        $userSession = $this->createMock(IUserSession::class);
        $userSession->method('getUser')->willReturn($user);

        return new ProjectController(
            'ticketcheck',
            $request,
            $this->projectService,
            $this->projectMemberService,
            $this->permissionService,
            $this->createMock(DeletionService::class),
            $this->createMock(TicketMapper::class),
            $this->createMock(IURLGenerator::class),
            $this->createMock(IDBConnection::class),
            $l10nFactory,
            $this->createMock(IUserManager::class),
            $this->createMock(IGroupManager::class),
            $userSession,
            $this->createMock(LoggerInterface::class),
            $localeFormat,
            $navigationContext,
            $this->createMock(FrontEndAssetService::class),
        );
    }

    public function testNotificationFieldsRejectedForNonSettingsManager(): void
    {
        $this->canManageSettings = false;
        $this->requestParams = [
            'name' => 'Renamed project',
            'notification_email' => 'team@example.com',
        ];
        $this->projectService->expects($this->never())->method('updateProject');

        $controller = $this->buildController();
        $response = $controller->update(7);

        $this->assertSame(422, $response->getStatus());
        $data = $response->getData();
        $this->assertArrayHasKey('fields', $data);
        $this->assertArrayHasKey('notification_email', $data['fields']);
        $this->assertSame('project_notification_managers_only', $data['fields']['notification_email']);
    }

    public function testNotificationFieldsetAbsentForNonSettingsManager(): void
    {
        $this->canManageSettings = false;
        $this->projectService->method('getProject')->willReturn([
            'id' => 7,
            'name' => 'Project 7',
            'customer_id' => null,
            'notification_email' => 'old@example.com',
            'notification_delivery' => 'none',
        ]);
        $this->projectService->method('getAllCustomers')->willReturn([]);
        $this->projectMemberService->method('getAvailableUsers')->willReturn([]);

        $controller = $this->buildController();
        $response = $controller->edit(7);

        $params = $response->getParams();
        $this->assertArrayHasKey('canManageNotificationSettings', $params);
        $this->assertSame(false, $params['canManageNotificationSettings']);
        // Deviation note (reported, not fixed here): edit() currently passes
        // notificationDeliveryModes unconditionally. That is only the enum
        // list (fallback-hardcoded in the template too) — the fieldset itself
        // is gated in templates/projects/form.php on the flag asserted above,
        // so a non-settings manager never sees the delivery controls.
    }

    public function testInvalidNotificationEmailFromSettingsManagerReturns422Fields(): void
    {
        // AC-20.5 (controller half): the service is the single validator and
        // throws ValidationException with a field => l10n-key map; the
        // controller must surface it as 422 fields, persisting nothing.
        $this->canManageSettings = true;
        $this->requestParams = [
            'name' => 'Renamed project',
            'notification_email' => 'not-an-email',
        ];
        $this->projectService->method('getProject')->willReturn([
            'id' => 7,
            'name' => 'Project 7',
            'customer_id' => null,
            'notification_email' => null,
            'notification_delivery' => 'none',
        ]);
        $this->projectService->expects($this->once())->method('updateProject')
            ->willThrowException(new ValidationException([
                'notification_email' => 'invalid_email_address',
            ]));

        $controller = $this->buildController();
        $response = $controller->update(7);

        $this->assertSame(422, $response->getStatus());
        $data = $response->getData();
        $this->assertArrayHasKey('fields', $data);
        $this->assertSame('invalid_email_address', $data['fields']['notification_email'] ?? null);
        $this->assertSame('validation_failed', $data['error'] ?? null);
    }

    public function testNonSettingsManagerWithoutNotificationParamsCanUpdateProject(): void
    {
        // AC-20.9 (second half): a project manager who does not carry any
        // notification_* param keeps the ordinary update path, with the
        // service receiving null/null (keep-current semantics downstream).
        $this->canManageSettings = false;
        $this->requestParams = [
            'name' => 'Renamed project',
        ];
        $this->projectService->method('getProject')->willReturn([
            'id' => 7,
            'name' => 'Project 7',
            'customer_id' => null,
            'notification_email' => 'old@example.com',
            'notification_delivery' => 'only',
        ]);
        $this->projectService->expects($this->once())->method('updateProject')
            ->with(7, 'Renamed project', null, '', null, null, null, 'mgr1');

        $controller = $this->buildController();
        $response = $controller->update(7);

        $this->assertSame(200, $response->getStatus());
        $data = $response->getData();
        $this->assertTrue($data['success'] ?? false);
        // Keep-current echoed back from the existing row.
        $this->assertSame('old@example.com', $data['notification_email'] ?? null);
        $this->assertSame('only', $data['notification_delivery'] ?? null);
    }
}
