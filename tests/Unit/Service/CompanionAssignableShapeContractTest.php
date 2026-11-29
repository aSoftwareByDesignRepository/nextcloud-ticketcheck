<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Db\TicketWatcherMapper;
use OCA\Ticketcheck\Service\CompanionNotificationService;
use OCA\Ticketcheck\Service\CompanionTicketService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\TicketService;
use OCA\Ticketcheck\Service\TicketWatcherService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * NN-14 / spec §13: the companion assignable endpoint response shape is
 * frozen — every entry is exactly {id, displayName}. Group-derived
 * members may only ADD array items, never new keys. The shipped mobile
 * app deserializes on this contract.
 */
class CompanionAssignableShapeContractTest extends TestCase
{
	private ProjectService&MockObject $projects;
	private IGroupManager&MockObject $groups;
	private CompanionTicketService $service;

	protected function setUp(): void
	{
		$this->projects = $this->createMock(ProjectService::class);
		$this->groups = $this->createMock(IGroupManager::class);

		$ticket = new Ticket();
		$ticket->setId(7);
		$ticket->setProjectId(42);

		$tickets = $this->createMock(TicketService::class);
		$tickets->method('getActiveTicket')->with(7)->willReturn($ticket);

		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canViewTicket')->with($ticket)->willReturn(true);
		$permissions->method('canEditTicket')->with($ticket)->willReturn(true);

		$this->service = new CompanionTicketService(
			$this->createStub(TicketMapper::class),
			$tickets,
			$permissions,
			$this->createStub(AttachmentMapper::class),
			$this->projects,
			$this->createStub(IUserManager::class),
			$this->groups,
			$this->createStub(CompanionNotificationService::class),
			$this->createStub(TicketWatcherService::class),
			$this->createStub(TicketWatcherMapper::class),
			$this->createStub(LoggerInterface::class),
			$this->createStub(TicketWorkflowLock::class),
		);
	}

	public function testGroupDerivedMemberAddsItemWithoutNewKeys(): void
	{
		// Effective roster: one direct + one group-derived member. The
		// group leg only adds an item — the entry shape stays {id,displayName}.
		$this->projects->method('getEffectiveProjectMembers')->with(42)->willReturn([
			['user_id' => 'alice', 'user_name' => 'Alice Direct', 'via' => 'direct'],
			['user_id' => 'bob', 'user_name' => 'Bob ViaGroup', 'via' => 'groups'],
		]);
		$this->groups->method('get')->willReturn(null);

		$out = $this->service->assignableUsers(7, '', 25);

		self::assertCount(2, $out);
		foreach ($out as $entry) {
			self::assertSame(['id', 'displayName'], array_keys($entry),
				'companion assignable entries must carry exactly id+displayName — shape is frozen for shipped clients');
		}
		self::assertSame('alice', $out[0]['id']);
		self::assertSame('bob', $out[1]['id']);
		self::assertSame('Bob ViaGroup', $out[1]['displayName']);
	}

	public function testExpansionFailureFallsBackToGroupLegs(): void
	{
		$this->projects->method('getEffectiveProjectMembers')->willThrowException(new \RuntimeException('ldap down'));
		$this->groups->method('get')->willReturn(null);

		$out = $this->service->assignableUsers(7, '', 25);
		self::assertSame([], $out, 'expansion failure degrades to other legs — never a 500');
	}
}
