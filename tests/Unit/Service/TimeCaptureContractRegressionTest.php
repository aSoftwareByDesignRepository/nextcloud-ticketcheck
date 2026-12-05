<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Controller\TimeCaptureController;
use OCA\Ticketcheck\Db\TcTimeCaptures;
use PHPUnit\Framework\TestCase;

/** Static regression contract for the failures found in the first TimeCapture implementation. */
final class TimeCaptureContractRegressionTest extends TestCase
{
    public function testEveryTimeCaptureRouteTargetsAnExistingControllerMethod(): void
    {
        $routes = require dirname(__DIR__, 3) . '/appinfo/routes.php';
        $methods = [];
        foreach (($routes['routes'] ?? []) as $route) {
            $name = (string)($route['name'] ?? '');
            if (str_starts_with($name, 'timeCapture#')) {
                $methods[] = substr($name, strlen('timeCapture#'));
            }
        }
        self::assertNotEmpty($methods);
        foreach ($methods as $method) {
            self::assertTrue(method_exists(TimeCaptureController::class, $method), 'missing controller method ' . $method);
        }
    }

    public function testControllerContainsNoPlaceholderAuthorization(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/lib/Controller/TimeCaptureController.php');
        self::assertIsString($source);
        foreach (["'current_user'", 'hasStaffCapturePermission', 'hasEditTicketPermission', 'return true; //'] as $needle) {
            self::assertStringNotContainsString($needle, $source);
        }
        self::assertStringContainsString('PermissionService', $source);
        self::assertStringContainsString('IUserSession', $source);
    }

    public function testCaptureVersionTokenAdvancesInsideOneWallClockSecond(): void
    {
        $now = new \DateTimeImmutable('2026-12-04 10:00:00');
        $next = TcTimeCaptures::nextUpdatedAt('2026-12-04 10:00:00', $now);
        self::assertSame('2026-12-04 10:00:01', $next);
        self::assertNotSame('2026-12-04 10:00:00', $next);
    }

    public function testTimeCaptureTablesAreInRepairBackupAndUninstallCatalogs(): void
    {
        foreach (['tc_time_captures', 'tc_time_capture_segments', 'tc_ticket_pc_project'] as $table) {
            self::assertContains($table, \OCA\Ticketcheck\Repair\SchemaTableCatalog::EXPECTED_TABLES);
            self::assertContains($table, \OCA\Ticketcheck\Service\UpgradeBackupCatalog::BACKUP_TABLES);
        }
        $uninstall = file_get_contents(dirname(__DIR__, 3) . '/lib/Repair/UninstallDropTables.php');
        self::assertIsString($uninstall);
        foreach (['tc_time_captures', 'tc_time_capture_segments', 'tc_ticket_pc_project'] as $table) {
            self::assertStringContainsString("'{$table}'", $uninstall);
        }
    }
}
