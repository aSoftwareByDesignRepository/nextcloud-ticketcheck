<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Public;

use OCA\Ticketcheck\Db\HelpdeskCustomer;
use OCA\Ticketcheck\Db\HelpdeskCustomerMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Public\CrmHelpdeskTicketCreateRequest;
use OCA\Ticketcheck\Public\CrmHelpdeskWriteFacade;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\TicketService;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * SU-FM-03: CrmHelpdeskWriteFacade::createTicket (v2).
 */
final class CrmHelpdeskTicketCreateTest extends TestCase
{
	private function facade(array $mocks): CrmHelpdeskWriteFacade
	{
		return new CrmHelpdeskWriteFacade(
			$mocks['projects'] ?? $this->createMock(ProjectService::class),
			$mocks['mapper'] ?? $this->createMock(HelpdeskCustomerMapper::class),
			$mocks['groups'] ?? $this->createMock(IGroupManager::class),
			$mocks['tickets'] ?? $this->createMock(TicketService::class),
			$mocks['session'] ?? $this->createMock(IUserSession::class),
			$mocks['users'] ?? $this->createMock(IUserManager::class),
			new NullLogger(),
		);
	}

	private function request(array $overrides = []): CrmHelpdeskTicketCreateRequest
	{
		return CrmHelpdeskTicketCreateRequest::fromArray(array_merge([
			'actorUid' => 'alice',
			'displayName' => 'Acme GmbH',
			'crmCompanyId' => 7,
			'crmCompanySlug' => 'acme-gmbh',
			'title' => 'Support request via website',
			'description' => 'Printer broken',
			'email' => 'help@acme.example',
			'sourceRef' => 'website-support:req-1',
			'idempotencyKey' => 'req-1',
		], $overrides));
	}

	private function adminGroups(string $uid = 'alice'): IGroupManager
	{
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(
			static fn (string $u, string $g): bool => $g === PermissionService::GROUP_HELPDESK_ADMINS && $u === $uid
		);
		$groups->method('isAdmin')->willReturn(false);
		return $groups;
	}

	public function testCreateTicketEnsuresCustomerAndMintsOneTicket(): void
	{
		$mapper = $this->createMock(HelpdeskCustomerMapper::class);
		$mapper->method('findByName')->willReturn(null);
		$projects = $this->createMock(ProjectService::class);
		$projects->expects(self::once())->method('createCustomer')->willReturn(55);

		$ticket = new Ticket();
		$ticket->setId(900);
		$ticket->setTicketNumber('TC-900');
		$tickets = $this->createMock(TicketService::class);
		$tickets->expects(self::once())->method('createTicket')
			->with(self::callback(static fn (array $d): bool => ($d['customer_id'] ?? null) === 55
				&& ($d['source_ref'] ?? '') === 'website-support:req-1'), false)
			->willReturn($ticket);

		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);

		$result = $this->facade([
			'mapper' => $mapper, 'projects' => $projects, 'groups' => $this->adminGroups(),
			'tickets' => $tickets, 'session' => $session, 'users' => $users,
		])->createTicket($this->request());

		self::assertTrue($result->ok);
		self::assertSame(900, $result->data['ticketId']);
		self::assertSame(55, $result->data['tcCustomerId']);
		self::assertTrue($result->data['createdCustomer']);
	}

	public function testCreateTicketReusesExistingCustomer(): void
	{
		$existing = new HelpdeskCustomer();
		$existing->setId(41);
		$mapper = $this->createMock(HelpdeskCustomerMapper::class);
		$mapper->method('findByName')->willReturn($existing);
		$projects = $this->createMock(ProjectService::class);
		$projects->expects(self::never())->method('createCustomer');

		$ticket = new Ticket();
		$ticket->setId(901);
		$ticket->setTicketNumber('TC-901');
		$tickets = $this->createMock(TicketService::class);
		$tickets->method('createTicket')->willReturn($ticket);

		// Session already bound to alice — no impersonation needed.
		$sessionUser = $this->createMock(IUser::class);
		$sessionUser->method('getUID')->willReturn('alice');
		$sessionMock = $this->createMock(IUserSession::class);
		$sessionMock->method('getUser')->willReturn($sessionUser);

		$result = $this->facade([
			'mapper' => $mapper, 'projects' => $projects, 'groups' => $this->adminGroups(),
			'tickets' => $tickets, 'session' => $sessionMock,
		])->createTicket($this->request());

		self::assertTrue($result->ok);
		self::assertSame(41, $result->data['tcCustomerId']);
		self::assertFalse($result->data['createdCustomer']);
	}

	public function testCreateTicketDeniedForNonAdminActor(): void
	{
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturn(false);
		$groups->method('isAdmin')->willReturn(false);
		$tickets = $this->createMock(TicketService::class);
		$tickets->expects(self::never())->method('createTicket');

		$result = $this->facade(['groups' => $groups, 'tickets' => $tickets])
			->createTicket($this->request());

		self::assertFalse($result->ok);
		self::assertSame('permission_denied', $result->code);
	}
}
