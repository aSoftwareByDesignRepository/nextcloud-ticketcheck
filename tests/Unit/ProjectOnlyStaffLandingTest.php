<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\DashboardController;
use OCA\Ticketcheck\Controller\PageController;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\DatabaseSetupService;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\App\IAppManager;
use OCP\IDateTimeFormatter;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

/**
 * #18 landing behavior: project-only staff must never hit the global
 * dashboard 403 — app root and /dashboard send them to their projects
 * page, while global overview users keep the dashboard and non-members
 * keep the explicit denial.
 */
class ProjectOnlyStaffLandingTest extends TestCase
{
    public function testAppRootRedirectsProjectOnlyStaffToProjects(): void
    {
        $controller = $this->buildPageController($this->projectOnlyStaffPerm());

        $response = $controller->index();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/apps/ticketcheck/projects', $response->getRedirectURL());
    }

    public function testAppRootRedirectsOverviewStaffToDashboard(): void
    {
        $perm = $this->createMock(PermissionService::class);
        $perm->method('isGuest')->willReturn(false);
        $perm->method('needsRoleEnrollment')->willReturn(false);
        $perm->method('isRequester')->willReturn(false);
        $perm->method('getCurrentUserId')->willReturn('agent1');

        $controller = $this->buildPageController($perm);
        $response = $controller->index();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/apps/ticketcheck/dashboard', $response->getRedirectURL());
    }

    public function testDashboardRedirectsProjectOnlyStaffToProjectsWithoutLeakingStats(): void
    {
        $ticketMapper = $this->createMock(TicketMapper::class);
        $ticketMapper->expects(self::never())->method('getStatistics');

        $controller = $this->buildDashboardController($this->projectOnlyStaffPerm(), $ticketMapper);
        $response = $controller->index();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/apps/ticketcheck/projects', $response->getRedirectURL());
    }

    public function testDashboardStillDeniesNonMemberWithoutStaffListAccess(): void
    {
        $perm = $this->createMock(PermissionService::class);
        $perm->method('needsRoleEnrollment')->willReturn(false);
        $perm->method('getCurrentUserId')->willReturn('plain1');
        $perm->method('canViewHelpdeskOverview')->willReturn(false);
        $perm->method('canViewStaffTicketList')->willReturn(false);

        $controller = $this->buildDashboardController($perm, $this->createMock(TicketMapper::class));
        $response = $controller->index();

        self::assertInstanceOf(TemplateResponse::class, $response);
        self::assertSame(403, $response->getStatus());
        self::assertSame('error', $response->getTemplateName());
    }

    private function projectOnlyStaffPerm(): PermissionService
    {
        $perm = $this->createMock(PermissionService::class);
        $perm->method('isGuest')->willReturn(false);
        $perm->method('needsRoleEnrollment')->willReturn(false);
        $perm->method('isRequester')->willReturn(false);
        $perm->method('getCurrentUserId')->willReturn('member1');
        $perm->method('canViewHelpdeskOverview')->willReturn(false);
        $perm->method('canViewStaffTicketList')->willReturn(true);
        return $perm;
    }

    private function routeUrlGenerator(): IURLGenerator
    {
        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRoute')->willReturnCallback(
            static fn(string $route): string => match ($route) {
                'ticketcheck.dashboard.index' => '/apps/ticketcheck/dashboard',
                'ticketcheck.project.index' => '/apps/ticketcheck/projects',
                'ticketcheck.customerPortal.index' => '/apps/ticketcheck/portal',
                default => '/apps/ticketcheck/',
            }
        );
        return $urlGenerator;
    }

    private function buildPageController(PermissionService $perm): PageController
    {
        return new PageController(
            'ticketcheck',
            $this->createMock(IRequest::class),
            $this->routeUrlGenerator(),
            $perm,
            $this->createMock(IAppManager::class),
            $this->l10nFactory(),
        );
    }

    private function buildDashboardController(PermissionService $perm, TicketMapper $ticketMapper): DashboardController
    {
        return new DashboardController(
            'ticketcheck',
            $this->createMock(IRequest::class),
            $perm,
            $this->createMock(DatabaseSetupService::class),
            $ticketMapper,
            $this->routeUrlGenerator(),
            $this->createMock(IDBConnection::class),
            $this->l10nFactory(),
            $this->createMock(IUserSession::class),
            $this->createMock(IDateTimeFormatter::class),
            $this->createMock(LocaleFormatService::class),
            $this->createMock(NavigationContextService::class),
            $this->createMock(FrontEndAssetService::class),
        );
    }

    private function l10nFactory(): IFactory
    {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn(string $key): string => $key);
        $factory = $this->createMock(IFactory::class);
        $factory->method('get')->willReturn($l10n);
        return $factory;
    }
}
