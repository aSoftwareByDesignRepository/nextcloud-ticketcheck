<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\ProjectRequesterGroup;
use OCA\Ticketcheck\Db\ProjectRequesterGroupMapper;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Live-DB contract for the intake link table (spec requester-intake-2026-12-09
 * FM-02 / AC-1): mapper CRUD works against the real schema and the unique key
 * turns a duplicate link into a constraint violation (the service maps that to
 * the 409 vocabulary). Runs inside a transaction and rolls back.
 */
class ProjectRequesterGroupMapperIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private ProjectRequesterGroupMapper $mapper;
	private bool $inTransaction = false;

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->db = \OC::$server->get(IDBConnection::class);
		$this->mapper = new ProjectRequesterGroupMapper($this->db);
		$this->db->beginTransaction();
		$this->inTransaction = true;
	}

	protected function tearDown(): void
	{
		if ($this->inTransaction) {
			$this->db->rollBack();
			$this->inTransaction = false;
		}
		parent::tearDown();
	}

	private function link(int $projectId, string $groupId): ProjectRequesterGroup
	{
		$link = new ProjectRequesterGroup();
		$link->setProjectId($projectId);
		$link->setGroupId($groupId);
		$link->setAddedAt(new \DateTime());
		$link->setAddedBy('e2e-mapper');
		return $this->mapper->insert($link);
	}

	public function testInsertReadCountAndDeleteRoundTrip(): void
	{
		$projectId = 918273;
		$inserted = $this->link($projectId, 'teachers');
		self::assertGreaterThan(0, (int)$inserted->getId());
		self::assertSame('teachers', $inserted->getGroupId());

		self::assertTrue($this->mapper->hasLink($projectId, 'teachers'));
		self::assertSame(1, $this->mapper->countByProjectId($projectId));

		$rows = $this->mapper->findByProjectId($projectId);
		self::assertCount(1, $rows);
		self::assertSame('teachers', $rows[0]->getGroupId());

		$byProject = $this->mapper->findByProjectIds([$projectId]);
		self::assertCount(1, $byProject);

		$byGroup = $this->mapper->findByGroupIds(['teachers']);
		self::assertNotEmpty(array_filter(
			$byGroup,
			static fn (ProjectRequesterGroup $l): bool => $l->getProjectId() === $projectId,
		));

		self::assertSame(1, $this->mapper->deleteByProjectAndGroup($projectId, 'teachers'));
		self::assertFalse($this->mapper->hasLink($projectId, 'teachers'));
		self::assertSame(0, $this->mapper->countByProjectId($projectId));
	}

	public function testDeleteByProjectIdRemovesAllLinks(): void
	{
		$projectId = 918274;
		$this->link($projectId, 'teachers');
		$this->link($projectId, 'office');

		self::assertSame(2, $this->mapper->deleteByProjectId($projectId));
		self::assertSame([], $this->mapper->findByProjectId($projectId));
	}

	public function testDuplicateLinkViolatesUniqueKey(): void
	{
		$projectId = 918275;
		$this->link($projectId, 'teachers');
		$this->expectException(DbException::class);
		$this->link($projectId, 'teachers');
	}

	public function testSameGroupOnDifferentProjectsIsAllowed(): void
	{
		$this->link(918276, 'teachers');
		$this->link(918277, 'teachers');
		self::assertTrue($this->mapper->hasLink(918276, 'teachers'));
		self::assertTrue($this->mapper->hasLink(918277, 'teachers'));
	}
}
