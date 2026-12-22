<?php

declare(strict_types=1);

/**
 * Ticket service for helpdesk app
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Db\Comment;
use OCA\Ticketcheck\Db\CommentMapper;
use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Exception\IllegalStatusTransitionException;
use OCA\Ticketcheck\Service\AttachmentCleanupService;
use OCA\Ticketcheck\Service\CompanionNotificationService;
use OCA\Ticketcheck\Service\UserValidationService;
use OCP\IUserSession;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Service for managing tickets
 */
class TicketService
{
    private TicketMapper $ticketMapper;
    private CommentMapper $commentMapper;
    private AttachmentMapper $attachmentMapper;
    private AttachmentCleanupService $attachmentCleanupService;
    private AttachmentUploadService $attachmentUploadService;
    private TicketRelationService $ticketRelationService;
    private UserValidationService $userValidationService;
    private TicketWorkflowLock $workflowLock;
    private CompanionNotificationService $companionNotifications;
    private IUserSession $userSession;
    private IConfig $config;
    private ?SlaPolicyService $slaPolicy = null;
    private IDBConnection $db;
    private LoggerInterface $logger;
    private ?TicketCategoryService $ticketCategories;
    private ?PortalActorResolver $actorResolver = null;

    public function __construct(
        TicketMapper $ticketMapper,
        CommentMapper $commentMapper,
        AttachmentMapper $attachmentMapper,
        AttachmentCleanupService $attachmentCleanupService,
        AttachmentUploadService $attachmentUploadService,
        TicketRelationService $ticketRelationService,
        UserValidationService $userValidationService,
        TicketWorkflowLock $workflowLock,
        CompanionNotificationService $companionNotifications,
        IUserSession $userSession,
        IConfig $config,
        LoggerInterface $logger,
        IDBConnection $db,
        ?TicketCategoryService $ticketCategories = null,
        ?PortalActorResolver $actorResolver = null,
        ?SlaPolicyService $slaPolicy = null,
        private readonly ?\OCA\Ticketcheck\Db\CommentMoveMapper $commentMoveMapper = null,
        private readonly ?TicketNotificationDispatcher $notifier = null,
        private readonly ?TicketAssigneeService $assigneeService = null,
        private readonly ?\OCA\Ticketcheck\Agent\AgentContext $agentContext = null,
        private readonly ?\OCP\IUserManager $userManager = null,
        private readonly ?\OCP\EventDispatcher\IEventDispatcher $eventDispatcher = null,
        private readonly ?TimerStateMachine $timeCaptures = null,
        private readonly ?TicketStatusService $ticketStatuses = null,
        private readonly ?\OCA\Ticketcheck\Db\MailOutboxMapper $mailOutbox = null,
    ) {
        $this->actorResolver = $actorResolver;
        $this->ticketMapper = $ticketMapper;
        $this->commentMapper = $commentMapper;
        $this->attachmentMapper = $attachmentMapper;
        $this->attachmentCleanupService = $attachmentCleanupService;
        $this->attachmentUploadService = $attachmentUploadService;
        $this->ticketRelationService = $ticketRelationService;
        $this->userValidationService = $userValidationService;
        $this->workflowLock = $workflowLock;
        $this->companionNotifications = $companionNotifications;
        $this->userSession = $userSession;
        $this->config = $config;
        $this->logger = $logger;
        $this->db = $db;
        $this->ticketCategories = $ticketCategories;
        $this->slaPolicy = $slaPolicy;
    }

    /**
     * Actor triple for write paths (spec D-T10): [uid, displayName, email].
     * NC sessions map to the user's uid; `tkc_portal` identity sessions map
     * to `portal:<id>` with the identity's name/e-mail — no IUser required.
     *
     * @return array{0:string,1:string,2:?string}|null
     */
    private function actorTriple(): ?array
    {
        // Scoped agent tokens never create a session — the middleware-armed
        // context carries the verified uid; resolve name/email off IUser so
        // agent writes record the owning identity, not a null actor.
        if ($this->agentContext !== null && $this->agentContext->isArmed()) {
            $uid = (string)$this->agentContext->uid();
            $agentUser = $this->userManager !== null ? $this->userManager->get($uid) : null;
            return [
                $uid,
                $agentUser !== null ? (string)$agentUser->getDisplayName() : $uid,
                $agentUser !== null ? $agentUser->getEMailAddress() : null,
            ];
        }
        $user = $this->userSession->getUser();
        if ($user !== null) {
            return [$user->getUID(), (string)$user->getDisplayName(), $user->getEMailAddress()];
        }
        if ($this->actorResolver !== null && $this->actorResolver->isGuest()) {
            $actor = $this->actorResolver->currentActor();
            if ($actor === null) {
                return null;
            }
            $identity = $this->actorResolver->currentIdentity();
            return [
                $actor,
                $identity !== null ? (string)$identity->getDisplayName() : $actor,
                $identity !== null ? (string)$identity->getEmail() : null,
            ];
        }
        return null;
    }

    /**
     * Category trust-boundary: resolve a caller-supplied key against the
     * dynamic registry (enabled categories + configured default). Falls
     * back to the legacy static allowlist only when the registry service
     * is not wired (unit tests constructing the service manually) — that
     * direction is safe because it rejects custom keys rather than
     * accepting junk.
     */
    private function resolveWriteCategory(mixed $raw): string
    {
        if ($this->ticketCategories !== null) {
            return $this->ticketCategories->resolveWriteKey(
                $raw === null ? null : (string) $raw
            );
        }
        $key = strtolower(trim((string) ($raw ?? '')));
        return $key !== '' && in_array($key, Ticket::getCategories(), true)
            ? $key
            : Ticket::CATEGORY_GENERAL;
    }

    /** Lenient variant for non-interactive writers (inbound mail). */
    private function resolveWriteCategoryOrDefault(mixed $raw): string
    {
        try {
            return $this->resolveWriteCategory($raw);
        } catch (\InvalidArgumentException) {
            return $this->ticketCategories !== null
                ? $this->ticketCategories->defaultKey()
                : Ticket::CATEGORY_GENERAL;
        }
    }

    /**
     * Create a new ticket
     *
     * @param array<string, mixed> $data
     * @return Ticket
     * @throws \Exception
     */
    public function createTicket(array $data, bool $notifyCustomer = true): Ticket
    {
        // Shared category write-guard: an in-flight category delete+reassign
        // (exclusive lock) cannot slip past the resolve→insert sequence.
        $actor = $this->actorTriple();
        $ticket = $this->ticketCategories !== null
            ? $this->ticketCategories->withCategoryWriteGuard(
                fn (): Ticket => $this->doCreateTicket($data)
            )
            : $this->doCreateTicket($data);
        if ($notifyCustomer) {
            // Customer mail fans out from the shared mutation path so web,
            // portal and companion create identical recipient sets (MH-10).
            // $notifyCustomer=false is for internal restructuring writes
            // (split) running inside an outer transaction — mail must never
            // reference uncommitted rows.
            $this->notifier?->ticketCreated($ticket, $actor[2] ?? null);
        }
        return $ticket;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function doCreateTicket(array $data): Ticket
    {
        $actor = $this->actorTriple();
        if ($actor === null) {
            throw new \Exception('User not authenticated');
        }
        [$actorUid, $actorName, $actorEmail] = $actor;

        $ticket = new Ticket();
        $ticket->setTicketNumber($this->generateUniqueTicketNumber());
        $ticket->setTitle($data['title'] ?? '');
        $ticket->setDescription($data['description'] ?? '');
        $ticket->setCustomerId($data['customer_id'] ?? null);
        $ticket->setCustomerEmail($data['customer_email'] ?? $actorEmail);
        $ticket->setCustomerName($data['customer_name'] ?? $actorName);
        $ticket->setProjectId($data['project_id'] ?? null);
        $ticket->setCategory($this->resolveWriteCategory($data['category'] ?? null));
        $ticket->setPriority($data['priority'] ?? Ticket::PRIORITY_NORMAL);
        $ticket->setStatus(Ticket::STATUS_NEW);
        $assignedTo = isset($data['assigned_to']) ? (string) $data['assigned_to'] : '';
        if ($assignedTo !== '') {
            $projectId = isset($data['project_id']) ? (int) $data['project_id'] : null;
            $validation = $this->userValidationService->validateUserForAssignment($assignedTo, $projectId);
            if (!$validation['valid']) {
                throw new \Exception('Invalid assignee: ' . $validation['reason']);
            }
            $ticket->setAssignedTo($assignedTo);
        } else {
            $ticket->setAssignedTo(null);
        }
        $ticket->setCreatedAt(new \DateTime());
        $ticket->setUpdatedAt(Ticket::nextUpdatedAt($ticket->getUpdatedAt()));
        $ticket->setCreatedBy($actorUid);
        $ticket->setCreatedByGuest($data['created_by_guest'] ?? false);
        $ticket->setGeoLat(isset($data['geo_lat']) && is_numeric($data['geo_lat']) ? (float) $data['geo_lat'] : null);
        $ticket->setGeoLng(isset($data['geo_lng']) && is_numeric($data['geo_lng']) ? (float) $data['geo_lng'] : null);
        $sourceRef = trim((string) ($data['source_ref'] ?? ''));
        $ticket->setSourceRef($sourceRef !== '' ? $sourceRef : null);

        // Calculate SLA due dates
        $this->calculateSLADates($ticket);

        // Validate ticket
        $errors = $ticket->validate();
        if (!empty($errors) && !empty($data['allow_missing_customer_email'])) {
            // Requester without an NC e-mail (spec E-15): the ticket still
            // scopes via created_by=<uid>. Only the hard-required error is
            // relaxed — a malformed address stays invalid.
            if (($errors['customerEmail'] ?? '') === 'Customer email is required') {
                unset($errors['customerEmail']);
            }
        }
        if (!empty($errors)) {
            throw new \Exception('Validation failed: ' . implode(', ', $errors));
        }

        // Co-assignees (TC-MULTI-ASSIGN): validate-all-then-write — the whole
        // CSV set is checked (and the cap enforced) before the ticket row is
        // inserted; rows are written right after a successful insert.
        $coAssignees = $this->parseCoAssigneesCsv($data);
        if ($coAssignees !== null && $this->assigneeService !== null) {
            $primary = $assignedTo !== '' ? $assignedTo : null;
            // EC-19: silently dedupe the chosen primary — never reject the
            // whole submit for a duplicated chip.
            $coAssignees = array_values(array_filter(
                $coAssignees,
                static fn (string $u): bool => $u !== $primary
            ));
            foreach ($coAssignees as $coUid) {
                $v = $this->userValidationService->validateUserForAssignment(
                    $coUid,
                    isset($data['project_id']) ? (int) $data['project_id'] : null
                );
                if (!$v['valid']) {
                    throw new \Exception('Invalid co-assignee: ' . $v['reason']);
                }
            }
            if (count($coAssignees) > TicketAssigneeService::MAX_CO_ASSIGNEES) {
                throw new \Exception('Invalid co-assignee: max_coassignees');
            }
        }

        // Unique ticket_number has a DB unique index. Two concurrent creates can still
        // collide after the pre-check; retry with a fresh number instead of failing closed.
        // When an outer TX is open (e.g. split), wrap each attempt in a nested TX/savepoint
        // so a unique violation does not abort the whole PostgreSQL transaction.
        $maxInsertAttempts = 5;
        $useSavepoints = $this->db->inTransaction();
        for ($insertAttempt = 1; $insertAttempt <= $maxInsertAttempts; $insertAttempt++) {
            if ($useSavepoints) {
                $this->db->beginTransaction();
            }
            try {
                $saved = $this->ticketMapper->insert($ticket);
                if ($useSavepoints) {
                    $this->db->commit();
                }
                if ($coAssignees !== null && $coAssignees !== [] && $this->assigneeService !== null) {
                    $this->assigneeService->replaceCoAssignees(
                        (int)$saved->getId(),
                        $coAssignees,
                        $actorUid
                    );
                }
                return $saved;
            } catch (\OCP\DB\Exception $e) {
                if ($useSavepoints && $this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $isUniqueViolation = $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
                if (!$isUniqueViolation || $insertAttempt === $maxInsertAttempts) {
                    $this->logger->error('Failed to create ticket: ' . $e->getMessage(), ['exception' => $e]);
                    throw new \Exception('Failed to create ticket', 0, $e);
                }
                $ticket->setTicketNumber($this->generateUniqueTicketNumber());
            }
        }

        throw new \Exception('Failed to create ticket');
    }

    /**
     * Create a ticket from an inbound email (no user session — cron context).
     *
     * Provenance is explicit: created_by='inbound-email' so audit/UI can
     * distinguish mail-originated tickets; created_by_guest stays false
     * because no guest session exists.
     *
     * @param array{title: string, description: string, customer_email: string,
     *   customer_name?: string, customer_id?: int|null, project_id?: int|null,
     *   category?: string} $data
     * @throws \Exception
     */
    /**
     * @param array{title: string, description: string, customer_email: string,
     *   customer_name?: string, customer_id?: int|null, project_id?: int|null,
     *   category?: string, inbound_msg_hash?: string, sender_unverified?: bool} $data
     */
    public function createTicketFromEmail(array $data): Ticket
    {
        $recovered = false;
        $ticket = $this->ticketCategories !== null
            ? $this->ticketCategories->withCategoryWriteGuard(
                function () use ($data, &$recovered): Ticket {
                    $result = $this->doCreateTicketFromEmail($data);
                    $recovered = $result['recovered'];
                    return $result['ticket'];
                }
            )
            : (function () use ($data, &$recovered): Ticket {
                $result = $this->doCreateTicketFromEmail($data);
                $recovered = $result['recovered'];
                return $result['ticket'];
            })();
        // Exactly one automated reply: the created-ticket confirmation. Its
        // Reply-To carries the tokenized address so "reply to this email"
        // closes the email-first loop (MH-19). authorEmail is null — the
        // sender IS the customer and must not self_author-suppress (US-01).
        // A recovered create already mailed on the interrupted attempt.
        if (!$recovered) {
            $this->notifier?->ticketCreated($ticket, null);
        }
        return $ticket;
    }

    /**
     * @param array{title: string, description: string, customer_email: string,
     *   customer_name?: string, customer_id?: int|null, project_id?: int|null,
     *   category?: string, inbound_msg_hash?: string, sender_unverified?: bool} $data
     * @return array{ticket: Ticket, recovered: bool}
     */
    private function doCreateTicketFromEmail(array $data): array
    {
        $ticket = new Ticket();
        $ticket->setTicketNumber($this->generateUniqueTicketNumber());
        $ticket->setTitle($data['title'] ?? '');
        $ticket->setDescription($data['description'] ?? '');
        $ticket->setCustomerId($data['customer_id'] ?? null);
        $ticket->setCustomerEmail($data['customer_email'] ?? '');
        $ticket->setCustomerName(trim((string)($data['customer_name'] ?? '')) !== ''
            ? (string)$data['customer_name']
            : (string)($data['customer_email'] ?? ''));
        $ticket->setProjectId($data['project_id'] ?? null);
        $ticket->setCategory($this->resolveWriteCategoryOrDefault($data['category'] ?? null));
        $ticket->setPriority(Ticket::PRIORITY_NORMAL);
        $ticket->setStatus(Ticket::STATUS_NEW);
        $ticket->setAssignedTo(null);
        $ticket->setCreatedAt(new \DateTime());
        $ticket->setUpdatedAt(Ticket::nextUpdatedAt($ticket->getUpdatedAt()));
        $ticket->setCreatedBy('inbound-email');
        $ticket->setCreatedByGuest(false);
        $ticket->setSenderUnverified((bool)($data['sender_unverified'] ?? false));
        // Effects ledger: the marker and the row are one atomic insert, so a
        // retried inbound attempt collides instead of duplicating.
        $inboundHash = strtolower(trim((string)($data['inbound_msg_hash'] ?? '')));
        $ticket->setInboundMsgHash($inboundHash !== '' ? $inboundHash : null);

        $this->calculateSLADates($ticket);

        $errors = $ticket->validate();
        if (!empty($errors)) {
            throw new \Exception('Validation failed: ' . implode(', ', $errors));
        }

        $maxInsertAttempts = 5;
        for ($insertAttempt = 1; $insertAttempt <= $maxInsertAttempts; $insertAttempt++) {
            try {
                return ['ticket' => $this->ticketMapper->insert($ticket), 'recovered' => false];
            } catch (\OCP\DB\Exception $e) {
                $isUniqueViolation = $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
                if ($isUniqueViolation && $inboundHash !== '') {
                    $existing = $this->ticketMapper->findByInboundMsgHash($inboundHash);
                    if ($existing !== null) {
                        $this->logger->info('Inbound ticket create recovered from effects ledger', [
                            'ticket_id' => $existing->getId(),
                        ]);
                        return ['ticket' => $existing, 'recovered' => true];
                    }
                }
                if (!$isUniqueViolation || $insertAttempt === $maxInsertAttempts) {
                    $this->logger->error('Failed to create ticket from email: ' . $e->getMessage(), ['exception' => $e]);
                    throw new \Exception('Failed to create ticket', 0, $e);
                }
                $ticket->setTicketNumber($this->generateUniqueTicketNumber());
            }
        }

        throw new \Exception('Failed to create ticket');
    }

    /**
     * Create a ticket for an anonymous external defect report (FC-DFC-REPORT —
     * no session, no guest identity). Mirrors the inbound-mail writer:
     * created_by carries the machine provenance label 'defect-report' and the
     * placeholder customer e-mail on the RFC 2606 .invalid TLD keeps the row
     * valid and audit-traceable (escalation-facade placeholder doctrine).
     *
     * Confirmation mail is dispatched only when the ticket carries a real
     * (non-.invalid) address — nothing could ever receive mail at the
     * placeholder.
     *
     * @param array{title: string, description: string, customer_email?: string,
     *   customer_name?: string, customer_id?: int|null, project_id?: int|null,
     *   category?: string, priority?: string, reference_code?: string} $data
     * @throws \Exception
     */
    public function createTicketFromDefectReport(array $data): Ticket
    {
        $ticket = $this->ticketCategories !== null
            ? $this->ticketCategories->withCategoryWriteGuard(
                fn (): Ticket => $this->doCreateTicketFromDefectReport($data)
            )
            : $this->doCreateTicketFromDefectReport($data);
        $customerEmail = strtolower((string) $ticket->getCustomerEmail());
        if ($customerEmail !== '' && !str_ends_with($customerEmail, '.invalid')) {
            $this->notifier?->ticketCreated($ticket, null);
        }
        return $ticket;
    }

    /**
     * @param array{title: string, description: string, customer_email?: string,
     *   customer_name?: string, customer_id?: int|null, project_id?: int|null,
     *   category?: string, priority?: string, reference_code?: string} $data
     */
    private function doCreateTicketFromDefectReport(array $data): Ticket
    {
        $ticket = new Ticket();
        $ticket->setTicketNumber($this->generateUniqueTicketNumber());
        $ticket->setTitle($data['title'] ?? '');
        $ticket->setDescription($data['description'] ?? '');
        $ticket->setCustomerId($data['customer_id'] ?? null);
        $email = trim((string) ($data['customer_email'] ?? ''));
        if ($email === '') {
            $ref = strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) ($data['reference_code'] ?? '')) ?? '');
            $email = 'anonymous' . ($ref !== '' ? '+' . $ref : '') . '@defect-report.invalid';
        }
        $ticket->setCustomerEmail($email);
        $customerName = trim((string) ($data['customer_name'] ?? ''));
        $ticket->setCustomerName($customerName !== '' ? $customerName : 'Anonymous reporter');
        $ticket->setProjectId($data['project_id'] ?? null);
        $ticket->setCategory($this->resolveWriteCategoryOrDefault($data['category'] ?? null));
        $ticket->setPriority(in_array($data['priority'] ?? null, Ticket::getPriorities(), true)
            ? (string) $data['priority']
            : Ticket::PRIORITY_NORMAL);
        $ticket->setStatus(Ticket::STATUS_NEW);
        $ticket->setAssignedTo(null);
        $ticket->setCreatedAt(new \DateTime());
        $ticket->setUpdatedAt(Ticket::nextUpdatedAt($ticket->getUpdatedAt()));
        $ticket->setCreatedBy('defect-report');
        $ticket->setCreatedByGuest(true);
        $ticket->setGeoLat(isset($data['geo_lat']) && is_numeric($data['geo_lat']) ? (float) $data['geo_lat'] : null);
        $ticket->setGeoLng(isset($data['geo_lng']) && is_numeric($data['geo_lng']) ? (float) $data['geo_lng'] : null);
        $sourceRef = trim((string) ($data['source_ref'] ?? $data['reference_code'] ?? ''));
        $ticket->setSourceRef($sourceRef !== '' ? $sourceRef : null);

        $this->calculateSLADates($ticket);

        $errors = $ticket->validate();
        if (!empty($errors)) {
            throw new \Exception('Validation failed: ' . implode(', ', $errors));
        }

        $maxInsertAttempts = 5;
        for ($insertAttempt = 1; $insertAttempt <= $maxInsertAttempts; $insertAttempt++) {
            try {
                return $this->ticketMapper->insert($ticket);
            } catch (\OCP\DB\Exception $e) {
                $isUniqueViolation = $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
                if (!$isUniqueViolation || $insertAttempt === $maxInsertAttempts) {
                    $this->logger->error('Failed to create ticket from defect report: ' . $e->getMessage(), ['exception' => $e]);
                    throw new \Exception('Failed to create ticket', 0, $e);
                }
                $ticket->setTicketNumber($this->generateUniqueTicketNumber());
            }
        }

        throw new \Exception('Failed to create ticket');
    }

    /**
     * Internal system note for machine-origin flows (FC-DFC-REPORT provenance).
     * No session required, never notifies customers (internal notes are
     * agent-only). Follows merge chains like the inbound-comment writer so a
     * note can never land on a merged-away ticket.
     *
     * @throws \Exception
     */
    public function addInternalSystemNote(
        int $ticketId,
        string $content,
        string $authorName,
        string $actor = 'defect-report'
    ): Comment {
        try {
            return $this->workflowLock->withTicketLocks(
                [$ticketId],
                function () use ($ticketId, $content, $authorName, $actor): Comment {
                    try {
                        $ticket = $this->ticketMapper->find($ticketId);
                    } catch (\Exception $e) {
                        throw new \Exception('Ticket not found');
                    }
                    $this->assertTicketNotMerged($ticket);

                    $comment = new Comment();
                    $comment->setTicketId($ticketId);
                    $comment->setUserId($actor);
                    $comment->setAuthorName(trim($authorName) !== '' ? trim($authorName) : $actor);
                    $comment->setAuthorEmail(null);
                    $comment->setContent($content);
                    $comment->setIsInternal(true);
                    $comment->setCreatedAt(new \DateTime());

                    $errors = $comment->validate();
                    if (!empty($errors)) {
                        throw new \Exception('Validation failed: ' . implode(', ', $errors));
                    }

                    $savedComment = $this->commentMapper->insert($comment);
                    if (!$this->ticketMapper->touchUpdatedAtIfUnmerged($ticketId)) {
                        try {
                            $this->commentMapper->deleteIfOnTicket((int) $savedComment->getId(), $ticketId);
                        } catch (\Throwable $cleanup) {
                            $this->logger->error('Failed to clean orphan system note after merge race', [
                                'ticket_id' => $ticketId,
                                'comment_id' => $savedComment->getId(),
                                'exception' => $cleanup,
                            ]);
                        }
                        throw new \Exception('Cannot modify a ticket that has been merged into another ticket');
                    }
                    /** @var Comment $savedComment */
                    return $savedComment;
                },
                'TicketCheck system note'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }
    }

    /**
     * Update a ticket
     *
     * @param int $id
     * @param array<string, mixed> $data
     * @return Ticket
     * @throws \Exception
     */
    public function updateTicket(int $id, array $data, ?callable $assertAuthorized = null): Ticket
    {
        // Actor context drives customer-mail fan-out; background/system
        // writers (escalation rules run actorless) keep their silent posture.
        $actor = $this->actorTriple();
        try {
            // Shared category write-guard only when the update actually
            // touches the category column — keeps non-category updates
            // free of the global lock while a delete+reassign is in flight.
            $oldStatus = null;
            $captureAssert = function (Ticket $t) use ($assertAuthorized, &$oldStatus): void {
                $oldStatus = $t->getStatus();
                if ($assertAuthorized !== null) {
                    $assertAuthorized($t);
                }
            };
            $work = fn (): Ticket => $this->updateTicketLocked($id, $data, $captureAssert);
            if ($this->ticketCategories !== null && isset($data['category'])) {
                $work = fn (): Ticket => $this->ticketCategories->withCategoryWriteGuard($work);
            }
            $updated = $this->workflowLock->withTicketLocks(
                [$id],
                $work,
                'TicketCheck update'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }
        if ($actor !== null) {
            $this->notifier?->ticketUpdated($updated, 'Ticket details updated', $actor[2]);
        }
        $this->emitTicketResolvedIfTransitioned($updated, $oldStatus);
        return $updated;
    }

    /**
     * @param array<string, mixed> $data
     * @param null|callable(Ticket):void $assertAuthorized Re-check authz on the locked fresh entity
     */
    private function updateTicketLocked(int $id, array $data, ?callable $assertAuthorized = null): Ticket
    {
        try {
            $ticket = $this->ticketMapper->find($id);
        } catch (\Exception $e) {
            throw new \Exception('Ticket not found');
        }

        $this->assertTicketNotMerged($ticket);

        if ($assertAuthorized !== null) {
            $assertAuthorized($ticket);
        }

        // Update allowed fields
        if (isset($data['title'])) {
            $ticket->setTitle($data['title']);
        }
        if (isset($data['description'])) {
            $ticket->setDescription($data['description']);
        }
        if (isset($data['category'])) {
            // Submitting the stored value is a no-op — existing tickets may
            // legitimately sit on a disabled category; only a real change
            // must pass the enabled-key boundary.
            $newCategory = strtolower(trim((string) $data['category']));
            if ($newCategory !== strtolower((string) $ticket->getCategory())) {
                $ticket->setCategory($this->resolveWriteCategory($newCategory));
            }
        }
        if (isset($data['priority'])) {
            $ticket->setPriority($data['priority']);
            $this->calculateSLADates($ticket); // Recalculate SLA on priority change
        }
        if (isset($data['project_id'])) {
            $ticket->setProjectId($data['project_id']);
        }
        if (array_key_exists('customer_id', $data)) {
            $ticket->setCustomerId($data['customer_id']);
        }
        if (array_key_exists('customer_email', $data) && $data['customer_email'] !== null) {
            $ticket->setCustomerEmail((string) $data['customer_email']);
        }
        if (array_key_exists('customer_name', $data) && $data['customer_name'] !== null) {
            $ticket->setCustomerName((string) $data['customer_name']);
        }
        if (array_key_exists('status', $data) && $data['status'] !== null && $data['status'] !== '') {
            $status = $this->resolveStatusForWrite((string) $data['status'], (string) $ticket->getStatus());
            $ticket->setStatus($status);
            $this->syncClosedAtForStatus($ticket, $status);
        }
        if (array_key_exists('assigned_to', $data)) {
            $assignedRaw = $data['assigned_to'];
            $assignedTo = $assignedRaw === null ? '' : (string) $assignedRaw;
            if ($assignedTo !== '') {
                $validation = $this->userValidationService->validateUserForAssignment(
                    $assignedTo,
                    (int) $ticket->getProjectId()
                );
                if (!$validation['valid']) {
                    throw new \Exception('Invalid assignee: ' . $validation['reason']);
                }
            }
            $ticket->setAssignedTo($assignedTo !== '' ? $assignedTo : null);
            if ($assignedTo !== '') {
                // A user cannot be primary and co-assignee at once.
                $this->assigneeService?->dropCoRowForPrimary($id, $assignedTo);
            }
        }

        // Co-assignees (TC-MULTI-ASSIGN): replace-set semantics — the posted
        // CSV is the whole desired set; diffed under this lock.
        $coAssigneesUpdate = $this->parseCoAssigneesCsv($data);
        if ($coAssigneesUpdate !== null && $this->assigneeService !== null) {
            $primaryNow = (string)($ticket->getAssignedTo() ?? '');
            // EC-19 dedupe + full-set validation BEFORE the ticket row is
            // written — a rejected CSV must not leave field edits persisted.
            $coAssigneesUpdate = array_values(array_filter(
                $coAssigneesUpdate,
                static fn (string $u): bool => $u !== $primaryNow
            ));
            foreach ($coAssigneesUpdate as $coUid) {
                $v = $this->userValidationService->validateUserForAssignment(
                    $coUid,
                    $ticket->getProjectId() !== null ? (int)$ticket->getProjectId() : null
                );
                if (!$v['valid']) {
                    throw new \Exception('Invalid co-assignee: ' . $v['reason']);
                }
            }
            if (count($coAssigneesUpdate) > TicketAssigneeService::MAX_CO_ASSIGNEES) {
                throw new \Exception('Invalid co-assignee: max_coassignees');
            }
        }

        $ticket->setUpdatedAt(Ticket::nextUpdatedAt($ticket->getUpdatedAt()));

        // Validate ticket
        $errors = $ticket->validate();
        if (!empty($errors)) {
            throw new \Exception('Validation failed: ' . implode(', ', $errors));
        }

        try {
            $saved = $this->persistUnmergedOrFail($ticket, 'Failed to update ticket');
        } catch (\Exception $e) {
            if ($e->getMessage() === 'Cannot modify a ticket that has been merged into another ticket') {
                throw $e;
            }
            $this->logger->error('Failed to update ticket: ' . $e->getMessage(), ['exception' => $e]);
            throw new \Exception('Failed to update ticket');
        }
        if ($coAssigneesUpdate !== null && $this->assigneeService !== null) {
            try {
                $this->assigneeService->replaceCoAssignees($id, $coAssigneesUpdate, $this->actorTriple()[0] ?? '');
            } catch (\InvalidArgumentException $e) {
                throw new \Exception($e->getMessage(), 0, $e);
            }
        }
        return $saved;
    }

    /**
     * Change ticket status
     *
     * @param int $id
     * @param string $status
     * @return Ticket
     * @throws \Exception
     */
    public function changeStatus(int $id, string $status, ?callable $assertAuthorized = null): Ticket
    {
        $actor = $this->actorTriple();
        // The old status must be captured under the lock — a read outside it
        // could race a concurrent transition and report a false from-value.
        $oldStatus = null;
        $assertAndCapture = function (Ticket $t) use ($assertAuthorized, &$oldStatus): void {
            $oldStatus = $t->getStatus();
            if ($assertAuthorized !== null) {
                $assertAuthorized($t);
            }
        };
        try {
            $updated = $this->workflowLock->withTicketLocks(
                [$id],
                fn (): Ticket => $this->changeStatusLocked($id, $status, $assertAndCapture),
                'TicketCheck status'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }
        if ($actor !== null && $oldStatus !== null) {
            $this->notifier?->statusChanged($updated, (string)$oldStatus, $status, $actor[1], $actor[2]);
        }
        $this->emitTicketResolvedIfTransitioned($updated, $oldStatus);
        return $updated;
    }

    /**
     * MH-13 suite hook: fan out the typed ticket-resolved event exactly once
     * per resolution, after the workflow lock has released. Listener failure
     * must never roll back or break ticket resolution — survey fan-out is a
     * best-effort side effect, so dispatch errors are logged and swallowed.
     * Structural closes (merge/split) bypass this path deliberately.
     */
    private function emitTicketResolvedIfTransitioned(Ticket $ticket, ?string $oldStatus): void
    {
        if ($this->eventDispatcher === null) {
            return;
        }
        $wasClosed = $this->ticketStatuses !== null
            ? $this->ticketStatuses->isClosedKey($oldStatus)
            : Ticket::normalizeStatus($oldStatus) === Ticket::STATUS_DONE;
        $isClosed = $this->ticketStatuses !== null
            ? $this->ticketStatuses->isClosedKey($ticket->getStatus())
            : Ticket::normalizeStatus($ticket->getStatus()) === Ticket::STATUS_DONE;
        if ($wasClosed || !$isClosed) {
            return;
        }
        try {
            $this->eventDispatcher->dispatchTyped(\OCA\Ticketcheck\Event\TicketResolvedEvent::fromTicket($ticket));
        } catch (\Throwable $e) {
            $this->logger->error('Ticket-resolved event dispatch failed', [
                'exception' => $e,
                'ticket_id' => $ticket->getId(),
            ]);
        }
    }

    /**
     * @param null|callable(Ticket):void $assertAuthorized
     */
    private function changeStatusLocked(int $id, string $status, ?callable $assertAuthorized = null): Ticket
    {
        try {
            $ticket = $this->ticketMapper->find($id);
        } catch (\Exception $e) {
            throw new \Exception('Ticket not found');
        }

        $this->assertTicketNotMerged($ticket);
        if ($assertAuthorized !== null) {
            $assertAuthorized($ticket);
        }

        $status = $this->resolveStatusForWrite((string) $status, (string) $ticket->getStatus());
        $ticket->setStatus($status);
        $ticket->setUpdatedAt(Ticket::nextUpdatedAt($ticket->getUpdatedAt()));
        $this->syncClosedAtForStatus($ticket, $status);

        try {
            return $this->persistUnmergedOrFail($ticket, 'Failed to change ticket status');
        } catch (\Exception $e) {
            if ($e->getMessage() === 'Cannot modify a ticket that has been merged into another ticket') {
                throw $e;
            }
            $this->logger->error('Failed to change ticket status: ' . $e->getMessage(), ['exception' => $e]);
            throw new \Exception('Failed to change ticket status');
        }
    }

    /**
     * Assign ticket to user
     *
     * @param int $id
     * @param string $userId
     * @return Ticket
     * @throws \Exception
     */
    public function assignTicket(int $id, ?string $userId, ?callable $assertAuthorized = null): Ticket
    {
        $actor = $this->actorTriple();
        try {
            $updated = $this->workflowLock->withTicketLocks(
                [$id],
                fn (): Ticket => $this->assignTicketLocked($id, $userId, $assertAuthorized),
                'TicketCheck assign'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }
        if ($actor !== null && $userId !== null && $userId !== '') {
            $this->notifier?->assigned($updated, $userId, $actor[1]);
        }
        return $updated;
    }

    /**
     * @param null|callable(Ticket):void $assertAuthorized
     */
    private function assignTicketLocked(int $id, ?string $userId, ?callable $assertAuthorized = null): Ticket
    {
        try {
            $ticket = $this->ticketMapper->find($id);
        } catch (\Exception $e) {
            throw new \Exception('Ticket not found');
        }

        $this->assertTicketNotMerged($ticket);
        if ($assertAuthorized !== null) {
            $assertAuthorized($ticket);
        }

        if ($userId !== null && $userId !== '') {
            $validation = $this->userValidationService->validateUserForAssignment(
                $userId,
                (int) $ticket->getProjectId()
            );
            if (!$validation['valid']) {
                throw new \Exception('Invalid assignee: ' . $validation['reason']);
            }
        }

        // Set assigned user (null for unassigned)
        $ticket->setAssignedTo($userId !== null && $userId !== '' ? $userId : null);
        if ($userId !== null && $userId !== '') {
            // A user cannot be primary and co-assignee at once.
            $this->assigneeService?->dropCoRowForPrimary($id, $userId);
        }
        $ticket->setUpdatedAt(Ticket::nextUpdatedAt($ticket->getUpdatedAt()));

        // Auto-change status from NEW to IN_PROGRESS when assigning to someone
        if ($userId && $ticket->getStatus() === Ticket::STATUS_NEW) {
            $ticket->setStatus(Ticket::STATUS_IN_PROGRESS);
        }

        try {
            $saved = $this->persistUnmergedOrFail($ticket, 'Failed to assign ticket');
            $notifyActor = $this->actorTriple()[0] ?? null;
            if (is_string($notifyActor) && $notifyActor !== '') {
                $this->companionNotifications->notifyAssigned($saved, $notifyActor);
            }
            return $saved;
        } catch (\Exception $e) {
            if ($e->getMessage() === 'Cannot modify a ticket that has been merged into another ticket') {
                throw $e;
            }
            $this->logger->error('Failed to assign ticket: ' . $e->getMessage(), ['exception' => $e]);
            throw new \Exception('Failed to assign ticket');
        }
    }

    /**
     * Serialize guest create/reply activity so the daily rate ceiling cannot be
     * exceeded by parallel requests that both pass a check-then-act gate.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     * @throws \InvalidArgumentException when another request holds the gate
     */
    public function withGuestActivityGate(string $userId, callable $callback): mixed
    {
        $userId = trim($userId);
        if ($userId === '') {
            return $callback();
        }

        return $this->workflowLock->withExclusiveKey(
            'ticketcheck/guest/activity/' . $userId,
            $callback,
            'TicketCheck guest rate gate'
        );
    }

    /**
     * Run $callback under an exclusive per-guest password-fail gate so parallel
     * wrong-password POSTs cannot exceed the attempt ceiling.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withGuestPasswordFailGate(string $userId, callable $callback): mixed
    {
        $userId = trim($userId);
        if ($userId === '') {
            return $callback();
        }

        return $this->workflowLock->withExclusiveKey(
            'ticketcheck/guest/pwfail/' . $userId,
            $callback,
            'TicketCheck guest password fail gate'
        );
    }

    /**
     * Delete a ticket and any merge shells that point at it.
     *
     * Shells must be removed with the survivor: otherwise getActiveTicket /
     * inbound/+address hops break on dangling merged_into_id rows.
     *
     * @param int $id
     * @param null|callable(\OCA\Ticketcheck\Db\Ticket):void $assertAuthorized
     * @return void
     * @throws \Exception
     */
    public function deleteTicket(int $id, ?callable $assertAuthorized = null): void
    {
        try {
            $maxPasses = 5;
            $stable = false;
            for ($pass = 0; $pass < $maxPasses; $pass++) {
                $shellIds = $this->ticketMapper->findIdsMergedInto($id);
                $lockIds = array_values(array_unique(array_merge([$id], $shellIds)));
                $stable = false;
                $this->workflowLock->withTicketLocks(
                    $lockIds,
                    function () use ($id, $lockIds, $assertAuthorized, &$stable): void {
                        $shellIdsNow = $this->ticketMapper->findIdsMergedInto($id);
                        $needed = array_values(array_unique(array_merge([$id], $shellIdsNow)));
                        sort($needed, SORT_NUMERIC);
                        $lockedSorted = $lockIds;
                        sort($lockedSorted, SORT_NUMERIC);
                        if ($needed !== $lockedSorted) {
                            // Shell set changed while waiting for locks — retry.
                            return;
                        }

                        try {
                            $ticket = $this->ticketMapper->find($id);
                        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
                            $stable = true;
                            return;
                        }
                        if ($assertAuthorized !== null) {
                            $assertAuthorized($ticket);
                        }

                        if ($this->timeCaptures !== null) {
                            foreach ($shellIdsNow as $shellId) {
                                $this->timeCaptures->prepareTicketDeletion($shellId);
                            }
                            $this->timeCaptures->prepareTicketDeletion($id);
                        }
                        foreach ($shellIdsNow as $shellId) {
                            $this->purgeTicketRowAndDependencies($shellId);
                        }
                        $this->purgeTicketRowAndDependencies($id);
                        $stable = true;
                    },
                    'TicketCheck delete'
                );
                if ($stable) {
                    break;
                }
            }
            if (!$stable) {
                throw new \Exception('Failed to delete ticket: merge shells changed under concurrency');
            }
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        } catch (\Exception $e) {
            if (str_starts_with($e->getMessage(), 'Failed to delete ticket')) {
                throw $e;
            }
            // Preserve authz denials (AppAccessDeniedException extends Exception).
            if ($e instanceof \OCA\Ticketcheck\Exception\AppAccessDeniedException) {
                throw $e;
            }
            $this->logger->error('Failed to delete ticket: ' . $e->getMessage(), ['exception' => $e]);
            throw new \Exception('Failed to delete ticket');
        }
    }

    /**
     * Purge comments, attachments, relations, and the ticket row (caller holds locks).
     */
    private function purgeTicketRowAndDependencies(int $id): void
    {
        try {
            $ticket = $this->ticketMapper->find($id);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            // Already removed (e.g. project cascade deleted a shell first).
            return;
        }

        // File cleanup first — filesystem can't roll back, so it runs
        // outside the row-delete transaction (same copy-first law as merge).
        $cleanupResult = $this->attachmentCleanupService->cleanupTicketAttachments($id);
        $this->logger->info('Ticket attachment cleanup completed', [
            'ticket_id' => $id,
            'files_deleted' => $cleanupResult['files_deleted'],
            'files_failed' => $cleanupResult['files_failed'],
            'directories_cleaned' => $cleanupResult['directories_cleaned'],
        ]);

        // Row deletes (comments, move-audit, attachments, relations, ticket)
        // are one unit — a partial delete leaves orphans or a bare ticket.
        $this->db->beginTransaction();
        try {
            $this->commentMapper->deleteByTicketId($id);
            // Move audit rows reference the ticket on either side — dropping
            // them with the ticket avoids orphans (audit survives comment
            // purge, not ticket deletion).
            $this->commentMoveMapper?->deleteByTicketId($id);
            $this->attachmentMapper->deleteByTicketId($id);
            $this->ticketRelationService->purgeForTicket($id);
            $this->timeCaptures?->deleteRowsForTicket($id);
            // PM-07-AC4: queued customer mail for a deleted ticket must never
            // go out. Same transaction as the row deletes.
            $this->mailOutbox?->cancelPendingByKeyPrefix(\OCA\Ticketcheck\Db\MailOutboxMapper::CUSTOMER_MAIL_KEY_PREFIX . $id . ':');
            $this->ticketMapper->delete($ticket);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Add comment to ticket
     *
     * @param int $ticketId
     * @param string $content
     * @param bool $isInternal
     * @return Comment
     * @throws \Exception
     */
    public function addComment(
        int $ticketId,
        string $content,
        bool $isInternal = false,
        bool $requireOpen = false,
        ?callable $assertAuthorized = null,
        ?bool $isCustomerComment = null,
        bool $deferNotification = false
    ): Comment {
        $actor = $this->actorTriple();
        if ($actor === null) {
            throw new \Exception('User not authenticated');
        }

        $notifyTicket = null;
        try {
            $comment = $this->workflowLock->withTicketLocks(
                [$ticketId],
                // fn() would capture $notifyTicket by value — the by-ref
                // ticket hand-off requires a real closure (US-07).
                function () use ($ticketId, $content, $isInternal, $actor, $requireOpen, $assertAuthorized, &$notifyTicket): Comment {
                    return $this->addCommentLocked(
                        $ticketId,
                        $content,
                        $isInternal,
                        $actor,
                        $requireOpen,
                        $assertAuthorized,
                        $notifyTicket
                    );
                },
                'TicketCheck comment'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }

        // Customer-facing fan-out lives here so web, portal and companion
        // comments produce the identical recipient set (US-07). Internal
        // notes never trigger customer mail (NN-04).
        if (!$deferNotification && !$isInternal && $notifyTicket instanceof Ticket) {
            $isCustomer = $isCustomerComment ?? PortalActorResolver::isIdentityActor($actor[0]);
            $this->notifier?->commentAdded(
                $notifyTicket,
                (string)$comment->getAuthorName(),
                $content,
                $actor[0],
                $isCustomer,
                $actor[2],
                (int)$comment->getId()
            );
        }
        return $comment;
    }

    /**
     * @param array{0:string,1:string,2:?string} $actor [uid, displayName, email]
     * @param null|callable(Ticket):void $assertAuthorized
     * @param-out Ticket $ticketOut
     */
    private function addCommentLocked(
        int $ticketId,
        string $content,
        bool $isInternal,
        array $actor,
        bool $requireOpen = false,
        ?callable $assertAuthorized = null,
        ?Ticket &$ticketOut = null
    ): Comment {
        [$actorUid, $actorName, $actorEmail] = $actor;
        // Callers must authorize the surviving ticket and pass its id.
        // Silent merge-chain hops here would re-open IDOR if authz ran on the source.
        try {
            $ticket = $this->ticketMapper->find($ticketId);
        } catch (\Exception $e) {
            throw new \Exception('Ticket not found');
        }
        $this->assertTicketNotMerged($ticket);
        $ticketOut = $ticket;
        if ($assertAuthorized !== null) {
            $assertAuthorized($ticket);
        }
        if ($requireOpen && !$this->isTicketOpenForWorkflow($ticket)) {
            throw new \Exception('portal_ticket_closed_no_reply');
        }

        $comment = new Comment();
        $comment->setTicketId($ticketId);
        $comment->setUserId($actorUid);

        // Get display name - fallback to UID if display name is empty
        $displayName = $actorName;
        if (trim($displayName) === '') {
            $displayName = $actorUid;
        }
        $comment->setAuthorName($displayName);

        $comment->setAuthorEmail($actorEmail);
        $comment->setContent($content);
        $comment->setIsInternal($isInternal);
        $comment->setCreatedAt(new \DateTime());

        // Validate comment
        $errors = $comment->validate();
        if (!empty($errors)) {
            throw new \Exception('Validation failed: ' . implode(', ', $errors));
        }

        try {
            $savedComment = $this->commentMapper->insert($comment);

            // Atomic bump: if a concurrent merge won, remove the orphan comment
            // only while it still points at this ticket (never the survivor).
            if (!$this->ticketMapper->touchUpdatedAtIfUnmerged($ticketId)) {
                try {
                    $this->commentMapper->deleteIfOnTicket((int) $savedComment->getId(), $ticketId);
                } catch (\Throwable $cleanup) {
                    $this->logger->error('Failed to clean orphan comment after merge race', [
                        'ticket_id' => $ticketId,
                        'comment_id' => $savedComment->getId(),
                        'exception' => $cleanup,
                    ]);
                }
                throw new \Exception('Cannot modify a ticket that has been merged into another ticket');
            }

            /** @var Comment $savedComment */
            if (!$isInternal) {
                try {
                    $freshTicket = $this->ticketMapper->find($ticketId);
                    $this->companionNotifications->notifyPublicComment($freshTicket, $actorUid);
                } catch (\Throwable $notifyError) {
                    $this->logger->warning('TicketCheck public comment notification failed', [
                        'ticket_id' => $ticketId,
                        'exception' => $notifyError,
                    ]);
                }
            }
            return $savedComment;
        } catch (\Exception $e) {
            if ($e->getMessage() === 'Cannot modify a ticket that has been merged into another ticket') {
                throw $e;
            }
            $this->logger->error('Failed to add comment: ' . $e->getMessage(), ['exception' => $e]);
            throw new \Exception('Failed to add comment');
        }
    }

    /**
     * Add comment from external source (e.g. inbound email) - no user session required
     *
     * @param int $ticketId
     * @param string $content
     * @param string $authorEmail
     * @param string $authorName
     * @return Comment
     * @throws \Exception
     */
    public function addCommentFromEmail(int $ticketId, string $content, string $authorEmail, string $authorName = '', string $inboundMsgHash = ''): Comment
    {
        // Effects ledger marker: the insert and the marker are one atomic DB
        // write, so a retried inbound attempt recovers the existing comment
        // instead of duplicating it (ATLAS ARCH-01).
        $inboundHash = strtolower(trim($inboundMsgHash));
        // Plus-addressing may still target a merged source id; follow the chain.
        // Sender authz is re-checked under the lock against the ticket being written
        // so a concurrent merge cannot inject a comment onto a different survivor.
        // One retry covers a merge that lands between resolve and the unmerged touch.
        $lastError = null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $ticket = $this->getActiveTicket($ticketId);
            } catch (\Exception $e) {
                throw new \Exception('Ticket not found');
            }
            $activeId = (int) $ticket->getId();

            $notifyTicket = null;
            $recovered = false;
            try {
                $saved = $this->workflowLock->withTicketLocks(
                    [$activeId],
                    function () use ($activeId, $content, $authorEmail, $authorName, $inboundHash, &$notifyTicket, &$recovered): Comment {
                        // Re-resolve under the lock. If a merge just finished, the
                        // source lock does not protect the survivor — bail out so
                        // the outer retry locks the real active ticket.
                        $ticket = $this->getActiveTicket($activeId);
                        $notifyTicket = $ticket;
                        $lockedId = (int) $ticket->getId();
                        if ($lockedId !== $activeId) {
                            throw new \Exception('Cannot modify a ticket that has been merged into another ticket');
                        }

                        $customerEmail = strtolower(trim((string) $ticket->getCustomerEmail()));
                        $senderEmail = strtolower(trim($authorEmail));
                        if ($customerEmail === '' || $customerEmail !== $senderEmail) {
                            throw new \Exception('Sender not authorized for this ticket');
                        }

                        $comment = new Comment();
                        $comment->setTicketId($lockedId);
                        $comment->setUserId($this->inboundActorForEmail($authorEmail));
                        $comment->setAuthorName(trim($authorName) !== '' ? trim($authorName) : $authorEmail);
                        $comment->setAuthorEmail($authorEmail);
                        $comment->setContent($content);
                        $comment->setIsInternal(false);
                        $comment->setCreatedAt(new \DateTime());
                        $comment->setInboundMsgHash($inboundHash !== '' ? $inboundHash : null);

                        $errors = $comment->validate();
                        if (!empty($errors)) {
                            throw new \Exception('Validation failed: ' . implode(', ', $errors));
                        }

                        try {
                            $savedComment = $this->commentMapper->insert($comment);
                        } catch (\OCP\DB\Exception $e) {
                            if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION && $inboundHash !== '') {
                                $existing = $this->commentMapper->findByInboundMsgHash($inboundHash);
                                if ($existing !== null) {
                                    // Same merge-race contract as a fresh insert.
                                    if ((int) $existing->getTicketId() !== $lockedId
                                        || !$this->ticketMapper->touchUpdatedAtIfUnmerged($lockedId)) {
                                        throw new \Exception('Cannot modify a ticket that has been merged into another ticket');
                                    }
                                    $recovered = true;
                                    return $existing;
                                }
                            }
                            throw $e;
                        }
                        if ($this->ticketMapper->touchUpdatedAtIfUnmerged($lockedId)) {
                            /** @var Comment $savedComment */
                            return $savedComment;
                        }
                        try {
                            $this->commentMapper->deleteIfOnTicket((int) $savedComment->getId(), $lockedId);
                        } catch (\Throwable $cleanup) {
                            $this->logger->error('Failed to clean orphan inbound comment after merge race', [
                                'ticket_id' => $lockedId,
                                'comment_id' => $savedComment->getId(),
                                'exception' => $cleanup,
                            ]);
                        }
                        throw new \Exception('Cannot modify a ticket that has been merged into another ticket');
                    },
                    'TicketCheck inbound comment'
                );
                // Parity with a portal-posted customer comment (US-07 AC-4):
                // the same guest/requester/creator/external legs are
                // evaluated. self_author suppresses echoing the reply back to
                // the sender (authorEmail == customer_email by authz rule).
                // A recovered comment already notified on the earlier attempt.
                if (!$recovered && $notifyTicket instanceof Ticket) {
                    $this->notifier?->commentAdded($notifyTicket, $saved->getAuthorName(), $content, null, true, $authorEmail, (int)$saved->getId());
                }
                return $saved;
            } catch (\InvalidArgumentException $e) {
                $lastError = new \Exception($e->getMessage(), 0, $e);
                continue;
            } catch (\Exception $e) {
                if ($e->getMessage() === 'Sender not authorized for this ticket') {
                    throw $e;
                }
                if ($e->getMessage() === 'Cannot modify a ticket that has been merged into another ticket') {
                    $lastError = $e;
                    // Follow the new survivor on the next attempt.
                    $ticketId = $activeId;
                    continue;
                }
                $this->logger->error('Failed to add comment from email: ' . $e->getMessage(), ['exception' => $e]);
                throw new \Exception('Failed to add comment');
            }
        }

        throw $lastError ?? new \Exception('Failed to add comment');
    }

    /** Inbound comment actor: identity e-mail → portal:<id>, else null (spec US-T06). */
    private function inboundActorForEmail(string $email): ?string
    {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('id')->from('helpdesk_guest_identity')
                ->where($qb->expr()->eq('email', $qb->createNamedParameter(strtolower(trim($email)))))
                ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('active')))
                ->setMaxResults(1);
            $row = $qb->executeQuery()->fetch();
            return $row !== false ? 'portal:' . (int)$row['id'] : null;
        } catch (\Throwable) {
            return null; // table may not exist on legacy schema — keep email-only actor
        }
    }

    /**
     * Get comments for a ticket
     *
     * @param int $ticketId
     * @param bool $includeInternal
     * @return list<Comment>
     */
    public function getComments(int $ticketId, bool $includeInternal = true, bool $includeDeleted = false): array
    {
        if ($includeDeleted) {
            return array_values($this->commentMapper->findByTicketIdIncludingDeleted($ticketId, $includeInternal));
        }
        return array_values($this->commentMapper->findByTicketId($ticketId, $includeInternal));
    }

    /**
     * Get attachments for a ticket
     *
     * @param int $ticketId
     * @return list<Attachment>
     */
    public function getAttachments(int $ticketId): array
    {
        return array_values($this->attachmentMapper->findByTicketId($ticketId));
    }

    /**
     * Whether the viewer may download this attachment.
     *
     * Ticket-level attachments (no comment) are visible to anyone who can view the ticket.
     * Attachments on internal notes are hidden unless the viewer may see internal notes —
     * otherwise sequential attachment IDs would leak private staff files.
     */
    public function canViewerAccessAttachment(Attachment $attachment, bool $canViewInternalNotes): bool
    {
        if ($canViewInternalNotes) {
            return true;
        }

        $commentId = $attachment->getCommentId();
        if ($commentId === null || $commentId <= 0) {
            return true;
        }

        try {
            $comment = $this->commentMapper->find($commentId);
        } catch (\Throwable $e) {
            // Fail closed: orphaned comment_id must not expose bytes.
            $this->logger->warning('Attachment references missing comment; denying download', [
                'attachment_id' => $attachment->getId(),
                'comment_id' => $commentId,
                'exception' => $e,
            ]);
            return false;
        }

        return !$comment->getIsInternal();
    }

    /**
     * Generate a unique ticket number
     *
     * @return string
     */
    private function generateUniqueTicketNumber(): string
    {
        $maxAttempts = 10;
        $attempt = 0;

        do {
            $ticketNumber = Ticket::generateTicketNumber();
            try {
                $this->ticketMapper->findByTicketNumber($ticketNumber);
                // If we get here, the number exists, try again
                $attempt++;
            } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
                // Perfect, this number doesn't exist yet
                return $ticketNumber;
            }
        } while ($attempt < $maxAttempts);

        throw new \Exception('Failed to generate unique ticket number');
    }

    /**
     * Recalculate SLA due dates for the ticket's current priority.
     * Used by updateTicket and escalation so priority changes keep deadlines consistent.
     */
    public function recalculateSlaDates(Ticket $ticket): void
    {
        $this->calculateSLADates($ticket);
    }

    /**
     * Calculate SLA due dates from the priority's targets (Settings → SLA),
     * in business hours when the SLA calendar is enabled.
     *
     * @param Ticket $ticket
     * @return void
     */
    private function calculateSLADates(Ticket $ticket): void
    {
        $this->slaPolicy ??= new SlaPolicyService($this->config);
        $due = $this->slaPolicy->dueDates((string) $ticket->getPriority(), new \DateTime());

        $ticket->setSlaResponseDue($due['response']);
        $ticket->setSlaResolutionDue($due['resolution']);

        // Fresh SLA clock: allow breach alerts for the new due dates (e.g. after priority change).
        $ticket->setSlaResponseAlertedAt(null);
        $ticket->setSlaResolutionAlertedAt(null);
    }

    /**
     * Add attachment to ticket
     *
     * @param int $ticketId
     * @param string $filePath
     * @param string $fileName
     * @param int $fileSize
     * @param string $mimeType
     * @return \OCA\Ticketcheck\Db\Attachment
     * @throws \Exception
     */
    public function addAttachment(
        int $ticketId,
        string $filePath,
        string $fileName,
        int $fileSize,
        string $mimeType,
        ?int $commentId = null,
        bool $requireOpen = false,
        ?callable $assertAuthorized = null,
        bool $rejectInternalComments = false
    ): \OCA\Ticketcheck\Db\Attachment {
        $actor = $this->actorTriple();
        if ($actor === null) {
            throw new \Exception('User not authenticated');
        }

        try {
            return $this->workflowLock->withTicketLocks(
                [$ticketId],
                fn (): Attachment => $this->addAttachmentLocked(
                    $ticketId,
                    $filePath,
                    $fileName,
                    $fileSize,
                    $mimeType,
                    $commentId,
                    $actor[0],
                    $requireOpen,
                    $assertAuthorized,
                    $rejectInternalComments
                ),
                'TicketCheck attachment'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }
    }

    /**
     * Persist upload bytes and insert the attachment row under one ticket lock
     * (closes merge↔orphan races where files were written before the lock).
     *
     * @param null|callable(Ticket):void $assertAuthorized
     */
    public function addAttachmentFromUploadedFile(
        int $ticketId,
        string $tmpPath,
        string $originalName,
        int $fileSize,
        string $mimeType,
        ?int $commentId = null,
        bool $requireOpen = false,
        ?callable $assertAuthorized = null,
        bool $rejectInternalComments = false
    ): Attachment {
        $actor = $this->actorTriple();
        if ($actor === null) {
            throw new \Exception('User not authenticated');
        }
        $actorUid = $actor[0];

        try {
            return $this->workflowLock->withTicketLocks(
                [$ticketId],
                function () use (
                    $ticketId,
                    $tmpPath,
                    $originalName,
                    $fileSize,
                    $mimeType,
                    $commentId,
                    $actorUid,
                    $requireOpen,
                    $assertAuthorized,
                    $rejectInternalComments
                ): Attachment {
                    try {
                        $ticket = $this->ticketMapper->find($ticketId);
                    } catch (\Exception $e) {
                        throw new \Exception('Ticket not found');
                    }
                    $this->assertTicketNotMerged($ticket);
                    if ($assertAuthorized !== null) {
                        $assertAuthorized($ticket);
                    }
                    if ($requireOpen && !$this->isTicketOpenForWorkflow($ticket)) {
                        throw new \Exception('portal_ticket_closed_no_reply');
                    }
                    $boundCommentId = $this->assertCommentBelongsToTicket(
                        $ticketId,
                        $commentId,
                        $rejectInternalComments
                    );

                    $storedName = $this->attachmentUploadService->persistUploadedFile(
                        $ticketId,
                        $tmpPath,
                        $originalName
                    );
                    if ($storedName === null) {
                        throw new \Exception('Failed to save file');
                    }

                    try {
                        return $this->insertAttachmentRow(
                            $ticketId,
                            $storedName,
                            $originalName,
                            $fileSize,
                            $mimeType,
                            $boundCommentId,
                            $actorUid
                        );
                    } catch (\Throwable $e) {
                        $this->attachmentUploadService->deletePersistedFile($ticketId, $storedName);
                        throw $e;
                    }
                },
                'TicketCheck attachment upload'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }
    }

    /**
     * Persist a server-side staged attachment for an authenticated interactive
     * actor (for example a copy staged from the actor's Nextcloud Files). This
     * is the attachment authority path for non-multipart sources: the ticket
     * lock is taken before bytes are persisted, authorization is re-evaluated
     * against the locked row, merge tombstones are rejected, and orphaned bytes
     * are removed when the DB insert fails.
     *
     * @param null|callable(Ticket):void $assertAuthorized
     */
    public function addAttachmentFromStoredFile(
        int $ticketId,
        string $tmpPath,
        string $originalName,
        int $fileSize,
        string $mimeType,
        ?int $commentId = null,
        bool $requireOpen = false,
        ?callable $assertAuthorized = null,
        bool $rejectInternalComments = false
    ): Attachment {
        $actor = $this->actorTriple();
        if ($actor === null) {
            throw new \Exception('User not authenticated');
        }
        $actorUid = $actor[0];

        try {
            return $this->workflowLock->withTicketLocks(
                [$ticketId],
                function () use (
                    $ticketId,
                    $tmpPath,
                    $originalName,
                    $fileSize,
                    $mimeType,
                    $commentId,
                    $actorUid,
                    $requireOpen,
                    $assertAuthorized,
                    $rejectInternalComments
                ): Attachment {
                    try {
                        $ticket = $this->ticketMapper->find($ticketId);
                    } catch (\Exception $e) {
                        throw new \Exception('Ticket not found');
                    }
                    $this->assertTicketNotMerged($ticket);
                    if ($assertAuthorized !== null) {
                        $assertAuthorized($ticket);
                    }
                    if ($requireOpen && !$this->isTicketOpenForWorkflow($ticket)) {
                        throw new \Exception('portal_ticket_closed_no_reply');
                    }
                    $boundCommentId = $this->assertCommentBelongsToTicket(
                        $ticketId,
                        $commentId,
                        $rejectInternalComments
                    );

                    $storedName = $this->attachmentUploadService->persistStoredFile(
                        $ticketId,
                        $tmpPath,
                        $originalName
                    );
                    if ($storedName === null) {
                        throw new \Exception('Failed to save file');
                    }

                    try {
                        return $this->insertAttachmentRow(
                            $ticketId,
                            $storedName,
                            $originalName,
                            $fileSize,
                            $mimeType,
                            $boundCommentId,
                            $actorUid
                        );
                    } catch (\Throwable $e) {
                        $this->attachmentUploadService->deletePersistedFile($ticketId, $storedName);
                        throw $e;
                    }
                },
                'TicketCheck staged attachment'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }
    }

    /**
     * Persist a server-side staged attachment (inbound mail, defect-report
     * facade — no session). Same lock + merge-safety + orphan cleanup as
     * addAttachmentFromUploadedFile; uploaded_by carries the caller's
     * provenance marker (default 'inbound-email').
     */
    public function addAttachmentFromEmail(
        int $ticketId,
        string $tmpPath,
        string $originalName,
        int $fileSize,
        string $mimeType,
        ?int $commentId = null,
        string $uploadedBy = 'inbound-email'
    ): Attachment {
        try {
            return $this->workflowLock->withTicketLocks(
                [$ticketId],
                function () use ($ticketId, $tmpPath, $originalName, $fileSize, $mimeType, $commentId, $uploadedBy): Attachment {
                    try {
                        $ticket = $this->ticketMapper->find($ticketId);
                    } catch (\Exception $e) {
                        throw new \Exception('Ticket not found');
                    }
                    $this->assertTicketNotMerged($ticket);
                    $boundCommentId = $this->assertCommentBelongsToTicket(
                        $ticketId,
                        $commentId,
                        false
                    );

                    $storedName = $this->attachmentUploadService->persistStoredFile(
                        $ticketId,
                        $tmpPath,
                        $originalName
                    );
                    if ($storedName === null) {
                        throw new \Exception('Failed to save file');
                    }

                    try {
                        return $this->insertAttachmentRow(
                            $ticketId,
                            $storedName,
                            $originalName,
                            $fileSize,
                            $mimeType,
                            $boundCommentId,
                            $uploadedBy
                        );
                    } catch (\Throwable $e) {
                        $this->attachmentUploadService->deletePersistedFile($ticketId, $storedName);
                        throw $e;
                    }
                },
                'TicketCheck inbound attachment'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }
    }

    /**
     * @param null|callable(Ticket):void $assertAuthorized
     */
    private function addAttachmentLocked(
        int $ticketId,
        string $filePath,
        string $fileName,
        int $fileSize,
        string $mimeType,
        ?int $commentId,
        string $actorUid,
        bool $requireOpen = false,
        ?callable $assertAuthorized = null,
        bool $rejectInternalComments = false
    ): Attachment {
        try {
            $ticket = $this->ticketMapper->find($ticketId);
        } catch (\Exception $e) {
            throw new \Exception('Ticket not found');
        }
        $this->assertTicketNotMerged($ticket);
        if ($assertAuthorized !== null) {
            $assertAuthorized($ticket);
        }
        if ($requireOpen && !$this->isTicketOpenForWorkflow($ticket)) {
            throw new \Exception('portal_ticket_closed_no_reply');
        }
        $boundCommentId = $this->assertCommentBelongsToTicket(
            $ticketId,
            $commentId,
            $rejectInternalComments
        );

        return $this->insertAttachmentRow(
            $ticketId,
            $filePath,
            $fileName,
            $fileSize,
            $mimeType,
            $boundCommentId,
            $actorUid
        );
    }

    private function insertAttachmentRow(
        int $ticketId,
        string $filePath,
        string $fileName,
        int $fileSize,
        string $mimeType,
        ?int $commentId,
        string $uploadedBy
    ): Attachment {
        $attachment = new Attachment();
        $attachment->setTicketId($ticketId);
        $attachment->setCommentId($commentId);
        $attachment->setFilePath($filePath);
        $attachment->setFileName($fileName);
        $attachment->setFileSize($fileSize);
        $attachment->setMimeType($mimeType);
        $attachment->setUploadedBy($uploadedBy);
        $attachment->setUploadedAt(new \DateTime());

        $errors = $attachment->validate();
        if (!empty($errors)) {
            throw new \Exception('Validation failed: ' . implode(', ', $errors));
        }

        try {
            $savedAttachment = $this->attachmentMapper->insert($attachment);

            if (!$this->ticketMapper->touchUpdatedAtIfUnmerged($ticketId)) {
                try {
                    $attachmentId = (int) $savedAttachment->getId();
                    if ($this->attachmentMapper->deleteIfOnTicket($attachmentId, $ticketId)) {
                        $dataDir = (string) $this->config->getSystemValue('datadirectory', '');
                        $safePath = basename($filePath);
                        if ($safePath !== '' && $safePath !== '.' && $dataDir !== '') {
                            $absolute = rtrim($dataDir, '/') . '/helpdesk_attachments/' . $ticketId . '/' . $safePath;
                            if (is_file($absolute)) {
                                @unlink($absolute);
                            }
                        }
                    }
                } catch (\Throwable $cleanup) {
                    // best-effort: orphan cleanup after merge race; failure path still throws the merge error
                    $this->logger->error('Failed to clean orphan attachment after merge race', [
                        'ticket_id' => $ticketId,
                        'attachment_id' => $savedAttachment->getId(),
                        'exception' => $cleanup,
                    ]);
                }
                throw new \Exception('Cannot modify a ticket that has been merged into another ticket');
            }

            /** @var Attachment $savedAttachment */
            return $savedAttachment;
        } catch (\Exception $e) {
            if ($e->getMessage() === 'Cannot modify a ticket that has been merged into another ticket') {
                throw $e;
            }
            $this->logger->error('Failed to add attachment: ' . $e->getMessage(), ['exception' => $e]);
            throw new \Exception('Failed to add attachment');
        }
    }

    /**
     * Ensure comment_id belongs to this ticket (and is public when required).
     */
    private function assertCommentBelongsToTicket(
        int $ticketId,
        ?int $commentId,
        bool $rejectInternalComments
    ): ?int {
        if ($commentId === null) {
            return null;
        }
        try {
            $comment = $this->commentMapper->find($commentId);
        } catch (\Exception $e) {
            throw new \Exception('Invalid comment');
        }
        if ((int) $comment->getTicketId() !== $ticketId) {
            throw new \Exception('Invalid comment');
        }
        if ($rejectInternalComments && $comment->getIsInternal()) {
            throw new \Exception('Invalid comment');
        }
        return $commentId;
    }

    /**
     * Delete an attachment (DB row and file bytes) under the ticket workflow lock,
     * so it cannot race a concurrent merge that re-points the row to the survivor.
     *
     * @param null|callable(Ticket):void $assertAuthorized
     * @throws \Exception 'Attachment not found' when the row is missing or no longer on this ticket
     */
    public function deleteAttachment(int $ticketId, int $attachmentId, ?callable $assertAuthorized = null): void
    {
        try {
            $this->workflowLock->withTicketLocks(
                [$ticketId],
                function () use ($ticketId, $attachmentId, $assertAuthorized): void {
                    try {
                        $ticket = $this->ticketMapper->find($ticketId);
                    } catch (\Exception $e) {
                        throw new \Exception('Ticket not found');
                    }
                    $this->assertTicketNotMerged($ticket);
                    if ($assertAuthorized !== null) {
                        $assertAuthorized($ticket);
                    }
                    $this->deleteAttachmentLocked($ticketId, $attachmentId);
                },
                'TicketCheck attachment delete'
            );
        } catch (\InvalidArgumentException $e) {
            throw new \Exception($e->getMessage(), 0, $e);
        }
    }

    private function deleteAttachmentLocked(int $ticketId, int $attachmentId): void
    {
        try {
            $attachment = $this->attachmentMapper->find($attachmentId);
        } catch (\Exception $e) {
            throw new \Exception('Attachment not found');
        }
        if ((int) $attachment->getTicketId() !== $ticketId) {
            // A merge may have re-pointed the row to the survivor; it is no
            // longer this ticket's attachment, so never touch row or bytes here.
            throw new \Exception('Attachment not found');
        }

        // Row first: if this fails nothing is lost. A crash after the row
        // delete can only leak orphan bytes, never leave a dangling row.
        if (!$this->attachmentMapper->deleteIfOnTicket($attachmentId, $ticketId)) {
            throw new \Exception('Attachment not found');
        }

        $dataDir = (string) $this->config->getSystemValue('datadirectory', '');
        $safeName = basename((string) $attachment->getFilePath());
        if ($dataDir !== '' && $safeName !== '' && $safeName !== '.') {
            $absolute = rtrim($dataDir, '/') . '/helpdesk_attachments/' . $ticketId . '/' . $safeName;
            if (is_file($absolute) && !@unlink($absolute)) {
                $this->logger->warning('Attachment row deleted but file could not be removed', [
                    'ticket_id' => $ticketId,
                    'attachment_id' => $attachmentId,
                    'file' => $safeName,
                ]);
            }
        }
    }

    /**
     * Delete an attachment by id at whatever ticket currently owns the row.
     * Used for batch compensation when a concurrent merge may have moved the
     * attachment to the survivor after it was uploaded under a source id.
     *
     * Best-effort: missing rows are treated as already cleaned up.
     * Retries once if the row moves again while waiting for the lock.
     */
    public function deleteAttachmentWherever(int $attachmentId): void
    {
        if ($attachmentId <= 0) {
            return;
        }

        $last = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                try {
                    $attachment = $this->attachmentMapper->find($attachmentId);
                } catch (\Exception $e) {
                    return;
                }
                $homeId = (int) $attachment->getTicketId();
                if ($homeId <= 0) {
                    return;
                }

                $this->workflowLock->withTicketLocks(
                    [$homeId],
                    function () use ($attachmentId, $homeId): void {
                        try {
                            $fresh = $this->attachmentMapper->find($attachmentId);
                        } catch (\Exception $e) {
                            return;
                        }
                        $currentId = (int) $fresh->getTicketId();
                        if ($currentId !== $homeId) {
                            throw new \InvalidArgumentException('attachment_moved_retry');
                        }
                        try {
                            $ticket = $this->ticketMapper->find($currentId);
                        } catch (\Exception $e) {
                            throw new \Exception('Ticket not found');
                        }
                        // Survivor is fine; merged shells should not still hold the row.
                        $this->assertTicketNotMerged($ticket);
                        $this->deleteAttachmentLocked($currentId, $attachmentId);
                    },
                    'TicketCheck attachment compensate-delete'
                );
                return;
            } catch (\InvalidArgumentException $e) {
                $last = $e;
                if ($e->getMessage() !== 'attachment_moved_retry') {
                    throw new \Exception($e->getMessage(), 0, $e);
                }
            }
        }
        if ($last instanceof \InvalidArgumentException) {
            throw new \Exception($last->getMessage(), 0, $last);
        }
    }

    /**
     * Delete a comment (and its attachments) under the ticket workflow lock.
     * Used to compensate when a bundled attach batch fails after the comment insert.
     *
     * Merge-safe: resolves the comment's current ticket_id (may be the survivor
     * after a concurrent merge moved the row) and locks that home ticket.
     * Retries once if the comment moves again while waiting for the lock.
     *
     * @throws \InvalidArgumentException when the workflow lock cannot be acquired
     * @throws \Exception when the comment row could not be removed
     */
    public function deleteComment(int $ticketId, int $commentId): void
    {
        $last = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $this->deleteCommentOnce($ticketId, $commentId);
                return;
            } catch (\InvalidArgumentException $e) {
                $last = $e;
                if ($e->getMessage() !== 'comment_moved_retry') {
                    throw $e;
                }
            }
        }
        if ($last instanceof \InvalidArgumentException) {
            throw $last;
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Exception
     */
    private function deleteCommentOnce(int $ticketId, int $commentId): void
    {
        if ($commentId <= 0) {
            return;
        }

        try {
            $comment = $this->commentMapper->find($commentId);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return;
        }

        $homeId = (int) $comment->getTicketId();
        if ($homeId <= 0) {
            return;
        }

        // Compensation must only touch this comment if it still belongs to the
        // requested ticket or that ticket's merge survivor.
        if ($ticketId > 0 && $homeId !== $ticketId) {
            try {
                $survivor = $this->getActiveTicket($ticketId);
                if ((int) $survivor->getId() !== $homeId) {
                    throw new \InvalidArgumentException('comment_not_on_ticket');
                }
            } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
                // Source row already gone; comment lives on $homeId — proceed.
            } catch (\InvalidArgumentException $e) {
                throw $e;
            }
        }

        $this->workflowLock->withTicketLocks(
            [$homeId],
            function () use ($homeId, $commentId): void {
                try {
                    $comment = $this->commentMapper->find($commentId);
                } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
                    return;
                }
                $currentTicketId = (int) $comment->getTicketId();
                if ($currentTicketId !== $homeId) {
                    // Another merge moved the row while we waited for the lock.
                    throw new \InvalidArgumentException('comment_moved_retry');
                }

                $attachments = $this->attachmentMapper->findByCommentId($commentId);
                foreach ($attachments as $attachment) {
                    if ((int) $attachment->getTicketId() !== $homeId) {
                        continue;
                    }
                    try {
                        $this->deleteAttachmentLocked($homeId, (int) $attachment->getId());
                    } catch (\Throwable $e) {
                        $this->logger->warning('Compensation attachment delete failed', [
                            'ticket_id' => $homeId,
                            'comment_id' => $commentId,
                            'attachment_id' => $attachment->getId(),
                            'exception' => $e,
                        ]);
                    }
                }

                if (!$this->commentMapper->deleteIfOnTicket($commentId, $homeId)) {
                    throw new \Exception('Comment compensation delete failed');
                }
            },
            'TicketCheck comment compensate delete'
        );
    }

    /**
     * Count guest portal actions (tickets + public comments + attachments) in a time window.
     * Attachments must count so standalone uploads cannot bypass the daily ceiling.
     */
    public function countRecentPortalActionsByUser(string $userId, \DateTime $since): int
    {
        return $this->ticketMapper->countRecentByUser($userId, $since)
            + $this->commentMapper->countRecentByUserId($userId, $since)
            + $this->attachmentMapper->countRecentByUserId($userId, $since);
    }

    public function isTicketOpenForWorkflow(Ticket $ticket): bool
    {
        $status = (string)$ticket->getStatus();
        if ($this->ticketStatuses !== null) {
            return $this->ticketStatuses->isOpenKey($status);
        }
        return $ticket->isOpen();
    }

    private function syncClosedAtForStatus(Ticket $ticket, string $status): void
    {
        $isClosed = $this->ticketStatuses !== null
            ? $this->ticketStatuses->isClosedKey($status)
            : in_array(strtolower(trim($status)), ['done', 'closed', 'resolved'], true);
        if ($isClosed) {
            // Preserve the original close time when re-saving an already-closed ticket.
            if ($ticket->getClosedAt() === null) {
                $ticket->setClosedAt(new \DateTime());
            }
            return;
        }

        $ticket->setClosedAt(null);
    }

    private function resolveStatusForWrite(string $requested, string $currentStatus): string
    {
        if ($this->ticketStatuses !== null) {
            $status = $this->ticketStatuses->resolveWriteKey($requested, false);
            if (!$this->ticketStatuses->canTransition($currentStatus, $status)) {
                throw new IllegalStatusTransitionException((string) $currentStatus, $status);
            }
            return $status;
        }
        $status = $requested;
        if (!in_array($status, Ticket::getStatuses(), true)) {
            throw new \Exception('Invalid status');
        }
        if (!Ticket::canTransition($currentStatus, $status)) {
            throw new IllegalStatusTransitionException((string) $currentStatus, $status);
        }
        return $status;
    }

    /**
     * Persist dirty fields only when the row is still unmerged (lost-update safe vs merge).
     *
     * @throws \Exception
     */
    /**
     * `co_assignees` form field: CSV of uids, or null when absent (absent =
     * leave the set untouched; present-but-empty = clear the set).
     *
     * @param array<string, mixed> $data
     * @return list<string>|null
     */
    private function parseCoAssigneesCsv(array $data): ?array
    {
        if (!array_key_exists('co_assignees', $data)) {
            return null;
        }
        $raw = $data['co_assignees'];
        if (is_array($raw)) {
            $parts = $raw;
        } else {
            $parts = explode(',', (string)$raw);
        }
        $out = [];
        foreach ($parts as $part) {
            $uid = trim((string)$part);
            if ($uid !== '' && !in_array($uid, $out, true)) {
                $out[] = $uid;
            }
        }
        return $out;
    }

    private function persistUnmergedOrFail(Ticket $ticket, string $genericFailureMessage): Ticket
    {
        try {
            if (!$this->ticketMapper->updateIfUnmerged($ticket)) {
                throw new \Exception('Cannot modify a ticket that has been merged into another ticket');
            }
            return $ticket;
        } catch (\Exception $e) {
            if ($e->getMessage() === 'Cannot modify a ticket that has been merged into another ticket') {
                throw $e;
            }
            throw new \Exception($genericFailureMessage, 0, $e);
        }
    }

    /**
     * Reject field mutations on tickets that were merged away.
     * Interactive comments/attachments must target the survivor after authz;
     * inbound email may follow the chain via getActiveTicket() / addCommentFromEmail().
     */
    private function assertTicketNotMerged(Ticket $ticket): void
    {
        if ($ticket->getMergedIntoId() !== null) {
            throw new \Exception('Cannot modify a ticket that has been merged into another ticket');
        }
    }

    /**
     * Walk merged_into_id until the surviving ticket. Detects cycles.
     *
     * Controllers must authorize the returned ticket before mutating it.
     *
     * @throws \OCP\AppFramework\Db\DoesNotExistException
     * @throws \Exception
     */
    public function getActiveTicket(int $ticketId): Ticket
    {
        $ticket = $this->ticketMapper->find($ticketId);
        $seen = [];
        while ($ticket->getMergedIntoId() !== null) {
            $id = (int) $ticket->getId();
            if (isset($seen[$id])) {
                $this->logger->error('Ticket merge cycle detected', ['ticket_id' => $id]);
                throw new \Exception('Ticket merge cycle detected');
            }
            $seen[$id] = true;
            $ticket = $this->ticketMapper->find((int) $ticket->getMergedIntoId());
        }

        return $ticket;
    }

    /**
     * Delete merge shells whose merged_into_id points at a missing ticket.
     *
     * @return int Number of dangling shells removed
     */
    public function cleanupDanglingMergeShells(int $limit = 100): int
    {
        $ids = $this->ticketMapper->findDanglingMergeShellIds($limit);
        $removed = 0;
        foreach ($ids as $shellId) {
            try {
                $this->deleteTicket($shellId);
                $removed++;
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to purge dangling merge shell', [
                    'ticket_id' => $shellId,
                    'exception' => $e,
                ]);
            }
        }

        return $removed;
    }
}
