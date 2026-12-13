<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\RequestTemplate;
use OCA\Ticketcheck\Db\RequestTemplateMapper;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Live-DB contract for the request-template mapper (spec
 * request-templates-2026-12-12 FM-02 / NN-01 / NN-02): active-only
 * filtering, (sort_order, name) ordering, batch scoping, cross-project
 * refusal, and the unique key run against the REAL schema — closing the
 * fake-mapper circularity in the unit suites. Runs in a rolled-back
 * transaction, mirroring ProjectRequesterGroupMapperIntegrationTest.
 */
class RequestTemplateMapperIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private RequestTemplateMapper $mapper;
	private bool $inTransaction = false;

	private const P1 = 918281;
	private const P2 = 918282;

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->db = \OC::$server->get(IDBConnection::class);
		$this->mapper = new RequestTemplateMapper($this->db);
		$this->db->beginTransaction();
		$this->inTransaction = true;

		// P1: two actives out of sort order + one inactive.
		$this->seed(self::P1, 'Beta', 2, 1);
		$this->seed(self::P1, 'Alpha', 1, 1);
		$this->seed(self::P1, 'ZeroInactive', 0, 0);
		// Same-sort tiebreak pair on P1 (name ASC decides).
		$this->seed(self::P1, 'TieB', 5, 1);
		$this->seed(self::P1, 'TieA', 5, 1);
		// P2: one active (must never leak into P1-scoped reads).
		$this->seed(self::P2, 'OtherProject', 0, 1);
	}

	protected function tearDown(): void
	{
		if ($this->inTransaction) {
			$this->db->rollBack();
			$this->inTransaction = false;
		}
		parent::tearDown();
	}

	private function seed(int $projectId, string $name, int $sortOrder, int $isActive): RequestTemplate
	{
		$t = new RequestTemplate();
		$t->setProjectId($projectId);
		$t->setName($name);
		$t->setHint('hint-' . $name);
		$t->setSubject('subject-' . $name);
		$t->setBody('body-' . $name);
		$t->setCategoryKey('general');
		$t->setPriority('normal');
		$t->setSortOrder($sortOrder);
		$t->setIsActive($isActive);
		$t->setCreatedBy('integration-test');
		$now = new \DateTime();
		$t->setCreatedAt($now);
		$t->setUpdatedAt($now);
		return $this->mapper->insert($t);
	}

	/** @param RequestTemplate[] $rows @return string[] */
	private static function names(array $rows): array
	{
		return array_map(static fn (RequestTemplate $t): string => (string)$t->getName(), $rows);
	}

	public function testFindActiveByProjectFiltersInactiveAndOrders(): void
	{
		self::assertSame(
			['Alpha', 'Beta', 'TieA', 'TieB'],
			self::names($this->mapper->findActiveByProject(self::P1)),
			'inactive excluded; sort_order ASC then name ASC (incl. tiebreak)'
		);
	}

	public function testFindByProjectIncludesInactiveInOrder(): void
	{
		self::assertSame(
			['ZeroInactive', 'Alpha', 'Beta', 'TieA', 'TieB'],
			self::names($this->mapper->findByProject(self::P1))
		);
	}

	public function testFindActiveByProjectIdsScopesAndOrdersPerProject(): void
	{
		$rows = $this->mapper->findActiveByProjectIds([self::P1, self::P2]);
		self::assertSame(
			['Alpha', 'Beta', 'TieA', 'TieB', 'OtherProject'],
			self::names($rows),
			'batch load: project-grouped, active-only, ordered'
		);

		$onlyP2 = $this->mapper->findActiveByProjectIds([self::P2]);
		self::assertSame(['OtherProject'], self::names($onlyP2), 'P1 rows never leak into a P2-only delivery');

		self::assertSame([], $this->mapper->findActiveByProjectIds([]));
		self::assertSame([], $this->mapper->findActiveByProjectIds([0, -3]));
	}

	public function testFindInProjectRefusesCrossProjectId(): void
	{
		$p2Template = $this->mapper->findByProjectAndName(self::P2, 'OtherProject');
		self::assertNotNull($p2Template);

		// The NN-01 cross-project refusal, against real SQL.
		self::assertNull($this->mapper->findInProject(self::P1, (int)$p2Template->getId()));
		self::assertNotNull($this->mapper->findInProject(self::P2, (int)$p2Template->getId()));
	}

	public function testFindByProjectAndNameIsProjectScoped(): void
	{
		self::assertNotNull($this->mapper->findByProjectAndName(self::P1, 'Alpha'));
		self::assertNull($this->mapper->findByProjectAndName(self::P2, 'Alpha'));
		self::assertNull($this->mapper->findByProjectAndName(self::P1, 'NoSuchTemplate'));
	}

	public function testCountByProjectCountsAllRowsOfThatProjectOnly(): void
	{
		self::assertSame(5, $this->mapper->countByProject(self::P1));
		self::assertSame(1, $this->mapper->countByProject(self::P2));
		self::assertSame(0, $this->mapper->countByProject(918299));
		self::assertSame(0, $this->mapper->countByProject(0));
	}

	public function testDeleteByProjectRemovesOnlyThatProject(): void
	{
		self::assertSame(5, $this->mapper->deleteByProject(self::P1));
		self::assertSame([], $this->mapper->findByProject(self::P1));
		self::assertSame(['OtherProject'], self::names($this->mapper->findByProject(self::P2)));
	}

	public function testDuplicateNameViolatesUniqueKey(): void
	{
		$this->expectException(DbException::class);
		$this->seed(self::P1, 'Alpha', 9, 1);
	}

	public function testFindActiveByProjectIdsDoesNotStarveLaterProjects(): void
	{
		// Audit SF4 regression: the old single global LIMIT (50 + n + 1)
		// in project_id order truncated fetches for projects the service
		// serves first (input order) once earlier projects filled the
		// bound. Per-project fetches must return every project's rows.
		$p3 = 918283;
		$p4 = 918284;
		for ($i = 1; $i <= 25; $i++) {
			$this->seed($p3, sprintf('P3-%02d', $i), $i, 1);
			$this->seed($p4, sprintf('P4-%02d', $i), $i, 1);
		}
		for ($i = 1; $i <= 21; $i++) {
			$this->seed(self::P1, sprintf('Extra-%02d', $i), 10 + $i, 1);
		}

		// Input order intentionally reverse-sorted vs project_id order.
		$rows = $this->mapper->findActiveByProjectIds([$p4, $p3, self::P1]);
		self::assertCount(75, $rows, '25 active per project × 3 projects — no global-bound truncation');

		$projectSequence = array_map(static fn (RequestTemplate $t): int => (int)$t->getProjectId(), $rows);
		self::assertSame(array_fill(0, 25, $p4), array_slice($projectSequence, 0, 25));
		self::assertSame(array_fill(0, 25, $p3), array_slice($projectSequence, 25, 25));
		self::assertSame(array_fill(0, 25, self::P1), array_slice($projectSequence, 50, 25));
	}
}
