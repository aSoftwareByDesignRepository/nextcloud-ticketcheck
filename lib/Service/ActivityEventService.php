<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\AppInfo\Application;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketAssigneeMapper;
use OCA\Ticketcheck\Db\TicketWatcherMapper;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class ActivityEventService
{
    /** Upper bound on activity rows per logical event (assignee and staff first). */
    private const MAX_ACTIVITY_RECIPIENTS = 50;

    public function __construct(
        private IManager $activityManager,
        private IURLGenerator $urlGenerator,
        private LoggerInterface $logger,
        private TicketWatcherMapper $watcherMapper,
        private IGroupManager $groupManager,
        private IUserManager $userManager,
        private IAppManager $appManager,
        private ?TicketAssigneeMapper $assigneeMapper = null,
        private ?EffectiveProjectRoleResolver $roleResolver = null,
    ) {
    }

    /**
     * Project-scoped audit event for group-link mutations (link/unlink/
     * role change). Object type 'project'; recipients are the actor plus
     * the project's effective Admins (bounded by MAX_ACTIVITY_RECIPIENTS).
     *
     * @param array<string, string> $extra
     */
    public function logProjectGroupEvent(string $actorUserId, int $projectId, string $projectName, string $subject, array $extra = []): void
    {
        if (!$this->appManager->isInstalled('activity')) {
            return;
        }

        try {
            $params = array_merge([
                'project_id' => (string)$projectId,
                'project_name' => $projectName,
            ], $extra);

            $link = $this->urlGenerator->linkToRouteAbsolute('ticketcheck.project.show', ['id' => $projectId]);
            $recipients = $this->resolveProjectEventRecipients($projectId, $actorUserId);

            foreach ($recipients as $affectedUserId) {
                try {
                    $event = $this->activityManager->generateEvent();
                    $event->setApp(Application::APP_ID)
                        ->setType(Application::APP_ID)
                        ->setAuthor($actorUserId)
                        ->setAffectedUser($affectedUserId)
                        ->setObject('project', $projectId, $projectName)
                        ->setLink($link)
                        ->setSubject($subject, $params)
                        ->setGenerateNotification(false);

                    $this->activityManager->publish($event);
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to publish project activity for one recipient', [
                        'subject' => $subject,
                        'project_id' => $projectId,
                        'affected_user' => $affectedUserId,
                        'exception' => $e,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to prepare project activity event', [
                'subject' => $subject,
                'project_id' => $projectId,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Actor first, then effective project Admins — the people able to
     * undo the change. Customers excluded (staff surface only).
     *
     * @return list<string>
     */
    private function resolveProjectEventRecipients(int $projectId, string $actorUserId): array
    {
        $uids = [];
        $append = static function (string $id) use (&$uids): void {
            if ($id !== '' && !in_array($id, $uids, true)) {
                $uids[] = $id;
            }
        };
        $append($actorUserId);

        if ($this->roleResolver !== null) {
            try {
                foreach ($this->roleResolver->getEffectiveMembers($projectId) as $member) {
                    if (($member['role'] ?? '') === 'Admin') {
                        $append((string)$member['user_id']);
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Project activity: effective-admin resolution failed', [
                    'project_id' => $projectId,
                    'exception' => $e,
                ]);
            }
        }

        $uids = $this->filterExistingLocalUsers($uids);
        $uids = array_values(array_filter(
            $uids,
            fn (string $id): bool => !$this->groupManager->isInGroup($id, PermissionService::GROUP_HELPDESK_CUSTOMERS)
        ));

        if (count($uids) > self::MAX_ACTIVITY_RECIPIENTS) {
            $uids = array_slice($uids, 0, self::MAX_ACTIVITY_RECIPIENTS);
        }
        return $uids;
    }

    public function logTicketCreated(string $actorUserId, Ticket $ticket): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_created', [], false);
    }

    public function logTicketUpdated(string $actorUserId, Ticket $ticket): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_updated', [], false);
    }

    public function logTicketStatusChanged(string $actorUserId, Ticket $ticket, string $oldStatus, string $newStatus): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_status_changed', [
            'old_status' => Ticket::normalizeStatus($oldStatus) ?? $oldStatus,
            'new_status' => Ticket::normalizeStatus($newStatus) ?? $newStatus,
        ], false);
    }

    public function logTicketAssigned(string $actorUserId, Ticket $ticket, ?string $assignedTo): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_assigned', [
            'assigned_to' => $assignedTo ?? '',
        ], false);
    }

    public function logTicketCommentAdded(string $actorUserId, Ticket $ticket, bool $isInternal): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_comment_added', [
            'is_internal' => $isInternal ? '1' : '0',
        ], $isInternal);
    }

    /**
     * Comment lifecycle audit events (comment-management spec MH-A09).
     * $internalStaffOnly mirrors the comment's own visibility so internal
     * notes never leak their lifecycle to non-staff recipients.
     *
     * @param array<string, string|int> $extra
     */
    public function logTicketCommentEdited(string $actorUserId, Ticket $ticket, array $extra, bool $internalStaffOnly): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_comment_edited', $extra, $internalStaffOnly);
    }

    /**
     * @param array<string, string|int> $extra
     */
    public function logTicketCommentDeleted(string $actorUserId, Ticket $ticket, array $extra, bool $internalStaffOnly): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_comment_deleted', $extra, $internalStaffOnly);
    }

    /**
     * @param array<string, string|int> $extra
     */
    public function logTicketCommentPurged(string $actorUserId, Ticket $ticket, array $extra, bool $internalStaffOnly): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_comment_purged', $extra, $internalStaffOnly);
    }

    /**
     * Selective-move audit event — emitted once per side (source gets
     * direction=out, target direction=in) with counts + counterpart id.
     *
     * @param array<string, string|int> $extra
     */
    public function logTicketCommentMoved(string $actorUserId, Ticket $ticket, array $extra, bool $internalStaffOnly): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_comment_moved', $extra, $internalStaffOnly);
    }

    /**
     * @param array<string, string> $extra
     */
    /**
     * Resource set changed on a ticket — internal-staff channel only:
     * resource names are internal inventory (spec NN-01), never routed to
     * guest recipients.
     *
     * @param list<string> $added
     * @param list<string> $removed
     */
    public function logTicketResourcesChanged(string $actorUserId, Ticket $ticket, array $added, array $removed): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_resources_changed', [
            'added' => $added,
            'removed' => $removed,
        ], true);
    }

    public function logCoAssigneeAdded(string $actorUserId, Ticket $ticket, string $userId): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_co_assignee_added', [
            'co_assignee' => $userId,
        ], false);
    }

    public function logCoAssigneeRemoved(string $actorUserId, Ticket $ticket, string $userId): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_co_assignee_removed', [
            'co_assignee' => $userId,
        ], false);
    }

    public function logTeamAssigned(string $actorUserId, Ticket $ticket, string $groupId): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_team_assigned', [
            'team_group' => $groupId,
        ], false);
    }

    public function logTeamClaimed(string $actorUserId, Ticket $ticket): void
    {
        $this->publish($actorUserId, $ticket, 'ticket_team_claimed', [], false);
    }

    /**
     * @param array<string,mixed> $extra
     */
    private function publish(string $actorUserId, Ticket $ticket, string $subject, array $extra, bool $internalStaffOnly): void
    {
        if (!$this->appManager->isInstalled('activity')) {
            return;
        }

        try {
            $params = array_merge([
                'ticket_id' => (string)$ticket->getId(),
                'ticket_number' => $ticket->getTicketNumber(),
                'ticket_title' => $ticket->getTitle(),
                'ticket_status' => $ticket->getStatus(),
                'ticket_priority' => $ticket->getPriority(),
            ], $extra);

            $link = $this->urlGenerator->linkToRouteAbsolute('ticketcheck.ticket.show', ['id' => $ticket->getId()]);
            $recipients = $this->resolveRecipientUserIds($ticket, $actorUserId, $internalStaffOnly);

            foreach ($recipients as $affectedUserId) {
                try {
                    $event = $this->activityManager->generateEvent();
                    $event->setApp(Application::APP_ID)
                        ->setType(Application::APP_ID)
                        ->setAuthor($actorUserId)
                        ->setAffectedUser($affectedUserId)
                        ->setObject('ticket', $ticket->getId(), $ticket->getTicketNumber())
                        ->setLink($link)
                        ->setSubject($subject, $params)
                        ->setGenerateNotification(false);

                    $this->activityManager->publish($event);
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to publish ticket activity for one recipient', [
                        'subject' => $subject,
                        'ticket_id' => $ticket->getId(),
                        'affected_user' => $affectedUserId,
                        'exception' => $e,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to prepare ticket activity event', [
                'subject' => $subject,
                'ticket_id' => $ticket->getId(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function resolveRecipientUserIds(Ticket $ticket, string $actorUserId, bool $internalStaffOnly): array
    {
        $uids = $this->buildOrderedRecipientCandidates($ticket, $actorUserId);
        $uids = $this->filterExistingLocalUsers($uids);

        // Guests never receive in-app Activity (staff deep links / internal metadata).
        $uids = array_values(array_filter(
            $uids,
            fn (string $id): bool => !$this->groupManager->isInGroup($id, PermissionService::GROUP_HELPDESK_CUSTOMERS)
        ));

        if ($internalStaffOnly) {
            $uids = array_values(array_filter($uids, fn (string $id): bool => $this->isStaffOrInstanceAdmin($id)));
        }

        if ($uids === []) {
            if ($actorUserId !== ''
                && $this->userManager->get($actorUserId) !== null
                && !$this->groupManager->isInGroup($actorUserId, PermissionService::GROUP_HELPDESK_CUSTOMERS)
            ) {
                if (!$internalStaffOnly || $this->isStaffOrInstanceAdmin($actorUserId)) {
                    $uids = [$actorUserId];
                }
            }
        }

        if (count($uids) > self::MAX_ACTIVITY_RECIPIENTS) {
            $beforeCap = count($uids);
            $uids = array_slice($uids, 0, self::MAX_ACTIVITY_RECIPIENTS);
            $this->logger->info('Ticket activity recipient list truncated', [
                'ticket_id' => $ticket->getId(),
                'original_count' => $beforeCap,
                'cap' => self::MAX_ACTIVITY_RECIPIENTS,
            ]);
        }

        return $uids;
    }

    /**
     * Priority: assignee → actor → non-guest reporter → watchers (stable order for caps).
     *
     * @return list<string>
     */
    private function buildOrderedRecipientCandidates(Ticket $ticket, string $actorUserId): array
    {
        $ordered = [];
        $append = static function (string $id) use (&$ordered): void {
            if ($id === '') {
                return;
            }
            if (!in_array($id, $ordered, true)) {
                $ordered[] = $id;
            }
        };

        $assigned = $ticket->getAssignedTo();
        if (is_string($assigned) && $assigned !== '') {
            $append($assigned);
        }

        // Co-assignees (EC-21): after primary, before watchers — they are
        // accountable too, so they rank ahead of passive CC recipients.
        if ($this->assigneeMapper !== null) {
            try {
                $coAssignees = $this->assigneeMapper->getUserIdsByTicketId($ticket->getId());
            } catch (\Throwable) {
                $coAssignees = [];
            }
            sort($coAssignees, SORT_STRING);
            foreach ($coAssignees as $coAssigneeId) {
                $append($coAssigneeId);
            }
        }

        $append($actorUserId);

        $createdBy = $ticket->getCreatedBy();
        if ($createdBy !== '' && !$this->groupManager->isInGroup($createdBy, PermissionService::GROUP_HELPDESK_CUSTOMERS)) {
            $append($createdBy);
        }

        $watchers = $this->watcherMapper->getUserIdsByTicketId($ticket->getId());
        sort($watchers, SORT_STRING);
        foreach ($watchers as $watcherId) {
            $append($watcherId);
        }

        return $ordered;
    }

    /**
     * @param list<string> $uids
     * @return list<string>
     */
    private function filterExistingLocalUsers(array $uids): array
    {
        $out = [];
        foreach ($uids as $uid) {
            if ($this->userManager->get($uid) !== null) {
                $out[] = $uid;
            }
        }
        return array_values(array_unique($out));
    }

    private function isStaffOrInstanceAdmin(string $userId): bool
    {
        // Guest membership wins: dual-role guest∩agent must not receive internal-note activity.
        if ($this->groupManager->isInGroup($userId, PermissionService::GROUP_HELPDESK_CUSTOMERS)) {
            return false;
        }

        return $this->groupManager->isInGroup($userId, PermissionService::GROUP_HELPDESK_AGENTS)
            || $this->groupManager->isInGroup($userId, PermissionService::GROUP_HELPDESK_ADMINS)
            || $this->groupManager->isAdmin($userId);
    }
}
