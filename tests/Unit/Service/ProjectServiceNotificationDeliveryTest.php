<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use OCA\Ticketcheck\Exception\ValidationException;
use OCA\Ticketcheck\Migration\Version4233Date202612130000;
use OCA\Ticketcheck\Service\ProjectService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\DB\IResult;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-20 (spec mail-and-access-controls-2026-12-13): shared-mailbox delivery
 * on ProjectService — validation before any write, masked audit logging on
 * accepted changes, keep-current semantics for null fields — plus the
 * Version4233 migration contract (unit-mocked schema, real step logic).
 *
 * QB-mock pattern follows ProjectServiceGuestCleanupTest in this directory.
 */
final class ProjectServiceNotificationDeliveryTest extends TestCase
{
    /** @var list<array{message: mixed, context: array<string, mixed>}> */
    private array $infoLogs = [];
    /** @var array<string, mixed> last captured QB set() column => value */
    private array $capturedSets = [];
    /** @var list<array{name: string, type: mixed, options: array<string, mixed>}> */
    private array $migrationAdded = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->infoLogs = [];
        $this->capturedSets = [];
        $this->migrationAdded = [];
    }

    private function expressionBuilder(): IExpressionBuilder
    {
        $expr = $this->createMock(IExpressionBuilder::class);
        $expr->method('eq')->willReturn('');
        $expr->method('isNotNull')->willReturn('');
        $cx = $this->createMock(ICompositeExpression::class);
        $expr->method('orX')->willReturn($cx);
        $expr->method('andX')->willReturn($cx);
        return $expr;
    }

    private function qbForProjectRow(array $row): IQueryBuilder
    {
        $result = $this->createMock(IResult::class);
        $result->method('fetch')->willReturn($row);
        $result->method('closeCursor')->willReturn(true);

        $func = $this->createMock(IFunctionBuilder::class);
        $func->method('count')->willReturn($this->createMock(IQueryFunction::class));

        $qb = $this->createMock(IQueryBuilder::class);
        foreach (['select', 'from', 'leftJoin', 'where', 'andWhere', 'orWhere'] as $m) {
            $qb->method($m)->willReturnSelf();
        }
        $qb->method('expr')->willReturn($this->expressionBuilder());
        $qb->method('func')->willReturn($func);
        $qb->method('createNamedParameter')->willReturnCallback(static fn ($v) => $v);
        $qb->method('executeQuery')->willReturn($result);
        $qb->method('executeStatement')->willReturn(1);
        return $qb;
    }

    /**
     * Update QB whose set() calls are captured and which chains fluently.
     * The mock's own `set` expectation is configured with a closure that
     * returns the mock via a late-bound reference.
     */
    private function qbForUpdateCapturing(): IQueryBuilder
    {
        $qb = $this->createMock(IQueryBuilder::class);
        foreach (['select', 'from', 'where', 'andWhere', 'orWhere', 'update'] as $m) {
            $qb->method($m)->willReturnSelf();
        }
        $captured = &$this->capturedSets;
        $qb->method('set')->willReturnCallback(
            static function (string $column, $value) use ($qb, &$captured) {
                $captured[$column] = $value;
                return $qb;
            }
        );
        $qb->method('expr')->willReturn($this->expressionBuilder());
        $qb->method('createNamedParameter')->willReturnCallback(static fn ($v) => $v);
        $qb->method('executeStatement')->willReturn(1);
        return $qb;
    }

    /** @return LoggerInterface&MockObject */
    private function capturingLogger()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logs = &$this->infoLogs;
        $logger->method('info')->willReturnCallback(
            static function ($message, array $context = []) use (&$logs): void {
                $logs[] = ['message' => $message, 'context' => $context];
            }
        );
        return $logger;
    }

    /**
     * @param array<string, mixed> $prevRow
     * @return array{0: ProjectService, 1: LoggerInterface&MockObject}
     */
    private function serviceWithPrevRow(array $prevRow): array
    {
        $db = $this->createMock(IDBConnection::class);
        $db->method('getQueryBuilder')->willReturnOnConsecutiveCalls(
            $this->qbForProjectRow($prevRow),   // getProject(prev)
            $this->qbForUpdateCapturing(),      // projects UPDATE
        );
        $logger = $this->capturingLogger();
        $service = new ProjectService($db, $this->createMock(IUserManager::class), $logger);
        return [$service, $logger];
    }

    private static function masked(string $address): string
    {
        $e = strtolower(trim($address));
        $at = strrpos($e, '@');
        $domain = $at !== false ? substr($e, $at + 1) : '';
        return substr(hash('sha256', $e), 0, 12) . ($domain !== '' ? '@' . $domain : '');
    }

    public function testMailboxChangeIsAuditLoggedWithMaskedAddresses(): void
    {
        [$service] = $this->serviceWithPrevRow([
            'id' => 7,
            'name' => 'Old name',
            'active' => 1,
            'customer_id' => 3,
            'notification_email' => 'old-team@example.com',
            'notification_delivery' => 'none',
        ]);

        $service->updateProject(
            7,
            'Project 7',
            3,
            null,
            null,
            'New-Team@Example.COM',
            'only',
            'actor1',
        );

        // Normalized (trimmed + lowercased) values are what gets persisted.
        $this->assertSame('new-team@example.com', $this->capturedSets['notification_email'] ?? null);
        $this->assertSame('only', $this->capturedSets['notification_delivery'] ?? null);

        $this->assertCount(1, $this->infoLogs, 'exactly one audit info log expected');
        $entry = $this->infoLogs[0];
        $this->assertSame('ticketcheck.project_notification_changed', $entry['message']);
        $ctx = $entry['context'];
        $this->assertSame('actor1', $ctx['actor_uid'] ?? null);
        $this->assertSame(7, $ctx['project_id'] ?? null);
        $this->assertSame(self::masked('old-team@example.com'), $ctx['old_address'] ?? null);
        $this->assertSame(self::masked('new-team@example.com'), $ctx['new_address'] ?? null);
        $this->assertSame('none', $ctx['old_delivery'] ?? null);
        $this->assertSame('only', $ctx['new_delivery'] ?? null);

        // Raw addresses must never appear anywhere in the log context.
        $serialized = (string)json_encode($ctx);
        $this->assertStringNotContainsString('old-team@example.com', $serialized);
        $this->assertStringNotContainsString('new-team@example.com', $serialized);
        $this->assertStringNotContainsString('New-Team@Example.COM', $serialized);
        $this->assertStringNotContainsString('old-team', $serialized);
        $this->assertStringNotContainsString('New-Team', $serialized);
    }

    public function testInvalidNotificationDeliveryRejectedNothingPersisted(): void
    {
        $db = $this->createMock(IDBConnection::class);
        $db->expects($this->never())->method('getQueryBuilder');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');

        $service = new ProjectService($db, $this->createMock(IUserManager::class), $logger);

        try {
            $service->updateProject(7, 'Project 7', 3, null, null, null, 'bogus', 'actor1');
            $this->fail('Expected ValidationException for bogus notification_delivery');
        } catch (ValidationException $e) {
            $this->assertSame('invalid_notification_delivery', $e->getErrors()['notification_delivery'] ?? null);
        }
        $this->assertSame([], $this->capturedSets);
    }

    public function testInvalidNotificationEmailRejected(): void
    {
        $db = $this->createMock(IDBConnection::class);
        $db->expects($this->never())->method('getQueryBuilder');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');

        $service = new ProjectService($db, $this->createMock(IUserManager::class), $logger);

        try {
            $service->updateProject(7, 'Project 7', 3, null, null, 'not-an-email', null, 'actor1');
            $this->fail('Expected ValidationException for invalid notification_email');
        } catch (ValidationException $e) {
            $this->assertSame('invalid_email_address', $e->getErrors()['notification_email'] ?? null);
        }
        $this->assertSame([], $this->capturedSets);
    }

    public function testNullNotificationFieldsKeepCurrent(): void
    {
        [$service] = $this->serviceWithPrevRow([
            'id' => 7,
            'name' => 'Old name',
            'active' => 1,
            'customer_id' => 3,
            'notification_email' => 'old-team@example.com',
            'notification_delivery' => 'only',
        ]);

        $service->updateProject(7, 'Project 7', 3, null, null, null, null, 'actor1');

        // No notification columns in the UPDATE, and no audit log line.
        $this->assertArrayNotHasKey('notification_email', $this->capturedSets);
        $this->assertArrayNotHasKey('notification_delivery', $this->capturedSets);
        $this->assertSame([], $this->infoLogs);
    }

    // ------------------------------------------------------------------
    // Version4233 migration (FM-20): mocked schema, real step logic.
    // ------------------------------------------------------------------

    /**
     * NC35 declares ISchemaWrapper::getTable(): ITable; older OCP returns a
     * Doctrine Table. Mock whichever the loaded runtime declares.
     *
     * @param array<string, bool> $existingColumns column => exists
     * @return array{0: ISchemaWrapper&MockObject, 1: object}
     */
    private function schemaWithColumns(array $existingColumns, bool $forbidAddColumn = false): array
    {
        $this->migrationAdded = [];
        $tableClass = interface_exists('OCP\\DB\\Schema\\ITable')
            ? 'OCP\\DB\\Schema\\ITable'
            : Table::class;
        $table = $this->createMock($tableClass);
        $table->method('hasColumn')->willReturnCallback(
            static fn (string $name): bool => $existingColumns[$name] ?? false
        );

        if ($forbidAddColumn) {
            $table->expects($this->never())->method('addColumn');
        } else {
            $columnClass = interface_exists('OCP\\DB\\Schema\\IColumn')
                ? 'OCP\\DB\\Schema\\IColumn'
                : Column::class;
            $column = $this->createMock($columnClass);
            $captured = &$this->migrationAdded;
            $table->method('addColumn')->willReturnCallback(
                static function (string $name, $type, array $options = []) use (&$captured, $column) {
                    $captured[] = ['name' => $name, 'type' => $type, 'options' => $options];
                    return $column;
                }
            );
        }

        $schema = $this->createMock(ISchemaWrapper::class);
        $schema->method('hasTable')->with('helpdesk_projects')->willReturn(true);
        $schema->method('getTable')->with('helpdesk_projects')->willReturn($table);

        return [$schema, $table];
    }

    public function testVersion4233MigrationAddsColumnsWithDefaults(): void
    {
        [$schema] = $this->schemaWithColumns([
            'notification_email' => false,
            'notification_delivery' => false,
        ]);

        $migration = new Version4233Date202612130000();
        $result = $migration->changeSchema(
            $this->createMock(IOutput::class),
            static fn (): ISchemaWrapper => $schema,
            [],
        );

        $this->assertSame($schema, $result);
        $added = $this->migrationAdded;
        $this->assertCount(2, $added);

        $byName = [];
        foreach ($added as $entry) {
            $byName[$entry['name']] = $entry;
        }
        $this->assertArrayHasKey('notification_email', $byName);
        $this->assertArrayHasKey('notification_delivery', $byName);

        $this->assertSame(Types::STRING, $byName['notification_email']['type']);
        $this->assertSame(
            ['notnull' => false, 'length' => 254, 'default' => null],
            $byName['notification_email']['options']
        );

        $this->assertSame(Types::STRING, $byName['notification_delivery']['type']);
        $this->assertSame(
            ['notnull' => true, 'length' => 16, 'default' => 'none'],
            $byName['notification_delivery']['options']
        );
    }

    public function testVersion4233MigrationIsRetrySafe(): void
    {
        [$schema] = $this->schemaWithColumns([
            'notification_email' => true,
            'notification_delivery' => true,
        ], forbidAddColumn: true);

        $output = $this->createMock(IOutput::class);
        $output->expects($this->never())->method('info');

        $migration = new Version4233Date202612130000();
        $result = $migration->changeSchema(
            $output,
            static fn (): ISchemaWrapper => $schema,
            [],
        );

        $this->assertSame($schema, $result);
    }
}
