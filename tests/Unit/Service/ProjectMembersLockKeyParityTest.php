<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Service\ProjectGroupService;
use OCA\Ticketcheck\Service\ProjectMemberService;
use PHPUnit\Framework\TestCase;

/**
 * Spec §10 concurrency: link/unlink and member add/remove must serialize on
 * the SAME workflow-lock key. Both services build the key in a private
 * helper — a drift in either literal silently breaks mutual exclusion, so
 * this contract pins byte-identical output.
 */
class ProjectMembersLockKeyParityTest extends TestCase
{
	private static function keyOf(object $service, int $projectId): string
	{
		$m = new \ReflectionMethod($service, 'projectMembersLockKey');
		return (string)$m->invoke($service, $projectId);
	}

	private static function instanceWithoutCtor(string $class): object
	{
		return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
	}

	public function testGroupAndMemberServiceShareTheLockKey(): void
	{
		$groupService = self::instanceWithoutCtor(ProjectGroupService::class);
		$memberService = self::instanceWithoutCtor(ProjectMemberService::class);

		foreach ([1, 3, 42, 999999] as $projectId) {
			self::assertSame(
				self::keyOf($memberService, $projectId),
				self::keyOf($groupService, $projectId),
				"lock keys diverge for project {$projectId} — link/member writes would no longer serialize"
			);
		}
	}

	public function testKeyIsNamespacedPerProject(): void
	{
		$groupService = self::instanceWithoutCtor(ProjectGroupService::class);

		self::assertSame('ticketcheck_proj_members_3', self::keyOf($groupService, 3));
		self::assertNotSame(
			self::keyOf($groupService, 3),
			self::keyOf($groupService, 4),
			'lock key must be per-project, not global'
		);
	}
}
