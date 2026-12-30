<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Repair;

use OC\DB\Connection;
use OC\DB\MigrationService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Safety net when migrations were marked complete without creating every table.
 */
final class EnsureTicketcheckSchema implements IRepairStep
{
	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IConfig $config,
	) {
	}

	public function getName(): string
	{
		return 'Ensure Ticketcheck database schema is complete';
	}

	public function run(IOutput $output): void
	{
		$this->config->deleteAppValue(UninstallDropTables::APP_ID, UninstallDropTables::REPAIR_PASS_KEY);

		$missingBefore = $this->missingTables();
		if ($missingBefore === []) {
			$output->info('Ticketcheck: all ' . count(SchemaTableCatalog::EXPECTED_TABLES) . ' tables are present.');
			$this->ensureBuiltinTicketCategories($output);
			// The status table can exist while its builtin rows are missing
			// (issue #39); the idempotent seeder must run on every repair pass.
			$this->ensureBuiltinTicketStatuses($output);
			return;
		}

		$output->info(sprintf(
			'Ticketcheck: %d table(s) missing (%s); running pending migrations.',
			count($missingBefore),
			implode(', ', $missingBefore),
		));

		$migrationService = new MigrationService(
			UninstallDropTables::APP_ID,
			Server::get(Connection::class),
		);
		$migrationService->migrate('latest', false);

		$missingAfter = $this->missingTables();
		if ($missingAfter !== []) {
			throw new \RuntimeException(sprintf(
				'Ticketcheck schema is still incomplete after migrate("latest"). Missing: %s. '
				. 'Run `php occ upgrade` or re-enable the app and check nextcloud.log.',
				implode(', ', $missingAfter),
			));
		}
		$output->info('Ticketcheck: schema repair completed; all tables are now present.');
		$this->ensureBuiltinTicketCategories($output);
		$this->ensureBuiltinTicketStatuses($output);
	}

	/**
	 * Backstop for a partial seed: the category table can exist while
	 * builtin rows were skipped (e.g. racing installer). Builtin keys are
	 * the API contract — insert-if-missing is idempotent and safe here.
	 */
	private function ensureBuiltinTicketCategories(IOutput $output): void
	{
		$missingBefore = $this->missingTables();
		if ($missingBefore !== [] || !in_array('helpdesk_ticket_categories', SchemaTableCatalog::EXPECTED_TABLES, true)) {
			return;
		}

		$builtinKeys = ['technical', 'bug', 'feature', 'general', 'billing'];
		$missingKeys = 0;
		foreach ($builtinKeys as $position => $key) {
			$check = $this->connection->getQueryBuilder();
			$check->select($check->func()->count('id'))
				->from('helpdesk_ticket_categories')
				->where($check->expr()->eq('cat_key', $check->createNamedParameter($key)));
			if ((int)$check->executeQuery()->fetchOne() > 0) {
				continue;
			}
			try {
				$qb = $this->connection->getQueryBuilder();
				$qb->insert('helpdesk_ticket_categories')
					->values([
						'cat_key' => $qb->createNamedParameter($key),
						'labels' => $qb->createNamedParameter(null),
						'position' => $qb->createNamedParameter($position, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
						'builtin' => $qb->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
						'is_enabled' => $qb->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
						'created_at' => $qb->createNamedParameter(new \DateTime(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_DATETIME_MUTABLE),
						'updated_at' => $qb->createNamedParameter(new \DateTime(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_DATETIME_MUTABLE),
					])
					->executeStatement();
				$missingKeys++;
			} catch (\Throwable $e) {
				// best-effort: concurrent seed won the unique index — nothing to do.
				$output->info('Ticketcheck: builtin category "' . $key . '" seed skipped: ' . $e->getMessage());
			}
		}
		if ($missingKeys > 0) {
			$output->info(sprintf('Ticketcheck: seeded %d missing builtin ticket categor(ies).', $missingKeys));
		}
	}

	/**
	 * Backstop for a partial seed: ticket status table can exist while
	 * builtin rows were skipped. Builtin keys are the API contract.
	 */
	private function ensureBuiltinTicketStatuses(IOutput $output): void
	{
		$missingBefore = $this->missingTables();
		if ($missingBefore !== [] || !in_array('helpdesk_ticket_statuses', SchemaTableCatalog::EXPECTED_TABLES, true)) {
			return;
		}
		$builtins = [
			['status_key' => 'new', 'position' => 0, 'state_class' => 'open'],
			['status_key' => 'in_progress', 'position' => 1, 'state_class' => 'open'],
			['status_key' => 'waiting', 'position' => 2, 'state_class' => 'waiting'],
			['status_key' => 'done', 'position' => 3, 'state_class' => 'closed'],
		];
		$missingKeys = 0;
		foreach ($builtins as $builtin) {
			$check = $this->connection->getQueryBuilder();
			$check->select($check->func()->count('id'))
				->from('helpdesk_ticket_statuses')
				->where($check->expr()->eq('status_key', $check->createNamedParameter($builtin['status_key'])));
			if ((int)$check->executeQuery()->fetchOne() > 0) {
				continue;
			}
			try {
				$now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
				$qb = $this->connection->getQueryBuilder();
				$qb->insert('helpdesk_ticket_statuses')
					->values([
						'status_key' => $qb->createNamedParameter($builtin['status_key']),
						'labels' => $qb->createNamedParameter(null),
						'position' => $qb->createNamedParameter($builtin['position'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
						'state_class' => $qb->createNamedParameter($builtin['state_class']),
						'builtin' => $qb->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
						'is_enabled' => $qb->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
						'created_at' => $qb->createNamedParameter($now),
						'updated_at' => $qb->createNamedParameter($now),
					])
					->executeStatement();
				$missingKeys++;
			} catch (\Throwable $e) {
				// best-effort: concurrent installers may seed the same builtin first; the existence precheck above makes this idempotent.
				$output->info('Ticketcheck: builtin status "' . $builtin['status_key'] . '" seed skipped: ' . $e->getMessage());
			}
		}
		if ($missingKeys > 0) {
			$output->info(sprintf('Ticketcheck: seeded %d missing builtin ticket status(es).', $missingKeys));
		}
	}

	/**
	 * @return list<string>
	 */
	private function missingTables(): array
	{
		$missing = [];
		foreach (SchemaTableCatalog::EXPECTED_TABLES as $table) {
			if (!$this->connection->tableExists($table)) {
				$missing[] = $table;
			}
		}
		return $missing;
	}
}
