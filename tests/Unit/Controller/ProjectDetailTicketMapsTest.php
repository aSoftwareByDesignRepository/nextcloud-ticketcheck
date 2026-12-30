<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Controller;

use OCA\Ticketcheck\Controller\ProjectController;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\DeletionService;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectMemberService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\TicketCategoryService;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * #41 AC-41-4: the project detail ticket table maps must be built from the
 * already-loaded 12 tickets without per-row service calls. The assignee map
 * performs one IUserManager::get() per DISTINCT uid; the category map reuses
 * TicketCategoryService::labelMap() (single roster read).
 */
final class ProjectDetailTicketMapsTest extends TestCase
{
    private function controller(IUserManager $userManager, ?TicketCategoryService $categories = null): ProjectController
    {
        $l10n = $this->createMock(IL10N::class);
        $factory = $this->createMock(IFactory::class);
        $factory->method('get')->willReturn($l10n);

        return new ProjectController(
            'ticketcheck',
            $this->createMock(IRequest::class),
            $this->createMock(ProjectService::class),
            $this->createMock(ProjectMemberService::class),
            $this->createMock(PermissionService::class),
            $this->createMock(DeletionService::class),
            $this->createMock(TicketMapper::class),
            $this->createMock(IURLGenerator::class),
            $this->createMock(IDBConnection::class),
            $factory,
            $userManager,
            $this->createMock(IGroupManager::class),
            $this->createMock(IUserSession::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(LocaleFormatService::class),
            $this->createMock(NavigationContextService::class),
            $this->createMock(FrontEndAssetService::class),
            null,
            null,
            null,
            $categories,
        );
    }

    private function ticketWithAssignee(?string $uid): Ticket
    {
        $ticket = new Ticket();
        $ticket->setAssignedTo($uid);
        return $ticket;
    }

    public function testAssigneeMapResolvesEachDistinctUidOnceAndFallsBackToUid(): void
    {
        $alice = $this->createMock(IUser::class);
        $alice->method('getDisplayName')->willReturn('Alice Agent');

        $lookups = [];
        $userManager = $this->createMock(IUserManager::class);
        $userManager->method('get')->willReturnCallback(static function (string $uid) use ($alice, &$lookups) {
            $lookups[] = $uid;
            return $uid === 'alice' ? $alice : null;
        });

        $controller = $this->controller($userManager);
        $tickets = [
            $this->ticketWithAssignee('alice'),
            $this->ticketWithAssignee('alice'),
            $this->ticketWithAssignee('ghost'),
            $this->ticketWithAssignee(null),
        ];

        $method = new \ReflectionMethod(ProjectController::class, 'ticketAssigneeNameMap');
        $map = $method->invoke($controller, $tickets);

        // Distinct non-empty uids only: alice + ghost, never a per-row repeat.
        self::assertSame(['alice', 'ghost'], $lookups);
        self::assertSame('Alice Agent', $map['alice']);
        // Deleted/unknown user falls back to the raw uid (same contract as TicketController).
        self::assertSame('ghost', $map['ghost']);
        self::assertArrayNotHasKey('', $map);
    }

    public function testCategoryLabelMapDelegatesToServiceLabelMap(): void
    {
        $userManager = $this->createMock(IUserManager::class);
        $categories = $this->createMock(TicketCategoryService::class);
        $categories->expects(self::once())
            ->method('labelMap')
            ->willReturn(['bug' => 'Bug report', 'feature' => 'Feature request']);

        $controller = $this->controller($userManager, $categories);
        $method = new \ReflectionMethod(ProjectController::class, 'ticketCategoryLabelMap');
        $map = $method->invoke($controller);

        self::assertSame(['bug' => 'Bug report', 'feature' => 'Feature request'], $map);
    }

    public function testCategoryLabelMapDegradesToEmptyWhenServiceUnavailable(): void
    {
        $userManager = $this->createMock(IUserManager::class);
        $controller = $this->controller($userManager, null);
        $method = new \ReflectionMethod(ProjectController::class, 'ticketCategoryLabelMap');

        self::assertSame([], $method->invoke($controller));
    }
}
