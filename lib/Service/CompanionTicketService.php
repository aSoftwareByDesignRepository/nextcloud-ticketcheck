<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\Comment;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Db\TicketWatcherMapper;
use OCA\Ticketcheck\Exception\CompanionConflictException;
use OCA\Ticketcheck\Exception\CompanionNotFoundException;
use OCA\Ticketcheck\Exception\CompanionValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Companion JSON surface over TicketService (agent inbox / detail / mutations /
 * watchers / create / bulk status / attachments).
 *
 * All ticket IDs entering this service pass the uniform not-found oracle:
 * missing and forbidden are indistinguishable (CompanionNotFoundException).
 */
class CompanionTicketService
{
	public const BULK_MAX = 25;

	private const OPEN_STATUSES = [
		Ticket::STATUS_NEW,
		Ticket::STATUS_IN_PROGRESS,
		Ticket::STATUS_WAITING,
	];

	private const QUEUES = ['open', 'mine', 'waiting', 'watching', 'team'];

	public function __construct(
		private readonly TicketMapper $ticketMapper,
		private readonly TicketService $ticketService,
		private readonly PermissionService $permissions,
		private readonly AttachmentMapper $attachmentMapper,
		private readonly ProjectService $projectService,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly CompanionNotificationService $notifications,
		private readonly TicketWatcherService $watcherService,
		private readonly TicketWatcherMapper $watcherMapper,
		private readonly LoggerInterface $logger,
		private readonly TicketWorkflowLock $workflowLock,
		private readonly ?TicketCategoryService $ticketCategories = null,
		private readonly ?TicketResourceService $ticketResources = null,
		private readonly ?TicketAssigneeService $assigneeService = null,
		private readonly ?TicketStatusService $ticketStatuses = null,
		private readonly ?TicketFilesAttachmentService $filesAttachments = null,
	) {
	}

	private function openStatusKeys(): array {
		if ($this->ticketStatuses !== null) {
			return $this->ticketStatuses->openKeys();
		}
		return [Ticket::STATUS_NEW, Ticket::STATUS_IN_PROGRESS, Ticket::STATUS_WAITING];
	}
	private function waitingStatusKeys(): array {
		if ($this->ticketStatuses !== null) {
			return $this->ticketStatuses->waitingKeys();
		}
		return [Ticket::STATUS_WAITING];
	}
	private function statusLabel(string $status): string {
		return $this->ticketStatuses !== null ? $this->ticketStatuses->labelFor($status) : $status;
	}
	private function statusStateClass(string $status): string {
		return $this->ticketStatuses !== null ? $this->ticketStatuses->stateClassFor($status) : (in_array($status, ['done','closed','resolved'], true) ? 'closed' : ($status === 'waiting' ? 'waiting' : 'open'));
	}

	/**
	 * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
	 */
	public function inbox(
		string $uid,
		string $queue,
		?string $cursor,
		int $limit,
		?int $projectId = null,
		?string $priority = null,
	): array {
		$limit = max(1, min(50, $limit));
		if (!in_array($queue, self::QUEUES, true)) {
			throw new CompanionValidationException('invalid_queue', 'queue must be open|mine|waiting|watching|team');
		}
		if ($projectId !== null && $projectId < 1) {
			throw new CompanionValidationException('invalid_project', 'projectId must be a positive integer');
		}
		if ($priority !== null && !in_array($priority, Ticket::getPriorities(), true)) {
			throw new CompanionValidationException('invalid_priority', 'Unknown priority filter');
		}

		$statuses = match ($queue) {
			'waiting' => $this->waitingStatusKeys(),
			default => $this->openStatusKeys(),
		};
		$assignedTo = $queue === 'mine' ? $uid : null;
		$watchedBy = $queue === 'watching' ? $uid : null;
		// NH-01 "my team" queue: live group membership resolves the set.
		$teamGroupIds = $queue === 'team' ? $this->userGroupIds($uid) : null;
		$decoded = $this->decodeCursor($cursor);

		// Fetch extra rows so permission filtering still fills a page.
		$fetch = min(200, ($limit + 1) * 4);
		$tickets = $this->ticketMapper->findCompanionInboxPage(
			$statuses,
			$assignedTo,
			$decoded['updatedAt'] ?? null,
			$decoded['id'] ?? null,
			$fetch,
			$projectId,
			$priority,
			$watchedBy,
			$teamGroupIds,
		);

		$items = [];
		foreach ($tickets as $ticket) {
			if (!$this->permissions->canViewTicket($ticket)) {
				continue;
			}
			$items[] = $this->serializeInboxItem($ticket);
			if (count($items) > $limit) {
				break;
			}
		}

		$hasMore = count($items) > $limit;
		if ($hasMore) {
			array_pop($items);
		}

		$nextCursor = null;
		if ($hasMore && count($items) > 0) {
			$tail = $items[count($items) - 1];
			$nextCursor = $this->encodeCursorFromParts((string)$tail['updatedAtRaw'], (int)$tail['id']);
		}

		// Strip internal cursor helper field.
		$items = array_map(static function (array $row): array {
			unset($row['updatedAtRaw']);
			return $row;
		}, $items);

		return ['items' => array_values($items), 'nextCursor' => $nextCursor];
	}

	/**
	 * Queue counts for the Home screen. Companion users are agents/admins and
	 * see every ticket (role gate), so plain COUNT queries are accurate.
	 *
	 * @return array{hasTickets: bool, open: int, mine: int, waiting: int, watching: int, unassigned: int, slaBreachCount: int, slaOldestBreachMinutes: ?int}
	 */
	public function queueCounts(string $uid): array
	{
		$open = $this->openStatusKeys();
		$now = new \DateTimeImmutable();
		$oldestBreachDue = $this->ticketMapper->oldestSlaBreach($open, $now);

		// C-05 edge "agent with no queues → CTA": an agent who has never been
		// assigned or watched a ticket (any status) gets the widget's CTA
		// face instead of permanent zero-counts. statuses=null = all rows.
		$hasAssigned = $this->ticketMapper->countCompanionQueue(null, $uid, null) > 0;
		$hasWatched = $this->ticketMapper->countCompanionQueue(null, null, $uid) > 0;
		$hasTickets = $hasAssigned || $hasWatched;

		return [
			'hasTickets' => $hasTickets,
			'open' => $this->ticketMapper->countCompanionQueue($open, null, null),
			'mine' => $this->ticketMapper->countCompanionQueue($open, $uid, null),
			'waiting' => $this->ticketMapper->countCompanionQueue($this->waitingStatusKeys(), null, null),
			'watching' => $this->ticketMapper->countCompanionQueue($open, null, $uid),
			// IGroupManager::getUserGroupIds takes IUser, not a uid string.
			'team' => $this->ticketMapper->countCompanionQueue(
				$open, null, null, $this->userGroupIds($uid)
			),
			'unassigned' => $this->ticketMapper->countUnassignedOpen($open),
			'slaBreachCount' => $this->ticketMapper->countSlaBreachedOpen($open, $now),
			'slaOldestBreachMinutes' => $oldestBreachDue === null
				? null
				: max(0, intdiv($now->getTimestamp() - (new \DateTimeImmutable($oldestBreachDue))->getTimestamp(), 60)),
		];
	}

	/**
	 * uid → group ids, fail-closed on a deleted/missing user.
	 *
	 * @return string[]
	 */
	private function userGroupIds(string $uid): array
	{
		$user = $this->userManager->get($uid);
		return $user !== null ? $this->groupManager->getUserGroupIds($user) : [];
	}

	/**
	 * Visible projects + priorities + statuses for inbox filters and create form.
	 *
	 * @return array{projects: list<array{id: int, name: string}>, priorities: list<string>, statuses: list<string>}
	 */
	public function filterOptions(): array
	{
		$projects = [];
		try {
			foreach ($this->projectService->getAllProjects(500, 0, false) as $project) {
				if (!is_array($project)) {
					continue;
				}
				$id = (int)($project['id'] ?? 0);
				$name = (string)($project['name'] ?? '');
				if ($id > 0 && $name !== '') {
					$projects[] = ['id' => $id, 'name' => $name];
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Companion filter options: project list failed', ['exception' => $e]);
		}

		// Dynamic ticket categories as {key,label} pairs — the companion
		// renders labels verbatim (no client-side enum translation).
		$categories = [];
		try {
			if ($this->ticketCategories !== null) {
				$categories = $this->ticketCategories->options();
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Companion filter options: category list failed', ['exception' => $e]);
		}
		if ($categories === []) {
			foreach (Ticket::getCategories() as $key) {
				$categories[] = ['key' => $key, 'label' => $key];
			}
		}

		$statuses = Ticket::getStatuses();
		$statusCatalog = [];
		if ($this->ticketStatuses !== null) {
			try {
				$statusCatalog = $this->ticketStatuses->options(null, false);
				$statuses = array_values(array_map(static fn(array $row): string => (string)$row['key'], $statusCatalog));
			} catch (\Throwable $e) {
				$this->logger->warning('Companion filter options: status registry failed', ['exception' => $e]);
			}
		}

		return [
			'projects' => $projects,
			'priorities' => Ticket::getPriorities(),
			'statuses' => $statuses,
			'statusCatalog' => $statusCatalog,
			'categories' => $categories,
			'resources' => $this->ticketResources !== null ? $this->ticketResources->options() : [],
			'defaultCategory' => $this->ticketCategories !== null
				? $this->ticketCategories->defaultKey()
				: Ticket::CATEGORY_GENERAL,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function detail(int $id, string $uid): array
	{
		$ticket = $this->requireVisibleTicket($id);
		$canViewInternal = $this->permissions->canViewInternalNotes($ticket);
		// Tombstones only on staff surfaces (canViewInternal); requester-scope
		// readers never receive deleted comment rows.
		$comments = $this->ticketService->getComments($id, $canViewInternal, $canViewInternal);

		// visibility of an attachment derives from its owning comment.
		$internalCommentIds = [];
		foreach ($this->ticketService->getComments($id, true) as $comment) {
			if ($comment->getIsInternal()) {
				$internalCommentIds[(int)$comment->getId()] = true;
			}
		}

		$attachments = [];
		foreach ($this->attachmentMapper->findByTicketId($id) as $attachment) {
			if (!$this->ticketService->canViewerAccessAttachment($attachment, $canViewInternal)) {
				continue;
			}
			$attachments[] = $this->serializeAttachment($attachment, $internalCommentIds);
		}

		return [
			'ticket' => $this->serializeTicket($ticket),
			'comments' => array_map(fn (Comment $c): array => $this->serializeComment($c, $ticket), $comments),
			'attachments' => $attachments,
			'allowedTransitions' => $this->allowedTransitions($ticket->getStatus()),
			'canAssign' => $this->permissions->canEditTicket($ticket),
			// Selective move entry gate (spec §9.4): the server is the only
			// authority on canEditTicket — absent/false hides Select mode.
			'canMoveItems' => $this->permissions->canEditTicket($ticket),
			// NH-01: server decides whether the actor may claim (live member
			// of a queued group) — clients never compute group membership.
			'claimable' => $this->assigneeService !== null
				&& $this->assigneeService->getClaimableGroupIds($id, $uid) !== [],
			'watching' => $this->watcherMapper->isWatching($id, $uid),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function addComment(int $id, string $uid, string $body, string $visibility, int $version): array
	{
		$body = trim($body);
		if ($body === '' || mb_strlen($body) > 10000) {
			throw new CompanionValidationException('invalid_body', 'Comment body must be 1…10000 characters');
		}
		if (!in_array($visibility, ['public', 'internal'], true)) {
			throw new CompanionValidationException('invalid_visibility', 'visibility must be public|internal');
		}

		$editableTicket = $this->requireEditableTicket($id);
		// CAS must run inside TicketService's exclusive lock (assertAuthorized).

		// Web parity: agents without internal-note permission cannot force internal visibility.
		$isInternal = $visibility === 'internal' && $this->permissions->canCreateInternalNotes($editableTicket);
		$comment = $this->guardTicketWorkflow(fn (): Comment => $this->ticketService->addComment(
			$id,
			$body,
			$isInternal,
			false,
			function (Ticket $t) use ($version): void {
				$this->assertCanEdit($t);
				$this->assertVersion($t, $version);
			},
		));

		$fresh = $this->ticketService->getActiveTicket($id);

		return [
			'comment' => $this->serializeComment($comment, $fresh),
			'ticket' => [
				'id' => $fresh->getId(),
				'version' => $this->ticketVersion($fresh),
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function changeStatus(int $id, string $uid, string $status, int $version): array
	{
		$ticket = $this->requireEditableTicket($id);
		$updated = $this->applyStatusTransition($ticket, $uid, $status, $version);

		return [
			'ticket' => $this->serializeTicket($updated),
		];
	}

	/**
	 * Bulk status change (max BULK_MAX tickets, per-item results).
	 * Every ticket id MUST have a CAS version in $versions (no silent no-CAS path).
	 *
	 * @param array<mixed> $ticketIds raw request values; each entry is validated
	 * @param array<int, int> $versions ticketId => version CAS map (required per id)
	 * @return array{results: list<array{id: int, ok: bool, error?: string}>}
	 */
	public function bulkStatus(string $uid, array $ticketIds, string $status, array $versions = []): array
	{
		$normalizedIds = [];
		foreach ($ticketIds as $rawId) {
			if (!is_int($rawId) && !(is_string($rawId) && ctype_digit($rawId))) {
				throw new CompanionValidationException('invalid_ticket_ids', 'ticketIds must be positive integers');
			}
			$intId = (int)$rawId;
			if ($intId < 1) {
				throw new CompanionValidationException('invalid_ticket_ids', 'ticketIds must be positive integers');
			}
			$normalizedIds[$intId] = true;
		}
		$ids = array_keys($normalizedIds);
		if ($ids === []) {
			throw new CompanionValidationException('invalid_ticket_ids', 'ticketIds must not be empty');
		}
		if (count($ids) > self::BULK_MAX) {
			throw new CompanionValidationException('too_many_tickets', 'At most 25 tickets per bulk request');
		}
		try {
			$normalizedStatus = $this->normalizeTransitionStatus($status);
		} catch (CompanionValidationException $e) {
			throw new CompanionValidationException('invalid_status', 'Unknown status');
		}

		$results = [];
		foreach ($ids as $ticketId) {
			try {
				if (!array_key_exists($ticketId, $versions)) {
					$results[] = ['id' => $ticketId, 'ok' => false, 'error' => 'version_required'];
					continue;
				}
				$ticket = $this->requireEditableTicket($ticketId);
				$this->applyStatusTransition($ticket, $uid, $normalizedStatus, $versions[$ticketId]);
				$results[] = ['id' => $ticketId, 'ok' => true];
			} catch (CompanionNotFoundException) {
				$results[] = ['id' => $ticketId, 'ok' => false, 'error' => 'ticket_not_found'];
			} catch (CompanionConflictException $e) {
				$results[] = ['id' => $ticketId, 'ok' => false, 'error' => $e->getErrorCode()];
			} catch (CompanionValidationException $e) {
				$results[] = ['id' => $ticketId, 'ok' => false, 'error' => $e->getErrorCode()];
			} catch (\Throwable $e) {
				$this->logger->error('Companion bulk status failed for ticket', [
					'ticket_id' => $ticketId,
					'exception' => $e,
				]);
				$results[] = ['id' => $ticketId, 'ok' => false, 'error' => 'operation_failed'];
			}
		}

		return ['results' => $results];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function assign(int $id, string $actorUid, ?string $assignee, int $version): array
	{
		$this->requireEditableTicket($id);

		$updated = $this->guardTicketWorkflow(fn (): Ticket => $this->ticketService->assignTicket(
			$id,
			$assignee,
			function (Ticket $t) use ($version): void {
				$this->assertCanEdit($t);
				$this->assertVersion($t, $version);
			},
		));

		return [
			'ticket' => $this->serializeTicket($updated),
		];
	}

	/**
	 * @return list<array{id: string, displayName: string}>
	 */
	public function assignableUsers(int $id, string $query, int $limit): array
	{
		$ticket = $this->requireEditableTicket($id);
		$limit = max(5, min(50, $limit));
		$query = trim($query);
		$needle = $query !== '' ? mb_strtolower($query, 'UTF-8') : '';
		$out = [];
		$seen = [];

		// Project member leg first — effective roster (direct ∪ group legs),
		// mirrors the web assignable picker (spec §9.4). Shape stays
		// {id, displayName}; group-derived users only ADD items.
		$projectId = $ticket->getProjectId();
		if ($projectId !== null && (int)$projectId > 0) {
			try {
				foreach ($this->projectService->getEffectiveProjectMembers((int)$projectId) as $member) {
					$uid = (string)($member['user_id'] ?? '');
					if ($uid === '' || isset($seen[$uid])) {
						continue;
					}
					$display = (string)($member['user_name'] ?? $uid);
					if ($needle !== '') {
						$hay = mb_strtolower($uid . ' ' . $display, 'UTF-8');
						if (!str_contains($hay, $needle)) {
							continue;
						}
					}
					$seen[$uid] = true;
					$out[] = ['id' => $uid, 'displayName' => $display];
					if (count($out) >= $limit) {
						return $out;
					}
				}
			} catch (\Throwable) {
				// expansion failure must not break the picker — fall through to groups
			}
		}

		foreach ([PermissionService::GROUP_HELPDESK_ADMINS, PermissionService::GROUP_HELPDESK_AGENTS] as $groupId) {
			$group = $this->groupManager->get($groupId);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$uid = $user->getUID();
				if (isset($seen[$uid]) || $this->groupManager->isInGroup($uid, PermissionService::GROUP_HELPDESK_CUSTOMERS)) {
					continue;
				}
				$display = $user->getDisplayName();
				if ($needle !== '') {
					$hay = mb_strtolower($uid . ' ' . $display, 'UTF-8');
					if (!str_contains($hay, $needle)) {
						continue;
					}
				}
				$seen[$uid] = true;
				$out[] = ['id' => $uid, 'displayName' => $display];
				if (count($out) >= $limit) {
					return $out;
				}
			}
		}

		return $out;
	}

	/**
	 * Watch or unwatch a ticket for the calling agent.
	 *
	 * CAS is asserted **inside** TicketWorkflowLock against a freshly loaded row so a
	 * concurrent comment/status cannot TOCTOU-bypass the version check. WatcherService
	 * re-enters the same lock (request-local nesting). The response always returns the
	 * live ticket version (never a stale pre-lock snapshot).
	 *
	 * @return array{watching: bool, ticket: array{id: int, version: int}}
	 */
	public function setWatching(int $id, string $uid, bool $watching, int $version): array
	{
		$this->requireEditableTicket($id);

		$this->guardTicketWorkflow(function () use ($id, $uid, $watching, $version): void {
			$this->workflowLock->withTicketLocks(
				[$id],
				function () use ($id, $uid, $watching, $version): void {
					$ticket = $this->ticketService->getActiveTicket($id);
					$this->assertCanEdit($ticket);
					$this->assertVersion($ticket, $version);

					if ($watching) {
						if (!$this->watcherMapper->isWatching($id, $uid)) {
							try {
								$this->watcherService->addWatcher($id, $uid);
							} catch (\InvalidArgumentException $e) {
								throw $this->mapWatcherException($e);
							}
						}
						return;
					}

					try {
						// deleteByTicketAndUser is idempotent: unwatching twice is a no-op.
						$this->watcherService->removeWatcher($id, $uid);
					} catch (\InvalidArgumentException $e) {
						throw $this->mapWatcherException($e);
					}
				},
				'TicketCheck companion watch',
			);
		});

		$fresh = $this->ticketService->getActiveTicket($id);
		return [
			'watching' => $this->watcherMapper->isWatching($id, $uid),
			'ticket' => [
				'id' => (int)$fresh->getId(),
				'version' => $this->ticketVersion($fresh),
			],
		];
	}

	/**
	 * Create a ticket from the companion (project-scoped, ACL parity with web store()).
	 *
	 * @param list<string>|null $resources
	 * @return array<string, mixed> detail payload of the created ticket
	 */
	public function create(string $uid, ?int $projectId, string $title, string $description, string $priority, ?string $category = null, ?array $resources = null): array
	{
		if ($projectId === null || $projectId < 1) {
			throw new CompanionValidationException('project_required', 'projectId is required');
		}

		$title = trim($title);
		$description = trim($description);
		if ($title === '' || mb_strlen($title) > 255) {
			throw new CompanionValidationException('invalid_title', 'Title must be 1…255 characters');
		}
		if ($description === '' || mb_strlen($description) > 50000) {
			throw new CompanionValidationException('invalid_description', 'Description must be 1…50000 characters');
		}
		if (!in_array($priority, Ticket::getPriorities(), true)) {
			throw new CompanionValidationException('invalid_priority', 'Unknown priority');
		}
		// Category boundary: explicit value must be a selectable (enabled)
		// key; absent/null falls through to the configured default. A null
		// service falls back to the builtin enum — never skip validation.
		if ($category !== null && $category !== '') {
			$normalized = strtolower(trim($category));
			$valid = $this->ticketCategories !== null
				? $this->ticketCategories->isEnabledKey($normalized)
				: in_array($normalized, Ticket::getCategories(), true);
			if (!$valid) {
				throw new CompanionValidationException('invalid_category', 'Unknown category');
			}
		}

		$data = [
			'title' => $title,
			'description' => $description,
			'priority' => $priority,
			'project_id' => $projectId,
			'created_by_guest' => false,
		];
		if ($category !== null && trim($category) !== '') {
			$data['category'] = strtolower(trim($category));
		}
		$resourceKeys = [];
		if ($resources !== null && $this->ticketResources !== null) {
			try {
				$resourceKeys = $this->ticketResources->resolveWriteKeys($resources);
			} catch (\Throwable) {
				throw new CompanionValidationException('invalid_resource', 'Unknown resource');
			}
		}

		$project = null;
		try {
			$project = $this->projectService->getProject($projectId);
		} catch (\Throwable) {
			$project = null;
		}
		if ($project === null) {
			throw new CompanionValidationException('invalid_project', 'Project not found');
		}
		if (isset($project['active']) && (int)$project['active'] === 0) {
			throw new CompanionValidationException('project_inactive', 'Project is inactive');
		}
		// Web parity: project customer becomes the ticket customer.
		if (!empty($project['customer_id'])) {
			try {
				$customer = $this->projectService->getCustomer((int)$project['customer_id']);
				if ($customer !== null) {
					$data['customer_id'] = (int)$project['customer_id'];
					$data['customer_name'] = (string)($customer['name'] ?? '');
					$data['customer_email'] = (string)($customer['email'] ?? '');
				}
			} catch (\Throwable) {
				// fall back to creator identity below
			}
		}

		// Web parity: fall back to the creating agent's identity.
		if (empty($data['customer_email'])) {
			$email = trim((string)$this->permissions->getCurrentUserEmail());
			// Agents without a profile email must still be able to file tickets;
			// TicketService otherwise rejects with "Customer email is required".
			$data['customer_email'] = $email !== '' ? $email : ($uid . '@ticketcheck.invalid');
		}
		if (empty($data['customer_name'])) {
			$data['customer_name'] = $this->permissions->getCurrentUserDisplayName();
		}

		try {
			$ticket = $this->ticketService->createTicket($data);
		} catch (\Exception $e) {
			if (str_starts_with($e->getMessage(), 'Validation failed')) {
				throw new CompanionValidationException('validation_failed', $e->getMessage());
			}
			throw $e;
		}
		if ($resourceKeys !== [] && $this->ticketResources !== null) {
			// Re-validate inside the shared guard so a catalog delete/disable
			// racing the earlier resolve cannot land doomed keys (NN-11).
			// A map-write or re-validation failure soft-fails like the web
			// path: the ticket is real, its resource set is honestly empty,
			// and an idempotent retry replays THIS response — never a 422/500
			// phantom that would mint a duplicate on retry.
			try {
				$this->ticketResources->withResourceWriteGuard(function () use ($ticket, $resourceKeys) {
					$this->ticketResources->assertEnabledKeys($resourceKeys);
					$this->ticketResources->setForTicket((int)$ticket->getId(), $resourceKeys);
				});
			} catch (\Throwable $e) {
				$this->logger->error('Companion resource attach failed after create', [
					'exception' => $e,
					'ticket_id' => $ticket->getId(),
				]);
			}
		}

		// Customer confirmation mail already fanned out inside
		// TicketService::createTicket — identical legs as the web/portal
		// create paths (US-07/MH-10 parity, soft-fail inside the dispatcher).

		return $this->detail((int)$ticket->getId(), $uid);
	}

	/**
	 * Persist a validated companion upload as a ticket-level (public) attachment.
	 *
	 * @return array{attachment: array<string, mixed>, ticket: array{id: int, version: int}}
	 */
	public function addUploadedAttachment(
		int $id,
		string $tmpPath,
		string $originalName,
		int $fileSize,
		string $mimeType,
		int $version,
	): array {
		$this->requireEditableTicket($id);

		try {
			$attachment = $this->ticketService->addAttachmentFromUploadedFile(
				$id,
				$tmpPath,
				$originalName,
				$fileSize,
				$mimeType,
				null,
				false,
				function (Ticket $t) use ($version): void {
					$this->assertCanEdit($t);
					$this->assertVersion($t, $version);
				},
				false,
			);
		} catch (CompanionConflictException $e) {
			throw $e;
		} catch (CompanionNotFoundException $e) {
			throw $e;
		} catch (\Exception $e) {
			$this->logger->error('Companion attachment upload failed', [
				'ticket_id' => $id,
				'exception' => $e,
			]);
			throw new CompanionValidationException('attachment_upload_failed', 'Attachment could not be stored');
		}

		$fresh = $this->ticketService->getActiveTicket($id);

		return [
			'attachment' => $this->serializeAttachment($attachment, []),
			'ticket' => [
				'id' => (int)$fresh->getId(),
				'version' => $this->ticketVersion($fresh),
			],
		];
	}

	/**
	 * Attach an actor-copied Files temp file through the same CAS/workflow-locked
	 * authority and wire shape as a companion device upload.
	 *
	 * @return array{attachment:array<string,mixed>,ticket:array{id:int,version:int}}
	 */
	public function addFilesAttachment(
		int $id,
		string $actorUid,
		int $fileId,
		int $version,
	): array {
		$this->requireEditableTicket($id);
		if ($this->filesAttachments === null) {
			throw new CompanionValidationException('files_attach_unavailable', 'files_attach_unavailable');
		}

		try {
			$attachment = $this->filesAttachments->attachFileToTicket(
				$id,
				$actorUid,
				$fileId,
				null,
				function (Ticket $t) use ($version): void {
					$this->assertCanEdit($t);
					$this->assertVersion($t, $version);
				},
				false,
				false,
			);
		} catch (CompanionConflictException $e) {
			throw $e;
		} catch (CompanionNotFoundException $e) {
			throw $e;
		} catch (\InvalidArgumentException $e) {
			// Files validation/not-found keys are part of the companion wire
			// contract and must reach CompanionController's stable error mapper.
			throw $e;
		} catch (\Exception $e) {
			$this->logger->error('Companion Files attachment failed', [
				'ticket_id' => $id,
				'exception' => $e,
			]);
			throw new CompanionValidationException('attachment_upload_failed', 'Attachment could not be stored');
		}

		$fresh = $this->ticketService->getActiveTicket($id);
		return [
			'attachment' => $this->serializeAttachment($attachment, []),
			'ticket' => [
				'id' => (int)$fresh->getId(),
				'version' => $this->ticketVersion($fresh),
			],
		];
	}

	/**
	 * Resolve an attachment for download with the uniform not-found oracle.
	 */
	public function attachmentForDownload(int $ticketId, int $attachmentId): Attachment
	{
		$visibleTicket = $this->requireVisibleTicket($ticketId);

		$attachment = null;
		foreach ($this->attachmentMapper->findByTicketId($ticketId) as $candidate) {
			if ((int)$candidate->getId() === $attachmentId) {
				$attachment = $candidate;
				break;
			}
		}
		if ($attachment === null) {
			// AF24: uniform opacity with ticket IDOR (no attachment existence oracle).
			throw new CompanionNotFoundException();
		}
		if (!$this->ticketService->canViewerAccessAttachment($attachment, $this->permissions->canViewInternalNotes($visibleTicket))) {
			throw new CompanionNotFoundException();
		}
		return $attachment;
	}

	private function normalizeTransitionStatus(string $status): string
	{
		if ($this->ticketStatuses !== null) {
			try {
				return $this->ticketStatuses->resolveWriteKey($status, false);
			} catch (\InvalidArgumentException $e) {
				throw new CompanionValidationException('VALIDATION_FAILED', 'invalid_status');
			}
		}
		$normalizedStatus = Ticket::normalizeStatus($status);
		if ($normalizedStatus === null || !in_array($normalizedStatus, Ticket::getStatuses(), true)) {
			throw new CompanionValidationException('VALIDATION_FAILED', 'invalid_status');
		}
		return $normalizedStatus;
	}

	private function applyStatusTransition(Ticket $ticket, string $uid, string $status, ?int $version = null): Ticket
	{
		// CAS before transition: a stale client must always get CONFLICT (409), never a
		// transition oracle (422) based on a ticket state they have not observed.
		if ($version !== null) {
			$this->assertVersion($ticket, $version);
		}

		$status = $this->normalizeTransitionStatus($status);
		$allowed = $this->allowedTransitions($ticket->getStatus());
		if (!in_array($status, $allowed, true)) {
			throw new CompanionValidationException('STATUS_TRANSITION_DENIED', 'Status transition not allowed');
		}

		$old = $ticket->getStatus();
		$updated = $this->guardTicketWorkflow(fn (): Ticket => $this->ticketService->changeStatus(
			(int)$ticket->getId(),
			$status,
			function (Ticket $t) use ($version): void {
				$this->assertCanEdit($t);
				// Re-check under the workflow lock — another writer may have won the race.
				if ($version !== null) {
					$this->assertVersion($t, $version);
				}
			},
		));
		$this->notifications->notifyStatusChanged($updated, $uid, $old, $status);

		return $updated;
	}

	private function mapWatcherException(\InvalidArgumentException $e): \Exception
	{
		if ($e->getMessage() === 'ticket_not_found') {
			return new CompanionNotFoundException();
		}
		if (str_contains($e->getMessage(), 'already in progress')) {
			return new CompanionConflictException('CONFLICT', 'Ticket was modified; reload and retry');
		}
		return new CompanionValidationException('watch_denied', $e->getMessage());
	}


	/**
	 * Attach a server-side staged copy through the same workflow-locked
	 * TicketService authority used by web uploads. Visibility/comment permission
	 * is checked before staging is persisted and re-checked inside the lock.
	 */
	public function attachStagedFile(
		int $ticketId,
		string $tmpPath,
		string $originalName,
		int $fileSize,
		string $mimeType,
		?int $commentId = null
	): Attachment {
		$ticket = $this->requireVisibleTicket($ticketId);
		if (!$this->canUploadAttachment($ticket)) {
			throw new CompanionNotFoundException();
		}
		try {
			return $this->guardTicketWorkflow(fn (): Attachment => $this->ticketService->addAttachmentFromStoredFile(
				(int)$ticket->getId(),
				$tmpPath,
				$originalName,
				$fileSize,
				$mimeType,
				$commentId,
				false,
				function (Ticket $locked): void {
					if (!$this->canUploadAttachment($locked)) {
						throw new CompanionNotFoundException();
					}
				},
				false
			));
		} catch (CompanionNotFoundException $e) {
			throw $e;
		} catch (\Exception $e) {
			if ($e->getMessage() === 'Ticket not found') {
				throw new CompanionNotFoundException();
			}
			throw $e;
		}
	}

	public function canUploadAttachment(Ticket $ticket): bool
	{
		return $this->permissions->canCommentOnTicket($ticket);
	}
	public function requireVisibleTicket(int $id): Ticket
	{
		try {
			$ticket = $this->ticketService->getActiveTicket($id);
		} catch (DoesNotExistException|\Exception) {
			throw new CompanionNotFoundException();
		}
		if (!$this->permissions->canViewTicket($ticket)) {
			throw new CompanionNotFoundException();
		}
		return $ticket;
	}

	private function requireEditableTicket(int $id): Ticket
	{
		$ticket = $this->requireVisibleTicket($id);
		$this->assertCanEdit($ticket);
		return $ticket;
	}

	private function assertCanEdit(Ticket $ticket): void
	{
		if (!$this->permissions->canEditTicket($ticket)) {
			throw new CompanionNotFoundException();
		}
	}

	private function assertVersion(Ticket $ticket, int $version): void
	{
		if ($version !== $this->ticketVersion($ticket)) {
			throw new CompanionConflictException('CONFLICT', 'Ticket was modified; reload and retry');
		}
	}

	/**
	 * TicketService wraps workflow-lock contention as a generic Exception — map to CAS CONFLICT for companion clients.
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	private function guardTicketWorkflow(callable $fn): mixed
	{
		try {
			return $fn();
		} catch (\Exception $e) {
			if (str_contains($e->getMessage(), 'already in progress')) {
				throw new CompanionConflictException('CONFLICT', 'Ticket was modified; reload and retry');
			}
			throw $e;
		}
	}

	/**
	 * Fetch a ticket the actor may read (uniform not-found collapse) — used
	 * by companion lifecycle actions to compute the post-mutation version.
	 */
	public function requireTicketForRead(int $id): Ticket
	{
		return $this->requireVisibleTicket($id);
	}

	/**
	 * Move-target search for the companion picker: same candidate set as the
	 * staff-web move search (editable, unmerged, non-source, ≤8 results,
	 * ≥2 chars).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function searchMoveTargets(?int $sourceId, string $query): array
	{
		$query = trim($query);
		if (mb_strlen($query) < 2 || $sourceId === null || $sourceId < 1) {
			return [];
		}
		try {
			$source = $this->ticketMapper->find($sourceId);
		} catch (\Throwable) {
			return [];
		}
		if (!$this->permissions->canEditTicket($source)) {
			return [];
		}
		$out = [];
		foreach ($this->ticketMapper->searchMergeTargets($query, $sourceId, 20) as $ticket) {
			if (!$this->permissions->canEditTicket($ticket)) {
				continue;
			}
			$out[] = [
				'id' => $ticket->getId(),
				'ticketNumber' => $ticket->getTicketNumber(),
				'title' => $ticket->getTitle(),
				'status' => $ticket->getStatus(),
			];
			if (count($out) >= 8) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Combined edit-permission + optimistic-version gate used inside the
	 * comment-lifecycle lock (companion update/delete paths).
	 */
	public function assertEditableAtVersion(Ticket $ticket, int $version): void
	{
		$this->assertCanEdit($ticket);
		$this->assertVersion($ticket, $version);
	}

	/**
	 * Wire view of a comment for companion clients (caps included).
	 *
	 * @return array<string, mixed>
	 */
	public function serializeCommentData(Comment $comment, Ticket $ticket): array
	{
		return $this->serializeComment($comment, $ticket);
	}

	public function ticketVersion(Ticket $ticket): int
	{
		return (int)$ticket->getUpdatedAt()->getTimestamp();
	}

	/**
	 * @return list<string>
	 */
	public function allowedTransitions(string $current): array
	{
		if ($this->ticketStatuses !== null) {
			return $this->ticketStatuses->allowedTransitionTargets($current);
		}
		return Ticket::allowedTransitionTargets($current);
	}

	/**
	 * SLA overdue flag consistent across inbox + detail:
	 * response dimension counts while the ticket is still new (no staff response
	 * in the normal workflow); resolution dimension counts until done.
	 */
	public function isOverdue(Ticket $ticket): bool
	{
		$status = (string)$ticket->getStatus();
		$isOpen = $this->ticketStatuses !== null ? $this->ticketStatuses->isOpenKey($status) : $ticket->isOpen();
		if (!$isOpen) {
			return false;
		}
		$normalized = $this->ticketStatuses !== null ? $this->ticketStatuses->normalizeKey($status) : (Ticket::normalizeStatus($status) ?? $status);
		if ($normalized === Ticket::STATUS_NEW && $ticket->isResponseOverdue()) {
			return true;
		}
		return $ticket->isResolutionOverdue();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeInboxItem(Ticket $ticket): array
	{
		$updated = $ticket->getUpdatedAt();
		$status = (string)$ticket->getStatus();
		return [
			'id' => $ticket->getId(),
			'number' => $ticket->getTicketNumber(),
			'title' => $ticket->getTitle(),
			'status' => $status,
			'statusLabel' => $this->statusLabel($status),
			'stateClass' => $this->statusStateClass($status),
			'priority' => $ticket->getPriority(),
			'category' => (string)$ticket->getCategory(),
			'categoryLabel' => $this->categoryLabel($ticket->getCategory()),
			'resources' => $this->resourcePairs((int)$ticket->getId()),
			'projectId' => $ticket->getProjectId(),
			'projectName' => $this->projectName($ticket->getProjectId()),
			'assignedTo' => $ticket->getAssignedTo(),
			'assignees' => $this->assigneePayload((int)$ticket->getId()),
			'updatedAt' => $updated->format(\DateTimeInterface::ATOM),
			'updatedAtRaw' => $updated->format('Y-m-d H:i:s'),
			// Unread is client-local (seen markers + resume poll). Do not advertise a lying server flag.
			'slaResponseDue' => $ticket->getSlaResponseDue()?->format(\DateTimeInterface::ATOM),
			'slaResolutionDue' => $ticket->getSlaResolutionDue()?->format(\DateTimeInterface::ATOM),
			'overdue' => $this->isOverdue($ticket),
			'version' => $this->ticketVersion($ticket),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeTicket(Ticket $ticket): array
	{
		$status = (string)$ticket->getStatus();
		return [
			'id' => $ticket->getId(),
			'number' => $ticket->getTicketNumber(),
			'title' => $ticket->getTitle(),
			'description' => $ticket->getDescription(),
			'status' => $status,
			'statusLabel' => $this->statusLabel($status),
			'stateClass' => $this->statusStateClass($status),
			'priority' => $ticket->getPriority(),
			'category' => (string)$ticket->getCategory(),
			'categoryLabel' => $this->categoryLabel($ticket->getCategory()),
			'resources' => $this->resourcePairs((int)$ticket->getId()),
			'projectId' => $ticket->getProjectId(),
			'projectName' => $this->projectName($ticket->getProjectId()),
			'assignedTo' => $ticket->getAssignedTo(),
			'assignees' => $this->assigneePayload((int)$ticket->getId()),
			'teams' => $this->assigneeService?->getTeamGroupIds((int)$ticket->getId()) ?? [],
			'customerDisplay' => $ticket->getCustomerName() !== '' ? $ticket->getCustomerName() : $ticket->getCustomerEmail(),
			'createdAt' => $ticket->getCreatedAt()->format(\DateTimeInterface::ATOM),
			'updatedAt' => $ticket->getUpdatedAt()->format(\DateTimeInterface::ATOM),
			'slaResponseDue' => $ticket->getSlaResponseDue()?->format(\DateTimeInterface::ATOM),
			'slaResolutionDue' => $ticket->getSlaResolutionDue()?->format(\DateTimeInterface::ATOM),
			'overdue' => $this->isOverdue($ticket),
			'version' => $this->ticketVersion($ticket),
			// Optional geo pair — null when the report carried no location.
			// Old companions ignore unknown keys; new ones render a geo block.
			'geoLat' => $ticket->getGeoLat(),
			'geoLng' => $ticket->getGeoLng(),
		];
	}

	/**
	 * Staff-only roster payload (companion surfaces are agent-gated).
	 *
	 * @return list<array{userId: string, displayName: string}>
	 */
	private function assigneePayload(int $ticketId): array
	{
		if ($this->assigneeService === null) {
			return [];
		}
		return array_map(
			static fn (array $row): array => [
				'userId' => $row['user_id'],
				'displayName' => $row['display_name'],
			],
			$this->assigneeService->getCoAssigneesWithDisplay($ticketId)
		);
	}

	/**
	 * Companion co-assignee add (NH-02): CAS-guarded, deduped roster response.
	 *
	 * @return array{ticket: array<string, mixed>, assignees: list<array{userId: string, displayName: string}>}
	 */
	public function addCoAssignee(int $id, string $actorUid, string $coUid, int $version): array
	{
		$this->requireEditableTicket($id);
		if ($this->assigneeService === null) {
			throw new CompanionValidationException('unsupported', 'co-assignees not available');
		}
		$this->guardTicketWorkflow(fn () => $this->assigneeService->addCoAssignee(
			$id,
			$coUid,
			$actorUid,
			function (Ticket $t) use ($version): void {
				$this->assertCanEdit($t);
				$this->assertVersion($t, $version);
			},
		));
		$ticket = $this->requireTicketForRead($id);
		return [
			'ticket' => $this->serializeTicket($ticket),
			'assignees' => $this->assigneePayload($id),
		];
	}

	/**
	 * Companion co-assignee remove (idempotent).
	 *
	 * @return array{ticket: array<string, mixed>, assignees: list<array{userId: string, displayName: string}>}
	 */
	public function removeCoAssignee(int $id, string $actorUid, string $coUid, int $version): array
	{
		$this->requireEditableTicket($id);
		if ($this->assigneeService === null) {
			throw new CompanionValidationException('unsupported', 'co-assignees not available');
		}
		$this->guardTicketWorkflow(fn () => $this->assigneeService->removeCoAssignee(
			$id,
			$coUid,
			$actorUid,
			function (Ticket $t) use ($version): void {
				$this->assertCanEdit($t);
				$this->assertVersion($t, $version);
			},
		));
		$ticket = $this->requireTicketForRead($id);
		return [
			'ticket' => $this->serializeTicket($ticket),
			'assignees' => $this->assigneePayload($id),
		];
	}

	/**
	 * Companion team claim (NH-01): member of a queued group takes primary.
	 *
	 * @return array{ticket: array<string, mixed>}
	 */
	public function claimTicket(int $id, string $actorUid, int $version): array
	{
		$this->requireEditableTicket($id);
		if ($this->assigneeService === null) {
			throw new CompanionValidationException('unsupported', 'team queues not available');
		}
		try {
			$updated = $this->guardTicketWorkflow(fn () => $this->assigneeService->claimTeamTicket(
				$id,
				$actorUid,
				function (Ticket $t) use ($version): void {
					$this->assertCanEdit($t);
					$this->assertVersion($t, $version);
				},
			));
		} catch (\InvalidArgumentException $e) {
			throw new CompanionValidationException(
				str_contains($e->getMessage(), 'not_assignable') ? 'not_claimable' : 'invalid_claim',
				$e->getMessage()
			);
		}
		return ['ticket' => $this->serializeTicket($updated)];
	}

	/**
	 * Groups the companion actor may team-assign (NN-09: no member uids).
	 *
	 * @return list<array{group_id: string, display_name: string, member_count: int, fits: bool, assigned: bool}>
	 */
	public function assignableGroups(int $id, string $actorUid): array
	{
		$this->requireEditableTicket($id);
		if ($this->assigneeService === null) {
			return [];
		}
		try {
			return $this->assigneeService->getAssignableGroups($id, $actorUid);
		} catch (\InvalidArgumentException $e) {
			throw new CompanionValidationException('invalid_ticket', $e->getMessage());
		}
	}

	/**
	 * Companion team assign (NH-02): CAS-guarded persistent team + co fan-out.
	 *
	 * @return array{ticket: array<string, mixed>, assignees: list<array{userId: string, displayName: string}>, teams: list<string>}
	 */
	public function assignTeam(int $id, string $actorUid, string $groupId, int $version): array
	{
		$this->requireEditableTicket($id);
		if ($this->assigneeService === null) {
			throw new CompanionValidationException('unsupported', 'team queues not available');
		}
		try {
			$this->guardTicketWorkflow(fn () => $this->assigneeService->assignTeam(
				$id,
				$groupId,
				$actorUid,
				function (Ticket $t) use ($version): void {
					$this->assertCanEdit($t);
					$this->assertVersion($t, $version);
				},
			));
		} catch (\InvalidArgumentException $e) {
			throw new CompanionValidationException('invalid_team', $e->getMessage());
		}
		$ticket = $this->requireTicketForRead($id);
		return [
			'ticket' => $this->serializeTicket($ticket),
			'assignees' => $this->assigneePayload($id),
			'teams' => $this->assigneeService->getTeamGroupIds($id),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeComment(Comment $comment, Ticket $ticket): array
	{
		$deleted = $comment->getDeletedAt() !== null;
		$out = [
			'id' => $comment->getId(),
			// Tombstoned comments never leak their original body — the client
			// renders a deletion marker from deletedAt/deletedBy.
			'body' => $deleted ? null : $comment->getContent(),
			'visibility' => $comment->getIsInternal() ? 'internal' : 'public',
			'authorId' => $comment->getUserId(),
			'authorDisplay' => $comment->getAuthorName(),
			'createdAt' => $comment->getCreatedAt()->format(\DateTimeInterface::ATOM),
			'editedAt' => $comment->getEditedAt()?->format(\DateTimeInterface::ATOM),
			'editedBy' => $comment->getEditedBy() !== null ? $this->displayNameForUid($comment->getEditedBy()) : null,
			'deletedAt' => $comment->getDeletedAt()?->format(\DateTimeInterface::ATOM),
			'deletedBy' => $deleted ? $this->displayNameForUid($comment->getDeletedBy()) : null,
		];
		// Provenance is permission-gated: the source ticket id/number only
		// leaks to viewers who may read the source (NN-B11); others get a
		// redacted flag so the client can still render a generic marker.
		$movedFrom = $comment->getMovedFromTicketId();
		$out['movedFromTicketId'] = null;
		$out['movedFromTicketNumber'] = null;
		$out['movedFromRedacted'] = false;
		if ($movedFrom !== null) {
			$out['movedFromRedacted'] = true;
			try {
				$source = $this->ticketMapper->find((int)$movedFrom);
				if ($this->permissions->canViewTicket($source)) {
					$out['movedFromTicketId'] = (int)$movedFrom;
					$out['movedFromTicketNumber'] = (string)$source->getTicketNumber();
					$out['movedFromRedacted'] = false;
				}
			} catch (\Throwable) {
				// Source gone — keep the redacted generic marker.
			}
		}
		if (!$deleted) {
			$out['attachmentIds'] = array_values(array_map(
				static fn (\OCA\Ticketcheck\Db\Attachment $a): int => (int)$a->getId(),
				$this->attachmentMapper->findByCommentId((int)$comment->getId())
			));
		}
		// Server-authoritative caps — the client renders no affordances when a
		// flag is absent/false (old-server safety is one-directional).
		$out['canEdit'] = !$deleted && $this->permissions->canEditComment($comment, $ticket);
		$out['canDelete'] = !$deleted && $this->permissions->canDeleteComment($comment, $ticket);
		$out['canToggleVisibility'] = !$deleted && (
			$this->permissions->canToggleCommentVisibility($comment, $ticket, !$comment->getIsInternal())
		);
		return $out;
	}

	private function displayNameForUid(?string $uid): ?string
	{
		if ($uid === null || $uid === '') {
			return null;
		}
		$user = $this->userManager->get($uid);
		$name = $user !== null ? trim((string)$user->getDisplayName()) : '';
		return $name !== '' ? $name : $uid;
	}

	/**
	 * @param array<int, true> $internalCommentIds
	 * @return array<string, mixed>
	 */
	private function serializeAttachment(Attachment $attachment, array $internalCommentIds): array
	{
		$commentId = $attachment->getCommentId();
		$isInternal = $commentId !== null && $commentId > 0 && isset($internalCommentIds[(int)$commentId]);
		return [
			'id' => $attachment->getId(),
			'fileName' => $attachment->getFileName(),
			'mimeType' => $attachment->getMimeType(),
			'size' => $attachment->getFileSize(),
			'visibility' => $isInternal ? 'internal' : 'public',
			// The standalone-move picker needs comment_id IS NULL membership
			// without a second fetch — bound attachments move with their comment.
			'commentId' => $commentId !== null ? (int)$commentId : null,
		];
	}

	private function categoryLabel(mixed $key): string
	{
		$key = strtolower((string)$key);
		if ($key === '') {
			return '';
		}
		if ($this->ticketCategories !== null) {
			try {
				return $this->ticketCategories->labelFor($key);
			} catch (\Throwable) {
				// fall through to raw key
			}
		}
		return $key;
	}

	private function projectName(?int $projectId): ?string
	{
		if ($projectId === null || $projectId < 1) {
			return null;
		}
		try {
			$project = $this->projectService->getProject($projectId);
			return is_array($project) ? (string)($project['name'] ?? $project['title'] ?? null) : null;
		} catch (\Throwable) {
			return null;
		}
	}

	private function encodeCursorFromParts(string $updatedAtSql, int $id): string
	{
		$payload = $updatedAtSql . '|' . $id;
		return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
	}

	/**
	 * @return array{updatedAt: string, id: int}|null
	 */
	private function decodeCursor(?string $cursor): ?array
	{
		if ($cursor === null || $cursor === '') {
			return null;
		}
		$padded = strtr($cursor, '-_', '+/');
		$padLen = (4 - strlen($padded) % 4) % 4;
		$raw = base64_decode($padded . str_repeat('=', $padLen), true);
		if ($raw === false || !str_contains($raw, '|')) {
			throw new CompanionValidationException('invalid_cursor', 'Invalid inbox cursor');
		}
		[$updatedAt, $id] = explode('|', $raw, 2);
		if (!preg_match('/^\d{4}-\d{2}-\d{2} /', $updatedAt) || !ctype_digit($id)) {
			throw new CompanionValidationException('invalid_cursor', 'Invalid inbox cursor');
		}
		return ['updatedAt' => $updatedAt, 'id' => (int)$id];
	}
    /**
     * [{key,label}] pairs for the ticket's resource set — resolved labels,
     * never raw keys only.
     */
    private function resourcePairs(int $ticketId): array
    {
        if ($this->ticketResources === null) {
            return [];
        }
        $out = [];
        foreach ($this->ticketResources->pairsForTicket($ticketId) as $p) {
            $out[] = ['key' => $p['key'], 'label' => $p['label']];
        }
        return $out;
    }

}
