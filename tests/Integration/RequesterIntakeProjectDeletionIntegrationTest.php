<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\HelpdeskProject;
use OCA\Ticketcheck\Db\HelpdeskProjectMapper;
use OCA\Ticketcheck\Db\ProjectRequesterGroup;
use OCA\Ticketcheck\Db\ProjectRequesterGroupMapper;
use OCA\Ticketcheck\Service\DeletionService;
use Test\TestCase;

/**
 * Live-DB proof of FM-07 / AC-2 (spec requester-intake-2026-12-09): deleting a
 * project removes its requester-intake link rows. The intake mode column dies
 * with the project row by definition; the links live in their own table with
 * no FK, so only the explicit cascade in DeletionService keeps them from
 * becoming orphans. Runs without a wrapping transaction because
 * DeletionService manages its own.
 */
final class RequesterIntakeProjectDeletionIntegrationTest extends TestCase
{
	private HelpdeskProjectMapper $projects;
	private ProjectRequesterGroupMapper $links;
	private DeletionService $deletion;
	private ?int $projectId = null;

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->projects = \OC::$server->get(HelpdeskProjectMapper::class);
		$this->links = \OC::$server->get(ProjectRequesterGroupMapper::class);
		$this->deletion = \OC::$server->get(DeletionService::class);
		$this->projectId = null;
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server) && $this->projectId !== null) {
			try {
				$project = $this->projects->find($this->projectId);
				$this->projects->delete($project);
			} catch (\Throwable) {
				// Already deleted by the test or never created.
			}
		}
		parent::tearDown();
	}

	public function testProjectDeletionCascadesIntakeLinks(): void
	{
		$project = new HelpdeskProject();
		$project->setName('Intake cascade ' . bin2hex(random_bytes(6)));
		$project->setDescription('requester-intake FM-07 AC-2');
		$project->setStatus('active');
		$project->setActive(true);
		$project->setRequesterIntake('groups');
		$project->setCreatedAt(new \DateTime());
		$project->setUpdatedAt(new \DateTime());
		$project->setCreatedBy('admin');
		$project = $this->projects->insert($project);
		$this->projectId = (int)$project->getId();
		self::assertGreaterThan(0, $this->projectId);

		foreach (['teachers', 'helpdesk_requesters'] as $gid) {
			$link = new ProjectRequesterGroup();
			$link->setProjectId($this->projectId);
			$link->setGroupId($gid);
			$link->setAddedAt(new \DateTime());
			$link->setAddedBy('admin');
			$this->links->insert($link);
		}
		self::assertSame(2, $this->links->countByProjectId($this->projectId));

		$result = $this->deletion->deleteEntity('project', $this->projectId, true);
		self::assertTrue((bool)($result['success'] ?? false), 'cascade delete must succeed');
		self::assertSame(
			2,
			(int)(($result['deleted_counts'] ?? [])['requester_group_links'] ?? 0),
			'cascade result must report the removed link count',
		);
		self::assertSame(0, $this->links->countByProjectId($this->projectId), 'link rows must be gone');
		$this->assertSame([], $this->links->findByProjectId($this->projectId));

		$this->projectId = null;
		try {
			$this->projects->find((int)$project->getId());
			self::fail('project row must be deleted');
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			// expected
		}
	}
}
