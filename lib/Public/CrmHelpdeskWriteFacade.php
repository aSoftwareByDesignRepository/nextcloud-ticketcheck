<?php

declare(strict_types=1);

/**
 * TicketCheck helpdesk customer write surface for companion CRM apps.
 *
 * Server-side only. ACL mirrors customer administration: helpdesk_admins or
 * Nextcloud admins; never guests (helpdesk_customers).
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Public;

use OCA\Ticketcheck\Db\HelpdeskCustomerMapper;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\TicketService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Server-side only. Not an HTTP surface.
 */
class CrmHelpdeskWriteFacade
{
	/** v2 (SU-FM-03): adds createTicket() for the CUC support webhook. */
	public const FACADE_VERSION = 2;

	private const SLUG_PATTERN = '/^[a-z0-9-]{3,64}$/';
	private const MAX_TITLE_LEN = 200;
	private const MAX_DESCRIPTION_LEN = 20000;

	public function __construct(
		private readonly ProjectService $projectService,
		private readonly HelpdeskCustomerMapper $customerMapper,
		private readonly IGroupManager $groupManager,
		// Optional SU-FM-03 ticket-create seams. Null in hand-built instances
		// (existing tests) → createTicket() fails closed with
		// 'ticket_create_unavailable'; the DI container always injects them.
		private readonly ?TicketService $ticketService = null,
		private readonly ?IUserSession $userSession = null,
		private readonly ?IUserManager $userManager = null,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	public function createCustomer(CrmHelpdeskWriteRequest $req): FacadeResult
	{
		$validation = $this->validateCommon($req, requireExisting: false, requireDisplayName: true);
		if ($validation !== null) {
			return $validation;
		}

		if (!$this->actorMayAdministerCustomers($req->actorUid)) {
			return FacadeResult::failure('permission_denied', 'Actor may not create TicketCheck customers.');
		}

		$existing = $this->customerMapper->findByName($req->displayName);
		if ($existing !== null) {
			return FacadeResult::failure('duplicate_name', 'A helpdesk customer with this name already exists.', [
				'existingTcCustomerId' => (int)$existing->getId(),
			]);
		}

		try {
			$tcCustomerId = $this->projectService->createCustomer(
				$req->displayName,
				$req->email,
				null,
				$req->phone,
				'crm:' . $req->crmCompanySlug,
				$req->actorUid,
			);
		} catch (\Throwable $e) {
			if ($this->isUniqueConstraintViolation($e)
				|| stripos($e->getMessage(), 'already exists') !== false
				|| stripos($e->getMessage(), 'Duplicate') !== false
			) {
				$existing = $this->customerMapper->findByName($req->displayName);
				$data = $existing !== null
					? ['existingTcCustomerId' => (int)$existing->getId()]
					: [];
				return FacadeResult::failure('duplicate_name', 'A helpdesk customer with this name already exists.', $data);
			}
			return FacadeResult::failure('validation_failed', $e->getMessage());
		}

		return FacadeResult::success([
			'tcCustomerId' => $tcCustomerId,
			'displayName' => $req->displayName,
			'created' => true,
		]);
	}

	public function ensureLink(CrmHelpdeskWriteRequest $req): FacadeResult
	{
		$validation = $this->validateCommon($req, requireExisting: true, requireDisplayName: false);
		if ($validation !== null) {
			return $validation;
		}

		if (!$this->actorMayAdministerCustomers($req->actorUid)) {
			return FacadeResult::failure('permission_denied', 'Actor may not link TicketCheck customers.');
		}

		$customerId = (int)$req->existingTcCustomerId;
		try {
			$customer = $this->customerMapper->find($customerId);
		} catch (DoesNotExistException) {
			return FacadeResult::failure('not_found', 'TicketCheck customer not found.');
		}

		return FacadeResult::success([
			'tcCustomerId' => (int)$customer->getId(),
			'displayName' => (string)$customer->getName(),
			'created' => false,
		]);
	}

	/**
	 * SU-FM-03: create a helpdesk ticket for a CRM-linked customer.
	 *
	 * Ensures the TC customer (existing id → findByName → createCustomer),
	 * then mints exactly one ticket with `notifyCustomer=false` — the
	 * caller's channel (website support mail) remains the sender of record,
	 * so no duplicate customer mail leaves TicketCheck. Never throws.
	 */
	public function createTicket(CrmHelpdeskTicketCreateRequest $req): FacadeResult
	{
		if ($this->ticketService === null) {
			return FacadeResult::failure('ticket_create_unavailable', 'Ticket creation is not wired on this instance.');
		}
		if ($req->actorUid === '') {
			return FacadeResult::failure('validation_failed', 'actorUid is required.');
		}
		if (!preg_match(self::SLUG_PATTERN, $req->crmCompanySlug)) {
			return FacadeResult::failure('validation_failed', 'crmCompanySlug must match [a-z0-9-]{3,64}.');
		}
		if ($req->crmCompanyId <= 0) {
			return FacadeResult::failure('validation_failed', 'crmCompanyId must be > 0.');
		}
		if ($req->title === '' || mb_strlen($req->title) > self::MAX_TITLE_LEN) {
			return FacadeResult::failure('validation_failed', 'Title must be 1-200 characters.', ['fields' => ['title']]);
		}
		if ($req->description === '' || mb_strlen($req->description) > self::MAX_DESCRIPTION_LEN) {
			return FacadeResult::failure('validation_failed', 'Description must be 1-20000 characters.', ['fields' => ['description']]);
		}
		if ($req->email !== null && filter_var($req->email, FILTER_VALIDATE_EMAIL) === false) {
			return FacadeResult::failure('validation_failed', 'email is invalid.', ['fields' => ['email']]);
		}
		if (!$this->actorMayAdministerCustomers($req->actorUid)) {
			return FacadeResult::failure('permission_denied', 'Actor may not create TicketCheck tickets.');
		}

		$customer = $this->ensureTicketCustomer($req);
		if ($customer instanceof FacadeResult) {
			return $customer;
		}
		[$tcCustomerId, $createdCustomer] = $customer;

		// TicketService requires an authenticated actor. Web/agent calls may
		// already carry a session (session uid must then equal actorUid —
		// confused-deputy guard, same doctrine as the WhistleCheck facade);
		// server-to-server webhook calls bind actorUid temporarily and
		// restore the previous binding in finally.
		$sessionUid = $this->userSession?->getUser()?->getUID();
		if ($sessionUid !== null && $sessionUid !== $req->actorUid) {
			return FacadeResult::failure('permission_denied', 'Actor does not match session user.');
		}
		$impersonated = $sessionUid === null;
		$user = null;
		if ($impersonated) {
			$user = $this->userManager?->get($req->actorUid);
			if ($user === null || !$user->isEnabled()) {
				return FacadeResult::failure('permission_denied', 'Unknown or disabled acting user.');
			}
			$this->userSession?->setUser($user);
		}

		try {
			$ticket = $this->ticketService->createTicket([
				'title' => $req->title,
				'description' => $req->description,
				'category' => $req->category,
				'priority' => $req->priority,
				'customer_id' => $tcCustomerId,
				'customer_email' => $req->email,
				'customer_name' => $req->displayName !== '' ? $req->displayName : $req->email,
				'source_ref' => $req->sourceRef ?? 'website-support',
			], false);
		} catch (\Throwable $e) {
			$this->logger?->error('CrmHelpdeskWriteFacade createTicket failed: ' . get_class($e) . ' @ ' . $e->getFile() . ':' . $e->getLine());
			return FacadeResult::failure('internal_error', 'Ticket creation failed.');
		} finally {
			if ($impersonated) {
				$this->userSession?->setUser(null);
			}
		}

		return FacadeResult::success([
			'ticketId' => (int)$ticket->getId(),
			'ticketNumber' => (string)$ticket->getTicketNumber(),
			'tcCustomerId' => $tcCustomerId,
			'createdCustomer' => $createdCustomer,
		]);
	}

	/**
	 * Resolve the TC customer id for a ticket-create request.
	 *
	 * @return array{0:int,1:bool}|FacadeResult [tcCustomerId, created] or a failure result
	 */
	private function ensureTicketCustomer(CrmHelpdeskTicketCreateRequest $req): array|FacadeResult
	{
		if ($req->existingTcCustomerId !== null && $req->existingTcCustomerId > 0) {
			try {
				$customer = $this->customerMapper->find($req->existingTcCustomerId);
			} catch (DoesNotExistException) {
				return FacadeResult::failure('not_found', 'TicketCheck customer not found.');
			}
			return [(int)$customer->getId(), false];
		}

		if ($req->displayName === '') {
			return FacadeResult::failure('validation_failed', 'displayName is required.', ['fields' => ['displayName']]);
		}

		$existing = $this->customerMapper->findByName($req->displayName);
		if ($existing !== null) {
			return [(int)$existing->getId(), false];
		}

		try {
			$tcCustomerId = $this->projectService->createCustomer(
				$req->displayName,
				$req->email,
				null,
				$req->phone,
				'crm:' . $req->crmCompanySlug,
				$req->actorUid,
			);
		} catch (\Throwable $e) {
			if ($this->isUniqueConstraintViolation($e)
				|| stripos($e->getMessage(), 'already exists') !== false
				|| stripos($e->getMessage(), 'Duplicate') !== false
			) {
				$existing = $this->customerMapper->findByName($req->displayName);
				if ($existing !== null) {
					return [(int)$existing->getId(), false];
				}
			}
			$this->logger?->error('CrmHelpdeskWriteFacade ensure customer failed: ' . get_class($e));
			return FacadeResult::failure('validation_failed', 'Could not ensure the TicketCheck customer.');
		}

		return [(int)$tcCustomerId, true];
	}

	private function actorMayAdministerCustomers(string $actorUid): bool
	{
		if ($actorUid === '') {
			return false;
		}
		// Guests must never administer the customer directory (CUC write path).
		if ($this->groupManager->isInGroup($actorUid, PermissionService::GROUP_HELPDESK_CUSTOMERS)) {
			return false;
		}
		return $this->groupManager->isAdmin($actorUid)
			|| $this->groupManager->isInGroup($actorUid, PermissionService::GROUP_HELPDESK_ADMINS);
	}

	private function validateCommon(
		CrmHelpdeskWriteRequest $req,
		bool $requireExisting,
		bool $requireDisplayName,
	): ?FacadeResult {
		if ($req->actorUid === '') {
			return FacadeResult::failure('validation_failed', 'actorUid is required.');
		}
		if ($req->crmCompanyId <= 0) {
			return FacadeResult::failure('validation_failed', 'crmCompanyId must be > 0.');
		}
		if (!preg_match(self::SLUG_PATTERN, $req->crmCompanySlug)) {
			return FacadeResult::failure('validation_failed', 'crmCompanySlug must match [a-z0-9-]{3,64}.');
		}
		if ($requireDisplayName && $req->displayName === '') {
			return FacadeResult::failure('validation_failed', 'displayName is required.');
		}
		if ($req->email !== null && filter_var($req->email, FILTER_VALIDATE_EMAIL) === false) {
			return FacadeResult::failure('validation_failed', 'email is invalid.');
		}
		if ($requireExisting && ($req->existingTcCustomerId === null || $req->existingTcCustomerId <= 0)) {
			return FacadeResult::failure('validation_failed', 'existingTcCustomerId is required.');
		}

		return null;
	}

	private function isUniqueConstraintViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof \Throwable && $this->isUniqueConstraintViolation($previous);
	}
}
