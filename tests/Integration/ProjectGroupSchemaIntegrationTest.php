<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\ProjectGroup;
use OCA\Ticketcheck\Db\ProjectGroupMapper;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Live-schema contract for hd_proj_groups (spec §9.1): the table exists
 * after migrations with all columns, the (project_id, group_id) unique
 * key really rejects duplicates on the real engine, and the mapper's
 * read/delete paths round-trip. Anything else is orphan-cleanup fiction.
 */
class ProjectGroupSchemaIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private ProjectGroupMapper $mapper;

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->db = \OC::$server->get(IDBConnection::class);
		$this->mapper = \OC::$server->get(ProjectGroupMapper::class);
		// scratch rows must not leak across runs
		$this->mapper->deleteByProjectId(9900001);
		$this->mapper->deleteByProjectId(9900002);
	}

	protected function tearDown(): void
	{
		$this->mapper->deleteByProjectId(9900001);
		$this->mapper->deleteByProjectId(9900002);
		parent::tearDown();
	}

	private function row(int $pid, string $gid, string $role = 'Agent'): ProjectGroup
	{
		$l = new ProjectGroup();
		$l->setProjectId($pid);
		$l->setGroupId($gid);
		$l->setRole($role);
		$l->setAddedAt(new \DateTime());
		$l->setAddedBy('integration-test');
		return $l;
	}

	public function testTableExistsWithSpecColumns(): void
	{
		$this->assertTrue($this->db->tableExists('hd_proj_groups'));
		foreach (['id', 'project_id', 'group_id', 'role', 'added_at', 'added_by'] as $col) {
			$qb = $this->db->getQueryBuilder();
			$qb->select($col)->from('hd_proj_groups')->setMaxResults(1);
			$qb->executeQuery()->closeCursor();
		}
	}

	public function testMapperRoundTripAndBulkLookup(): void
	{
		$inserted = $this->mapper->insert($this->row(9900001, 'it_team_a', 'Agent'));
		$this->assertGreaterThan(0, $inserted->getId());
		$this->mapper->insert($this->row(9900001, 'it_team_b', 'Support User'));
		$this->mapper->insert($this->row(9900002, 'it_team_a', 'Admin'));

		$byProject = $this->mapper->findByProjectId(9900001);
		$this->assertCount(2, $byProject);

		$link = $this->mapper->findLink(9900001, 'it_team_b');
		$this->assertNotNull($link);
		$this->assertSame('Support User', $link->getRole());
		$this->assertTrue($this->mapper->hasLink(9900001, 'it_team_b'));
		$this->assertFalse($this->mapper->hasLink(9900001, 'it_team_c'));
		$this->assertSame(2, $this->mapper->countByProjectId(9900001));

		// bulk by gids — feeds the resolver's group-leg map
		$bulk = $this->mapper->findByGroupIds(['it_team_a']);
		$byPid = [];
		foreach ($bulk as $e) {
			$byPid[(int)$e->getProjectId()] = $e;
		}
		$this->assertArrayHasKey(9900001, $byPid);
		$this->assertArrayHasKey(9900002, $byPid);
		$this->assertSame('Admin', $byPid[9900002]->getRole());

		$this->assertSame(1, $this->mapper->deleteByProjectAndGroup(9900001, 'it_team_b'));
		$this->assertFalse($this->mapper->hasLink(9900001, 'it_team_b'));
		$this->assertSame(1, $this->mapper->deleteByProjectId(9900001));
		$this->assertSame(1, $this->mapper->deleteByProjectId(9900002));
	}

	public function testUniqueKeyRejectsDuplicatePair(): void
	{
		$this->mapper->insert($this->row(9900001, 'it_dup'));
		$this->expectException(\Throwable::class);
		try {
			$this->mapper->insert($this->row(9900001, 'it_dup', 'Admin'));
		} finally {
			$this->mapper->deleteByProjectId(9900001);
		}
	}
}
