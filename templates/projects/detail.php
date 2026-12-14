<?php

/**
 * Project detail — overview, recent tickets, team, guest access
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

use OCA\Ticketcheck\Service\IconCatalog;

$_['isGuest'] = false;
$_['isAdmin'] = $_['isAdmin'] ?? false;

$project = $_['project'];
$customer = $_['customer'];
$members = $_['members'];
$groupLinks = is_array($_['groupLinks'] ?? null) ? $_['groupLinks'] : [];
$groupOnlyMembers = is_array($_['groupOnlyMembers'] ?? null) ? $_['groupOnlyMembers'] : [];
$memberGroupVia = is_array($_['memberGroupVia'] ?? null) ? $_['memberGroupVia'] : [];
$requesterIntakeMode = (string)($_['requesterIntakeMode'] ?? 'closed');
if (!in_array($requesterIntakeMode, ['closed', 'all', 'groups'], true)) {
    $requesterIntakeMode = 'closed';
}
$requesterIntakeLinks = is_array($_['requesterIntakeLinks'] ?? null) ? $_['requesterIntakeLinks'] : [];
$requestTemplates = is_array($_['requestTemplates'] ?? null) ? $_['requestTemplates'] : [];
$requestTemplateCategories = is_array($_['requestTemplateCategories'] ?? null) ? $_['requestTemplateCategories'] : [];
$requestTemplatePriorities = is_array($_['requestTemplatePriorities'] ?? null) ? $_['requestTemplatePriorities'] : [];
$requestTemplatesEmpty = $requestTemplates === [];
$requesterAccessGloballyEnabled = !empty($_['requesterAccessGloballyEnabled']);
$requesterIntakeEmpty = $requesterIntakeLinks === [];
$requesterIntakeAllMissing = !$requesterIntakeEmpty;
foreach ($requesterIntakeLinks as $intakeLink) {
    if (empty($intakeLink['missing'])) {
        $requesterIntakeAllMissing = false;
        break;
    }
}
$availableUsers = $_['availableUsers'];
$analytics = $_['projectAnalytics'] ?? null;
$recentTickets = is_array($_['recentTickets'] ?? null) ? $_['recentTickets'] : [];

/** @var \OCP\IL10N $l */
$l = $_['l'];
/** @var \OCA\Ticketcheck\Service\LocaleFormatService|null $localeFormat */
$localeFormat = $_['localeFormat'] ?? null;
$formatDate = static function (?string $iso) use ($localeFormat, $l): string {
    if ($iso === null || $iso === '') {
        return '';
    }
    if ($localeFormat !== null) {
        return $localeFormat->formatDate($iso, 'medium', $l);
    }
    return $iso;
};

$pid = (int)($project['id'] ?? 0);
$projTicketsUrl = $_['urlGenerator']->linkToRoute('ticketcheck.ticket.index', ['project_id' => $pid]);
$isProjectInactive = isset($project['active']) && (int)$project['active'] === 0;
$customerIdForLink = is_array($customer) ? (int)($customer['id'] ?? 0) : 0;
$customerDetailHref = ($customerIdForLink > 0 && !empty($_['isAdmin']))
    ? $_['urlGenerator']->linkToRoute('ticketcheck.customer.show', ['id' => $customerIdForLink])
    : '';

?>

<?php include __DIR__ . '/../common/page-start.php'; ?>

            <span id="tc-project-detail-context" hidden data-project-id="<?php p((string)$pid); ?>"></span>

            <?php if ($analytics): ?>
            <section class="tc-section" aria-labelledby="project-analytics-heading">
                <h2 id="project-analytics-heading" class="tc-section__title"><?php p($l->t('performance_analytics')); ?></h2>
                <p class="tc-section__lead"><?php p($l->t('project_detail_analytics_lead')); ?></p>
                <div class="helpdesk-grid helpdesk-grid--4">
                    <a href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.ticket.index', ['project_id' => $project['id']])); ?>"
                        class="helpdesk-metric-card helpdesk-metric-card--clickable">
                        <div class="helpdesk-metric-card__value"><?php p($analytics['total_tickets']); ?></div>
                        <div class="helpdesk-metric-card__label"><?php p($l->t('total_tickets')); ?></div>
                        <div class="helpdesk-metric-card__subtitle"><?php p($l->t('all_time')); ?></div>
                    </a>
                    <a href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.ticket.index', ['project_id' => $project['id'], 'status' => 'open'])); ?>"
                        class="helpdesk-metric-card helpdesk-metric-card--clickable helpdesk-metric-card--warning">
                        <div class="helpdesk-metric-card__value"><?php p($analytics['open_tickets']); ?></div>
                        <div class="helpdesk-metric-card__label"><?php p($l->t('open_tickets')); ?></div>
                        <div class="helpdesk-metric-card__subtitle"><?php p($l->t('currently_active')); ?></div>
                    </a>
                    <?php
                    $resolutionMetricCardClass = 'helpdesk-metric-card--success';
                    include __DIR__ . '/../common/resolution-metric-card.php';
                    ?>
                    <div class="helpdesk-metric-card">
                        <div class="helpdesk-metric-card__value"><?php p(is_array($members) ? count($members) : 0); ?></div>
                        <div class="helpdesk-metric-card__label"><?php p($l->t('team_members')); ?></div>
                        <div class="helpdesk-metric-card__subtitle"><?php p($l->t('active_agents')); ?></div>
                    </div>
                </div>
            </section>
            <?php endif; ?>

            <section class="tc-section" aria-labelledby="project-overview-heading">
                <div class="tc-project-detail__section-head">
                    <div>
                        <h2 id="project-overview-heading" class="tc-section__title"><?php p($l->t('project_information')); ?></h2>
                        <p class="tc-section__lead"><?php p($l->t('project_detail_overview_lead')); ?></p>
                    </div>
                    <div class="tc-project-detail__section-actions" role="toolbar" aria-label="<?php p($l->t('project_actions_toolbar')); ?>">
                        <?php if (!empty($_['canManage'])): ?>
                            <a href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.project.edit', ['id' => $project['id']])); ?>"
                                class="helpdesk-btn helpdesk-btn--secondary"><?php p($l->t('edit')); ?></a>
                            <button type="button"
                                data-delete-project-id="<?php p($project['id']); ?>"
                                class="helpdesk-btn helpdesk-btn--danger"
                                aria-label="<?php p($l->t('delete_project')); ?>"><?php p($l->t('delete')); ?></button>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="helpdesk-card">
                    <div class="helpdesk-card__body">
                        <?php if (!empty($project['description'])): ?>
                            <div class="helpdesk-project-detail-description-block">
                                <div class="helpdesk-label"><?php p($l->t('description')); ?></div>
                                <div class="helpdesk-value"><?php p($project['description']); ?></div>
                            </div>
                        <?php endif; ?>
                        <div class="helpdesk-grid helpdesk-grid--2">
                            <div>
                                <div class="helpdesk-label"><?php p($l->t('Customer')); ?></div>
                                <div class="helpdesk-value">
                                    <?php if (is_array($customer) && ($customer['name'] ?? '') !== ''): ?>
                                        <?php if ($customerDetailHref !== ''): ?>
                                            <a class="tc-link" href="<?php p($customerDetailHref); ?>"><?php p($customer['name']); ?></a>
                                        <?php else: ?>
                                            <?php p($customer['name']); ?>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="helpdesk-text-muted"><?php p($l->t('no_customer_assigned')); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div>
                                <div class="helpdesk-label"><?php p($l->t('project_detail_workflow_column')); ?></div>
                                <div class="helpdesk-value helpdesk-project-detail-status-row">
                                    <span class="helpdesk-badge helpdesk-badge--<?php p(str_replace('_', '-', (string)($project['status'] ?? 'active'))); ?>">
                                        <?php p($l->t('status_' . ($project['status'] ?? 'active'))); ?>
                                    </span>
                                    <?php if ($isProjectInactive): ?>
                                        <span class="helpdesk-badge helpdesk-badge--inactive" aria-label="<?php p($l->t('project_inactive')); ?>"><?php p($l->t('inactive_status')); ?></span>
                                    <?php else: ?>
                                        <span class="helpdesk-badge helpdesk-badge--success" aria-label="<?php p($l->t('active_status')); ?>"><?php p($l->t('active_status')); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if (!empty($project['start_date'])): ?>
                                <div>
                                    <div class="helpdesk-label"><?php p($l->t('start_date')); ?></div>
                                    <div class="helpdesk-value"><?php p($formatDate($project['start_date'] ?? '')); ?></div>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($project['end_date'])): ?>
                                <div>
                                    <div class="helpdesk-label"><?php p($l->t('end_date')); ?></div>
                                    <div class="helpdesk-value"><?php p($formatDate($project['end_date'] ?? '')); ?></div>
                                </div>
                            <?php endif; ?>
                            <div>
                                <div class="helpdesk-label"><?php p($l->t('created_label')); ?></div>
                                <div class="helpdesk-value"><?php p($formatDate($project['created_at'] ?? '')); ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="tc-section" aria-labelledby="project-tickets-heading">
                <div class="tc-project-detail__section-head">
                    <div>
                        <h2 id="project-tickets-heading" class="tc-section__title"><?php p($l->t('recent_tickets')); ?></h2>
                        <p class="tc-section__lead"><?php p($l->t('project_detail_tickets_lead')); ?></p>
                    </div>
                    <div class="tc-project-detail__section-actions">
                        <a href="<?php p($projTicketsUrl); ?>" class="helpdesk-btn helpdesk-btn--primary"><?php p($l->t('view_all_tickets')); ?></a>
                    </div>
                </div>
                <?php if ($recentTickets === []): ?>
                    <div class="helpdesk-empty helpdesk-card helpdesk-card--static" role="region" aria-labelledby="project-tickets-empty-title">
                        <h3 id="project-tickets-empty-title" class="helpdesk-empty__title"><?php p($l->t('project_detail_no_recent_tickets')); ?></h3>
                        <p class="helpdesk-empty__text"><?php p($l->t('project_detail_no_recent_tickets_hint')); ?></p>
                        <div class="helpdesk-empty__actions">
                            <?php if (!array_key_exists('canCreateTicket', $_) || !empty($_['canCreateTicket'])): ?>
                            <a href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.ticket.create')); ?>" class="helpdesk-btn helpdesk-btn--primary"><?php p($l->t('create_ticket')); ?></a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="tc-project-detail-tickets">
                        <div class="tc-table-wrap">
                            <table class="helpdesk-table tc-table tc-project-detail-tickets-table"><!-- tablecards:ok — mobile mirror: tc-list-cards sibling below -->
                                <caption class="tc-sr-only"><?php p($l->t('recent_tickets')); ?></caption>
                                <thead>
                                    <tr>
                                        <th scope="col"><?php p($l->t('title')); ?></th>
                                        <th scope="col"><?php p($l->t('status')); ?></th>
                                        <th scope="col"><?php p($l->t('priority')); ?></th>
                                        <th scope="col"><?php p($l->t('created')); ?></th>
                                        <th scope="col"><?php p($l->t('actions')); ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($recentTickets as $ticket): ?>
                                        <?php
                                        $tid = $ticket->getId();
                                        $st = $ticket->getStatus();
                                        $statusCss = $st === 'working' ? 'in-progress' : str_replace('_', '-', $st);
                                        $statusL10nKey = $st === 'working' ? 'in_progress' : $st;
                                        $createdAt = $ticket->getCreatedAt();
                                        $createdLabel = $localeFormat !== null
                                            ? $localeFormat->formatDate($createdAt->format('Y-m-d'), 'medium', $l)
                                            : $createdAt->format('Y-m-d');
                                        $showTicketHref = $_['urlGenerator']->linkToRoute('ticketcheck.ticket.show', ['id' => $tid]);
                                        ?>
                                        <tr class="tc-project-detail-ticket-row" data-project-detail-ticket-row="<?php p((string)$tid); ?>">
                                            <th scope="row" class="tc-project-detail-tickets-table__title">
                                                <a class="tc-link" href="<?php p($showTicketHref); ?>"><?php p($ticket->getTitle()); ?></a>
                                                <span class="tc-project-detail-tickets-table__num" aria-hidden="true">#<?php p($ticket->getTicketNumber()); ?></span>
                                            </th>
                                            <td>
                                                <span class="helpdesk-badge helpdesk-badge--<?php p($statusCss); ?>"
                                                    aria-label="<?php p($l->t('status') . ': ' . $l->t('status_' . $statusL10nKey)); ?>">
                                                    <?php p($l->t('status_' . $statusL10nKey)); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <span class="helpdesk-badge helpdesk-badge--priority-<?php p($ticket->getPriority()); ?>"
                                                    aria-label="<?php p($l->t('priority') . ': ' . $l->t('priority_' . $ticket->getPriority())); ?>">
                                                    <?php p($l->t('priority_' . $ticket->getPriority())); ?>
                                                </span>
                                            </td>
                                            <td><?php p($createdLabel); ?></td>
                                            <td>
                                                <a href="<?php p($showTicketHref); ?>" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm"><?php p($l->t('view')); ?></a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <ul class="tc-list-cards tc-project-detail-ticket-cards" aria-label="<?php p($l->t('recent_tickets')); ?>">
                            <?php foreach ($recentTickets as $ticket): ?>
                                <?php
                                $tid = $ticket->getId();
                                $st = $ticket->getStatus();
                                $statusCss = $st === 'working' ? 'in-progress' : str_replace('_', '-', $st);
                                $statusL10nKey = $st === 'working' ? 'in_progress' : $st;
                                $createdAt = $ticket->getCreatedAt();
                                $createdLabel = $localeFormat !== null
                                    ? $localeFormat->formatDate($createdAt->format('Y-m-d'), 'medium', $l)
                                    : $createdAt->format('Y-m-d');
                                $showTicketHref = $_['urlGenerator']->linkToRoute('ticketcheck.ticket.show', ['id' => $tid]);
                                $viewLabel = $l->t('view_ticket_details');
                                ?>
                                <li class="tc-card helpdesk-card tc-project-detail-ticket-card tc-project-detail-ticket-card--clickable" data-project-detail-ticket-row="<?php p((string)$tid); ?>">
                                    <a class="tc-project-detail-ticket-card__hit" href="<?php p($showTicketHref); ?>" aria-label="<?php p($viewLabel . ': ' . $ticket->getTitle()); ?>">
                                        <span class="tc-project-detail-ticket-card__body">
                                            <span class="tc-project-detail-ticket-card__title"><?php p($ticket->getTitle()); ?></span>
                                            <span class="helpdesk-text-muted tc-project-detail-ticket-card__num">#<?php p($ticket->getTicketNumber()); ?></span>
                                            <span class="tc-project-detail-ticket-card__badges">
                                                <span class="helpdesk-badge helpdesk-badge--<?php p($statusCss); ?>"><?php p($l->t('status_' . $statusL10nKey)); ?></span>
                                                <span class="helpdesk-badge helpdesk-badge--priority-<?php p($ticket->getPriority()); ?>"><?php p($l->t('priority_' . $ticket->getPriority())); ?></span>
                                            </span>
                                            <span class="helpdesk-text-muted tc-project-detail-ticket-card__meta"><?php p($l->t('created')); ?>: <?php p($createdLabel); ?></span>
                                        </span>
                                        <span class="tc-project-detail-ticket-card__actions" aria-hidden="true">
                                            <span class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm helpdesk-btn--icon tc-project-detail-ticket-card__eye">
                                                <?php print_unescaped(IconCatalog::render('eye')); ?>
                                            </span>
                                        </span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </section>

            <section class="tc-section" aria-labelledby="project-members-heading">
                <h2 id="project-members-heading" class="tc-section__title"><?php p($l->t('team_members')); ?></h2>
                <p class="tc-section__lead"><?php p($l->t('project_detail_members_lead')); ?></p>
                <div class="helpdesk-alert helpdesk-alert--info" role="status" aria-live="polite">
                    <div class="helpdesk-alert__content">
                        <p class="helpdesk-alert__title"><?php p($l->t('team_role_access_sync_title')); ?></p>
                        <p class="helpdesk-alert__text"><?php p($l->t('team_role_access_sync_text')); ?></p>
                    </div>
                </div>

                <div class="tc-project-detail-team helpdesk-mb-md">
                    <div class="helpdesk-card tc-project-detail-team__members" aria-labelledby="project-members-list-title">
                        <div class="helpdesk-card__header">
                            <h3 id="project-members-list-title" class="helpdesk-card__title helpdesk-project-detail-card-title"><?php p($l->t('team_members')); ?></h3>
                            <span id="project-members-count" class="helpdesk-text-muted tc-project-detail-members-count">
                                <?php
                                $directCount = is_array($members) ? count($members) : 0;
                                $groupOnlyCount = is_array($groupOnlyMembers) ? count($groupOnlyMembers) : 0;
                                if ($groupOnlyCount > 0) {
                                    p(strtr($l->t('members_count_direct_via'), ['{direct}' => $directCount, '{via}' => $groupOnlyCount]));
                                } else {
                                    p($directCount);
                                }
                                ?>
                            </span>
                        </div>
                        <div class="helpdesk-card__body">
                            <?php if (empty($members) && empty($groupOnlyMembers)): ?>
                                <div class="helpdesk-empty">
                                    <div class="helpdesk-empty__icon" aria-hidden="true">
                                        <?php print_unescaped(IconCatalog::render('users')); ?>
                                    </div>
                                    <h3 class="helpdesk-empty__title"><?php p($l->t('no_team_members_yet')); ?></h3>
                                    <p class="helpdesk-empty__text"><?php p($l->t('add_team_members_to_assign_tickets')); ?></p>
                                </div>
                            <?php else: ?>
                                <ul class="tc-project-detail-members-list">
                                    <?php foreach ($members as $member): ?>
                                        <?php $memberRole = $member['role'] ?? 'Support User'; ?>
                                        <li class="helpdesk-member-card helpdesk-project-detail-member-card tc-project-detail-member-card--full">
                                            <div class="helpdesk-member-card__info">
                                                <div class="helpdesk-member-avatar" aria-hidden="true"><?php p(strtoupper(substr((string)($member['user_name'] ?? '?'), 0, 1))); ?></div>
                                                <div class="helpdesk-member-text">
                                                    <div class="helpdesk-member-topline">
                                                        <span class="helpdesk-member-name"><?php p($member['user_name']); ?></span>
                                                        <?php if (!empty($_['canManage'])): ?>
                                                            <button type="button" class="helpdesk-badge helpdesk-project-detail-role-badge" data-role-badge data-user-id="<?php p($member['user_id']); ?>" aria-haspopup="menu" aria-expanded="false" aria-label="<?php p($l->t('change_member_role')); ?>">
                                                                <?php p($memberRole); ?>
                                                            </button>
                                                        <?php else: ?>
                                                            <span class="helpdesk-badge"><?php p($memberRole); ?></span>
                                                        <?php endif; ?>
                                                        <?php
                                                        $viaNames = $memberGroupVia[(string)($member['user_id'] ?? '')] ?? [];
                                                        if (is_array($viaNames) && $viaNames !== []): ?>
                                                            <span class="tc-badge tc-badge--muted tc-member-via-badge" data-via-badge data-user-id="<?php p($member['user_id']); ?>"
                                                                title="<?php p($l->t('member_via_groups_title')); ?>">
                                                                <?php p(strtr($l->t('via_group'), ['{group}' => implode(', ', $viaNames)])); ?>
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <?php if (!empty($member['user_email'])): ?>
                                                        <div class="helpdesk-member-email"><?php p($member['user_email']); ?></div>
                                                    <?php endif; ?>
                                                </div>
                                                <?php if (!empty($_['canManage'])): ?>
                                                    <div class="helpdesk-popover helpdesk-hidden" data-role-popover data-user-id="<?php p($member['user_id']); ?>" role="menu">
                                                        <button type="button" class="helpdesk-popover__item" data-role-option value="Support User" role="menuitem"><?php p($l->t('support_user')); ?></button>
                                                        <button type="button" class="helpdesk-popover__item" data-role-option value="Agent" role="menuitem"><?php p($l->t('agent')); ?></button>
                                                        <button type="button" class="helpdesk-popover__item" data-role-option value="Admin" role="menuitem"><?php p($l->t('admin')); ?></button>
                                                        <div class="helpdesk-popover__divider"></div>
                                                        <div class="helpdesk-text-muted helpdesk-project-detail-role-help"><?php p($l->t('role_descriptions_short')); ?></div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            <?php if (!empty($_['canManage']) && !empty($member['can_remove'])): ?>
                                                <div class="helpdesk-member-actions">
                                                    <button type="button" class="helpdesk-btn helpdesk-btn--sm helpdesk-btn--danger helpdesk-btn--icon remove-member-btn"
                                                        data-project-id="<?php p($project['id']); ?>" data-user-id="<?php p($member['user_id']); ?>"
                                                        aria-label="<?php p($l->t('remove_member')); ?>">
                                                        <?php print_unescaped(IconCatalog::render('x')); ?>
                                                    </button>
                                                </div>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                    <?php foreach ($groupOnlyMembers as $groupMember): ?>
                                        <?php
                                        $gmRole = (string)($groupMember['role'] ?? 'Support User');
                                        $gmUid = (string)($groupMember['user_id'] ?? '');
                                        $gmVia = is_array($groupMember['via_group_names'] ?? null) ? $groupMember['via_group_names'] : [];
                                        ?>
                                        <li class="helpdesk-member-card helpdesk-project-detail-member-card tc-project-detail-member-card--full tc-project-detail-member-card--group" data-group-member data-user-id="<?php p($gmUid); ?>">
                                            <div class="helpdesk-member-card__info">
                                                <div class="helpdesk-member-avatar" aria-hidden="true"><?php p(strtoupper(substr((string)($groupMember['user_name'] ?? '?'), 0, 1))); ?></div>
                                                <div class="helpdesk-member-text">
                                                    <div class="helpdesk-member-topline">
                                                        <span class="helpdesk-member-name"><?php p($groupMember['user_name'] ?? $gmUid); ?></span>
                                                        <span class="helpdesk-badge"><?php p($gmRole); ?></span>
                                                        <span class="tc-badge tc-badge--muted tc-member-via-badge"
                                                            title="<?php p($l->t('member_via_groups_title')); ?>">
                                                            <?php p(strtr($l->t('via_group'), ['{group}' => implode(', ', $gmVia)])); ?>
                                                        </span>
                                                    </div>
                                                    <?php if (!empty($groupMember['user_email'])): ?>
                                                        <div class="helpdesk-member-email"><?php p($groupMember['user_email']); ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <?php if (!empty($_['canManage'])): ?>
                                                <div class="helpdesk-member-actions">
                                                    <button type="button" class="helpdesk-btn helpdesk-btn--sm helpdesk-btn--danger helpdesk-btn--icon"
                                                        disabled aria-disabled="true"
                                                        title="<?php p($l->t('remove_disabled_group_member')); ?>"
                                                        aria-label="<?php p($l->t('remove_disabled_group_member')); ?>">
                                                        <?php print_unescaped(IconCatalog::render('x')); ?>
                                                    </button>
                                                </div>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="helpdesk-card tc-project-detail-team__groups" aria-labelledby="project-groups-list-title" id="project-groups-card" data-project-id="<?php p($pid); ?>">
                        <div class="helpdesk-card__header tc-project-groups__header">
                            <h3 id="project-groups-list-title" class="helpdesk-card__title helpdesk-project-detail-card-title"><?php p($l->t('linked_groups')); ?></h3>
                            <?php if (!empty($_['canManage'])): ?>
                                <button type="button" id="link-group-btn" class="helpdesk-btn helpdesk-btn--primary helpdesk-btn--sm">
                                    <?php p($l->t('link_group')); ?>
                                </button>
                            <?php endif; ?>
                        </div>
                        <div class="helpdesk-card__body">
                            <p class="helpdesk-text-muted tc-project-groups__lead"><?php p($l->t('linked_groups_lead')); ?></p>
                            <div class="helpdesk-empty" data-group-links-empty<?php if (!empty($groupLinks)): ?> hidden<?php endif; ?>>
                                <div class="helpdesk-empty__icon" aria-hidden="true">
                                    <?php print_unescaped(IconCatalog::render('users')); ?>
                                </div>
                                <h3 class="helpdesk-empty__title"><?php p($l->t('no_linked_groups_yet')); ?></h3>
                                <p class="helpdesk-empty__text"><?php p($l->t('linked_groups_empty_hint')); ?></p>
                            </div>
                            <ul class="tc-project-groups-list" data-group-links-list<?php if (empty($groupLinks)): ?> hidden<?php endif; ?>>
                                <?php foreach ($groupLinks as $link): ?>
                                    <?php
                                    $linkGid = (string)($link['group_id'] ?? '');
                                    $linkRole = (string)($link['role'] ?? 'Support User');
                                    $linkMissing = !empty($link['missing']);
                                    $linkCount = isset($link['member_count']) && $link['member_count'] !== null ? (int)$link['member_count'] : null;
                                    ?>
                                    <li class="helpdesk-member-card helpdesk-project-detail-member-card tc-project-group-row" data-group-id="<?php p($linkGid); ?>" data-member-count="<?php p($linkCount === null ? '' : (string)$linkCount); ?>" data-display-name="<?php p((string)($link['display_name'] ?? $linkGid)); ?>" data-missing="<?php p($linkMissing ? '1' : '0'); ?>">
                                        <div class="helpdesk-member-card__info">
                                            <div class="helpdesk-member-avatar" aria-hidden="true"><?php p(strtoupper(substr((string)($link['display_name'] ?? $linkGid), 0, 1))); ?></div>
                                            <div class="helpdesk-member-text">
                                                <div class="helpdesk-member-topline">
                                                    <span class="helpdesk-member-name"><?php p((string)($link['display_name'] ?? $linkGid)); ?></span>
                                                    <span class="helpdesk-badge" data-group-role-badge><?php p($linkRole); ?></span>
                                                    <?php if ($linkMissing): ?>
                                                        <span class="tc-badge tc-badge--warning tc-group-stale-badge"><?php p($l->t('group_not_found')); ?></span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="helpdesk-member-email">
                                                    <?php if ($linkCount !== null): ?>
                                                        <?php p(strtr($l->t('group_member_count'), ['{count}' => (string)$linkCount])); ?>
                                                    <?php else: ?>
                                                        <?php p($linkGid); ?>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                        <?php if (!empty($_['canManage'])): ?>
                                            <div class="helpdesk-member-actions">
                                                <button type="button" class="helpdesk-btn helpdesk-btn--sm helpdesk-btn--icon tc-group-menu-btn"
                                                    data-group-menu data-group-id="<?php p($linkGid); ?>"
                                                    aria-haspopup="menu" aria-expanded="false"
                                                    aria-label="<?php p($l->t('group_row_options')); ?>">
                                                    <?php print_unescaped(IconCatalog::render('menu')); ?>
                                                </button>
                                                <div class="helpdesk-popover helpdesk-hidden" data-group-menu-popover data-group-id="<?php p($linkGid); ?>" role="menu">
                                                    <div class="helpdesk-text-muted helpdesk-project-detail-role-help"><?php p($l->t('change_member_role')); ?></div>
                                                    <button type="button" class="helpdesk-popover__item" data-group-role-option value="Support User" role="menuitem"><?php p($l->t('support_user')); ?></button>
                                                    <button type="button" class="helpdesk-popover__item" data-group-role-option value="Agent" role="menuitem"><?php p($l->t('agent')); ?></button>
                                                    <button type="button" class="helpdesk-popover__item" data-group-role-option value="Admin" role="menuitem"><?php p($l->t('admin')); ?></button>
                                                    <div class="helpdesk-popover__divider"></div>
                                                    <button type="button" class="helpdesk-popover__item helpdesk-popover__item--danger" data-group-unlink role="menuitem"><?php p($l->t('unlink_group')); ?></button>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>

                    <div class="helpdesk-card tc-project-detail-team__intake" aria-labelledby="project-intake-title" id="project-intake-card" data-project-id="<?php p($pid); ?>" data-intake-mode="<?php p($requesterIntakeMode); ?>" data-can-manage="<?php p(!empty($_['canManage']) ? '1' : '0'); ?>">
                        <div class="helpdesk-card__header tc-project-groups__header">
                            <h3 id="project-intake-title" class="helpdesk-card__title helpdesk-project-detail-card-title"><?php p($l->t('requester_intake_title')); ?></h3>
                            <?php if (!empty($_['canManage'])): ?>
                                <button type="button" id="intake-link-group-btn" class="helpdesk-btn helpdesk-btn--primary helpdesk-btn--sm" data-intake-link-btn>
                                    <?php p($l->t('intake_link_group')); ?>
                                </button>
                            <?php endif; ?>
                        </div>
                        <div class="helpdesk-card__body">
                            <p class="helpdesk-text-muted tc-project-groups__lead"><?php p($l->t('requester_intake_lead')); ?></p>

                            <?php if (!$requesterAccessGloballyEnabled): ?>
                                <div class="helpdesk-alert helpdesk-alert--info" role="status">
                                    <div class="helpdesk-alert__content">
                                        <p class="helpdesk-alert__text"><?php p($l->t('requester_intake_global_disabled_hint')); ?></p>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <div class="helpdesk-alert helpdesk-alert--warning" role="alert" data-intake-warning<?php if ($requesterIntakeMode !== 'groups' || (!$requesterIntakeEmpty && !$requesterIntakeAllMissing)): ?> hidden<?php endif; ?>>
                                <div class="helpdesk-alert__content">
                                    <p class="helpdesk-alert__text"><?php p($l->t('requester_intake_no_groups_warning')); ?></p>
                                </div>
                            </div>

                            <fieldset class="helpdesk-form-group tc-field">
                                <legend class="helpdesk-form-label"><?php p($l->t('requester_intake_mode_label')); ?></legend>
                                <div class="helpdesk-form-group tc-field">
                                    <label class="helpdesk-form-radio" for="requester-intake-closed">
                                        <input type="radio" id="requester-intake-closed" name="requester_intake_mode" value="closed"
                                            data-intake-mode-input
                                            <?php if (!$requesterIntakeMode || $requesterIntakeMode === 'closed') {
                                                print_unescaped(' checked');
                                            } ?>
                                            <?php if (empty($_['canManage'])) {
                                                print_unescaped(' disabled');
                                            } ?>>
                                        <span><?php p($l->t('requester_intake_mode_closed')); ?></span>
                                    </label>
                                    <p class="helpdesk-form-help"><?php p($l->t('requester_intake_mode_closed_help')); ?></p>
                                </div>
                                <div class="helpdesk-form-group tc-field">
                                    <label class="helpdesk-form-radio" for="requester-intake-all">
                                        <input type="radio" id="requester-intake-all" name="requester_intake_mode" value="all"
                                            data-intake-mode-input
                                            <?php if ($requesterIntakeMode === 'all') {
                                                print_unescaped(' checked');
                                            } ?>
                                            <?php if (empty($_['canManage'])) {
                                                print_unescaped(' disabled');
                                            } ?>>
                                        <span><?php p($l->t('requester_intake_mode_all')); ?></span>
                                    </label>
                                    <p class="helpdesk-form-help"><?php p($l->t('requester_intake_mode_all_help')); ?></p>
                                </div>
                                <div class="helpdesk-form-group tc-field">
                                    <label class="helpdesk-form-radio" for="requester-intake-groups">
                                        <input type="radio" id="requester-intake-groups" name="requester_intake_mode" value="groups"
                                            data-intake-mode-input
                                            <?php if ($requesterIntakeMode === 'groups') {
                                                print_unescaped(' checked');
                                            } ?>
                                            <?php if (empty($_['canManage'])) {
                                                print_unescaped(' disabled');
                                            } ?>>
                                        <span><?php p($l->t('requester_intake_mode_groups')); ?></span>
                                    </label>
                                    <p class="helpdesk-form-help"><?php p($l->t('requester_intake_mode_groups_help')); ?></p>
                                </div>
                            </fieldset>

                            <h4 class="helpdesk-form-label"><?php p($l->t('requester_intake_linked_groups')); ?></h4>
                            <div class="helpdesk-empty" data-intake-links-empty<?php if (!$requesterIntakeEmpty): ?> hidden<?php endif; ?>>
                                <div class="helpdesk-empty__icon" aria-hidden="true">
                                    <?php print_unescaped(IconCatalog::render('users')); ?>
                                </div>
                                <h3 class="helpdesk-empty__title"><?php p($l->t('requester_intake_no_groups_yet')); ?></h3>
                                <p class="helpdesk-empty__text"><?php p($l->t('requester_intake_no_groups_empty_hint')); ?></p>
                            </div>
                            <ul class="tc-project-groups-list" data-intake-links-list<?php if ($requesterIntakeEmpty): ?> hidden<?php endif; ?>>
                                <?php foreach ($requesterIntakeLinks as $intakeLink): ?>
                                    <?php
                                    $intakeGid = (string)($intakeLink['group_id'] ?? '');
                                    $intakeMissing = !empty($intakeLink['missing']);
                                    $intakeCount = isset($intakeLink['member_count']) && $intakeLink['member_count'] !== null ? (int)$intakeLink['member_count'] : null;
                                    ?>
                                    <li class="helpdesk-member-card helpdesk-project-detail-member-card tc-project-intake-row" data-group-id="<?php p($intakeGid); ?>" data-member-count="<?php p($intakeCount === null ? '' : (string)$intakeCount); ?>" data-display-name="<?php p((string)($intakeLink['display_name'] ?? $intakeGid)); ?>" data-missing="<?php p($intakeMissing ? '1' : '0'); ?>">
                                        <div class="helpdesk-member-card__info">
                                            <div class="helpdesk-member-avatar" aria-hidden="true"><?php p(strtoupper(substr((string)($intakeLink['display_name'] ?? $intakeGid), 0, 1))); ?></div>
                                            <div class="helpdesk-member-text">
                                                <div class="helpdesk-member-topline">
                                                    <span class="helpdesk-member-name"><?php p((string)($intakeLink['display_name'] ?? $intakeGid)); ?></span>
                                                    <?php if ($intakeMissing): ?>
                                                        <span class="tc-badge tc-badge--warning tc-group-stale-badge"><?php p($l->t('group_not_found')); ?></span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="helpdesk-member-email">
                                                    <?php if ($intakeCount !== null): ?>
                                                        <?php p(strtr($l->t('group_member_count'), ['{count}' => (string)$intakeCount])); ?>
                                                    <?php else: ?>
                                                        <?php p($intakeGid); ?>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                        <?php if (!empty($_['canManage'])): ?>
                                            <div class="helpdesk-member-actions">
                                                <button type="button" class="helpdesk-btn helpdesk-btn--sm helpdesk-btn--danger helpdesk-btn--icon"
                                                    data-intake-unlink data-group-id="<?php p($intakeGid); ?>"
                                                    aria-label="<?php p($l->t('requester_intake_unlink_group')); ?>">
                                                    <?php print_unescaped(IconCatalog::render('x')); ?>
                                                </button>
                                            </div>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>

                    <?php if (!empty($_['canManage'])): ?>
                    <div class="helpdesk-card tc-request-templates" aria-labelledby="tc-request-templates-title" id="tc-request-templates-card" data-project-id="<?php p($pid); ?>" data-can-manage="1">
                        <div class="helpdesk-card__header tc-project-groups__header">
                            <h3 id="tc-request-templates-title" class="helpdesk-card__title helpdesk-project-detail-card-title"><?php p($l->t('request_templates_title')); ?></h3>
                            <button type="button" class="helpdesk-btn helpdesk-btn--primary helpdesk-btn--sm" data-tc-template-add>
                                <?php p($l->t('request_template_add')); ?>
                            </button>
                        </div>
                        <div class="helpdesk-card__body">
                            <p class="helpdesk-text-muted tc-project-groups__lead"><?php p($l->t('request_templates_lead')); ?></p>
                            <p class="helpdesk-text-muted"><?php p($l->t('request_templates_guest_disclosure')); ?></p>
                            <div class="helpdesk-empty" data-tc-templates-empty<?php if (!$requestTemplatesEmpty): ?> hidden<?php endif; ?>>
                                <h4 class="helpdesk-empty__title"><?php p($l->t('request_templates_empty')); ?></h4>
                                <p class="helpdesk-empty__text"><?php p($l->t('request_templates_empty_hint')); ?></p>
                                <button type="button" class="helpdesk-btn helpdesk-btn--primary helpdesk-btn--sm" data-tc-template-add>
                                    <?php p($l->t('request_template_add')); ?>
                                </button>
                            </div>
                            <ul class="tc-project-groups-list" data-tc-templates-list<?php if ($requestTemplatesEmpty): ?> hidden<?php endif; ?>>
                                <?php foreach ($requestTemplates as $requestTemplate): ?>
                                    <?php $tplId = (int)($requestTemplate['id'] ?? 0); ?>
                                    <li class="helpdesk-member-card helpdesk-project-detail-member-card tc-request-template-row" data-template-id="<?php p($tplId); ?>" data-template-name="<?php p((string)($requestTemplate['name'] ?? '')); ?>" data-sort-order="<?php p((int)($requestTemplate['sort_order'] ?? 0)); ?>">
                                        <div class="helpdesk-member-card__info">
                                            <div class="helpdesk-member-text">
                                                <div class="helpdesk-member-topline">
                                                    <span class="helpdesk-member-name"><?php p((string)($requestTemplate['name'] ?? '')); ?></span>
                                                    <?php if (empty($requestTemplate['is_active'])): ?>
                                                        <span class="tc-badge tc-badge--warning"><?php p($l->t('request_template_inactive')); ?></span>
                                                    <?php endif; ?>
                                                </div>
                                                <?php if (!empty($requestTemplate['hint'])): ?>
                                                    <div class="helpdesk-member-email" title="<?php p((string)$requestTemplate['hint']); ?>"><?php p((string)$requestTemplate['hint']); ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($requestTemplate['updated_at'])): ?>
                                                    <?php $tcUpdatedText = strtr($l->t('request_template_last_updated'), ['{date}' => $formatDate((string)$requestTemplate['updated_at'])]); ?>
                                                    <div class="helpdesk-member-email helpdesk-text-muted" title="<?php p($tcUpdatedText); ?>"><?php p($tcUpdatedText); ?></div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="helpdesk-member-actions">
                                            <label class="helpdesk-form-checkbox">
                                                <input type="checkbox" data-tc-template-active-toggle data-template-id="<?php p($tplId); ?>"
                                                    <?php if (!empty($requestTemplate['is_active'])) { print_unescaped(' checked'); } ?>
                                                    aria-label="<?php p(strtr($l->t('request_template_active_for'), ['{name}' => (string)($requestTemplate['name'] ?? '')])); ?>">
                                                <span><?php p($l->t('request_template_active')); ?></span>
                                            </label>
                                            <button type="button" class="helpdesk-btn helpdesk-btn--sm" data-tc-template-edit data-template-id="<?php p($tplId); ?>"
                                                aria-label="<?php p(strtr($l->t('request_template_edit_for'), ['{name}' => (string)($requestTemplate['name'] ?? '')])); ?>">
                                                <?php p($l->t('edit')); ?>
                                            </button>
                                            <button type="button" class="helpdesk-btn helpdesk-btn--sm helpdesk-btn--danger helpdesk-btn--icon"
                                                data-tc-template-delete data-template-id="<?php p($tplId); ?>"
                                                aria-label="<?php p(strtr($l->t('request_template_delete_for'), ['{name}' => (string)($requestTemplate['name'] ?? '')])); ?>">
                                                <?php print_unescaped(IconCatalog::render('x')); ?>
                                            </button>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($_['canManage']) && !empty($availableUsers)): ?>
                        <div class="helpdesk-card tc-project-detail-team__add" aria-labelledby="add-member-title">
                            <div class="helpdesk-card__header">
                                <h3 id="add-member-title" class="helpdesk-card__title helpdesk-project-detail-card-title"><?php p($l->t('add_team_member')); ?></h3>
                            </div>
                            <div class="helpdesk-card__body">
                                <div class="tc-project-detail-role-legend" aria-labelledby="role-legend-title">
                                    <h4 id="role-legend-title" class="tc-project-detail-role-legend__title"><?php p($l->t('roles_and_permissions')); ?></h4>
                                    <div class="helpdesk-project-detail-legend-row">
                                        <span class="helpdesk-badge"><?php p($l->t('support_user')); ?></span>
                                        <span class="helpdesk-text-muted"><?php p($l->t('work_on_tickets_assigned')); ?></span>
                                    </div>
                                    <div class="helpdesk-project-detail-legend-row">
                                        <span class="helpdesk-badge"><?php p($l->t('agent')); ?></span>
                                        <span class="helpdesk-text-muted"><?php p($l->t('view_all_project_tickets')); ?></span>
                                    </div>
                                    <div class="helpdesk-project-detail-legend-row">
                                        <span class="helpdesk-badge"><?php p($l->t('admin')); ?></span>
                                        <span class="helpdesk-text-muted"><?php p($l->t('manage_members_and_settings')); ?></span>
                                    </div>
                                </div>
                                <form id="add-member-form" data-project-id="<?php p($project['id']); ?>" class="tc-project-detail-add-member-form" aria-describedby="add-member-help">
                                    <div class="helpdesk-form-group">
                                        <label for="user-select" class="helpdesk-form-label"><?php p($l->t('user')); ?></label>
                                        <select id="user-select" name="user_id" required class="helpdesk-form-control" aria-required="true">
                                            <option value=""><?php p($l->t('select_a_user')); ?></option>
                                            <?php foreach ($availableUsers as $user): ?>
                                                <option value="<?php p($user['user_id']); ?>"><?php p($user['user_name']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="helpdesk-form-group">
                                        <label for="role-select" class="helpdesk-form-label"><?php p($l->t('role_label')); ?></label>
                                        <select id="role-select" name="role" required class="helpdesk-form-control" aria-required="true">
                                            <option value="Support User"><?php p($l->t('support_user')); ?></option>
                                            <option value="Agent"><?php p($l->t('agent')); ?></option>
                                            <option value="Admin"><?php p($l->t('admin')); ?></option>
                                        </select>
                                    </div>
                                    <div class="helpdesk-form-actions helpdesk-project-detail-form-actions">
                                        <button type="submit" class="helpdesk-btn helpdesk-btn--primary" aria-label="<?php p($l->t('add_team_member')); ?>"><?php p($l->t('add_member')); ?></button>
                                    </div>
                                    <div id="add-member-help" class="helpdesk-text-muted helpdesk-project-detail-form-help"><?php p($l->t('guests_cannot_be_team_members')); ?></div>
                                </form>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="helpdesk-card tc-project-detail-team__roles" aria-labelledby="role-legend-title">
                            <div class="helpdesk-card__header">
                                <h3 id="role-legend-title" class="helpdesk-card__title helpdesk-project-detail-card-title"><?php p($l->t('roles_and_permissions')); ?></h3>
                            </div>
                            <div class="helpdesk-card__body helpdesk-project-detail-legend-body">
                                <div class="helpdesk-project-detail-legend-row">
                                    <span class="helpdesk-badge"><?php p($l->t('support_user')); ?></span>
                                    <span class="helpdesk-text-muted"><?php p($l->t('work_on_tickets_assigned')); ?></span>
                                </div>
                                <div class="helpdesk-project-detail-legend-row">
                                    <span class="helpdesk-badge"><?php p($l->t('agent')); ?></span>
                                    <span class="helpdesk-text-muted"><?php p($l->t('view_all_project_tickets')); ?></span>
                                </div>
                                <div class="helpdesk-project-detail-legend-row">
                                    <span class="helpdesk-badge"><?php p($l->t('admin')); ?></span>
                                    <span class="helpdesk-text-muted"><?php p($l->t('manage_members_and_settings')); ?></span>
                                </div>
                                <?php include __DIR__ . '/../parts/member-availability-hint.php'; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($_['canManage'])): ?>
                <dialog id="link-group-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="link-group-dialog-title" aria-describedby="link-group-dialog-desc">
                    <h2 id="link-group-dialog-title" class="helpdesk-dialog__title"><?php p($l->t('link_group')); ?></h2>
                    <p id="link-group-dialog-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('link_group_dialog_description')); ?></p>
                    <form id="link-group-form" class="tc-form" method="dialog" novalidate>
                        <div class="helpdesk-form-group">
                            <label for="link-group-search" class="helpdesk-form-label"><?php p($l->t('group_label')); ?></label>
                            <div class="tc-select-combobox" id="link-group-combobox">
                                <input type="text" id="link-group-search" class="helpdesk-form-control" role="combobox"
                                    aria-expanded="false" aria-autocomplete="list" aria-controls="link-group-search-results"
                                    autocomplete="off" spellcheck="false" required />
                                <input type="hidden" id="link-group-id" name="group_id" />
                                <div id="link-group-search-results" class="tc-select-combobox__results" role="listbox" hidden></div>
                                <div id="link-group-search-status" class="tc-select-combobox__status helpdesk-text-muted" role="status" aria-live="polite" hidden></div>
                            </div>
                            <div id="link-group-volume-hint" class="helpdesk-text-muted tc-link-group__volume" role="note" hidden></div>
                            <div class="tc-field-error" data-field-error="group_id" hidden></div>
                        </div>
                        <div class="helpdesk-form-group">
                            <label for="link-group-role" class="helpdesk-form-label"><?php p($l->t('role_label')); ?></label>
                            <select id="link-group-role" name="role" class="helpdesk-form-control">
                                <option value="Support User"><?php p($l->t('support_user')); ?></option>
                                <option value="Agent"><?php p($l->t('agent')); ?></option>
                                <option value="Admin"><?php p($l->t('admin')); ?></option>
                            </select>
                            <div class="tc-field-error" data-field-error="role" hidden></div>
                        </div>
                        <div id="link-group-form-status" class="helpdesk-text-muted" role="status" aria-live="polite" hidden></div>
                        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
                            <button type="button" class="helpdesk-btn helpdesk-btn--ghost" id="link-group-cancel"><?php p($l->t('cancel_button')); ?></button>
                            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="link-group-submit" disabled><?php p($l->t('link_group')); ?></button>
                        </div>
                    </form>
                </dialog>
                <?php endif; ?>

                <?php if (!empty($_['canManage'])): ?>
                <dialog id="intake-group-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="intake-group-dialog-title" aria-describedby="intake-group-dialog-desc">
                    <h2 id="intake-group-dialog-title" class="helpdesk-dialog__title"><?php p($l->t('intake_link_group')); ?></h2>
                    <p id="intake-group-dialog-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('intake_link_group_dialog_description')); ?></p>
                    <form id="intake-group-form" class="tc-form" method="dialog" novalidate>
                        <div class="helpdesk-form-group">
                            <label for="intake-group-search" class="helpdesk-form-label"><?php p($l->t('group_label')); ?></label>
                            <div class="tc-select-combobox" id="intake-group-combobox">
                                <input type="text" id="intake-group-search" class="helpdesk-form-control" role="combobox"
                                    aria-expanded="false" aria-autocomplete="list" aria-controls="intake-group-search-results"
                                    autocomplete="off" spellcheck="false" required />
                                <input type="hidden" id="intake-group-id" name="group_id" />
                                <div id="intake-group-search-results" class="tc-select-combobox__results" role="listbox" hidden></div>
                                <div id="intake-group-search-status" class="tc-select-combobox__status helpdesk-text-muted" role="status" aria-live="polite" hidden></div>
                            </div>
                            <div class="tc-field-error" data-intake-field-error="group_id" hidden></div>
                        </div>
                        <div id="intake-group-form-status" class="helpdesk-text-muted" role="status" aria-live="polite" hidden></div>
                        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
                            <button type="button" class="helpdesk-btn helpdesk-btn--ghost" id="intake-group-cancel"><?php p($l->t('cancel_button')); ?></button>
                            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="intake-group-submit" disabled><?php p($l->t('intake_link_group')); ?></button>
                        </div>
                    </form>
                </dialog>

                <dialog id="tc-request-template-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="tc-request-template-dialog-title">
                    <h2 id="tc-request-template-dialog-title" class="helpdesk-dialog__title"><?php p($l->t('request_template_add')); ?></h2>
                    <form id="tc-request-template-form" class="tc-form" method="dialog" novalidate>
                        <input type="hidden" id="tc-template-id" value="">
                        <div class="helpdesk-form-group">
                            <label for="tc-template-name" class="helpdesk-form-label helpdesk-form-label--required"><?php p($l->t('request_template_name')); ?></label>
                            <input type="text" id="tc-template-name" class="helpdesk-form-control" required maxlength="100" autocomplete="off" aria-describedby="tc-template-name-error">
                            <div class="tc-field-error" id="tc-template-name-error" data-tc-template-error="name" hidden></div>
                        </div>
                        <div class="helpdesk-form-group">
                            <label for="tc-template-body" class="helpdesk-form-label"><?php p($l->t('request_template_body')); ?></label>
                            <textarea id="tc-template-body" class="helpdesk-form-control" rows="6" aria-describedby="tc-template-body-error"></textarea>
                            <div class="tc-field-error" id="tc-template-body-error" data-tc-template-error="body" hidden></div>
                        </div>
                        <details class="tc-template-more">
                            <summary class="tc-template-more__summary"><?php p($l->t('request_template_more_options')); ?></summary>
                            <div class="tc-template-more__body">
                                <div class="helpdesk-form-group">
                                    <label for="tc-template-hint" class="helpdesk-form-label"><?php p($l->t('request_template_hint')); ?></label>
                                    <input type="text" id="tc-template-hint" class="helpdesk-form-control" maxlength="255" autocomplete="off" aria-describedby="tc-template-hint-error">
                                    <div class="tc-field-error" id="tc-template-hint-error" data-tc-template-error="hint" hidden></div>
                                </div>
                                <div class="helpdesk-form-group">
                                    <label for="tc-template-subject" class="helpdesk-form-label"><?php p($l->t('request_template_subject')); ?></label>
                                    <input type="text" id="tc-template-subject" class="helpdesk-form-control" maxlength="255" autocomplete="off" aria-describedby="tc-template-subject-error">
                                    <div class="tc-field-error" id="tc-template-subject-error" data-tc-template-error="subject" hidden></div>
                                </div>
                                <div class="helpdesk-form-group">
                                    <label for="tc-template-category-search" class="helpdesk-form-label"><?php p($l->t('request_template_category')); ?></label>
                                    <div class="tc-select-combobox" id="tc-template-category-combobox">
                                        <input type="text" id="tc-template-category-search" class="helpdesk-form-control" role="combobox"
                                            aria-expanded="false" aria-autocomplete="list" aria-controls="tc-template-category-results"
                                            aria-describedby="tc-template-category_key-error" autocomplete="off" spellcheck="false">
                                        <select id="tc-template-category" class="tc-select-combobox__native" tabindex="-1" aria-hidden="true">
                                            <option value=""><?php p($l->t('request_template_category_none')); ?></option>
                                            <?php foreach ($requestTemplateCategories as $tplCategory): ?>
                                                <option value="<?php p((string)($tplCategory['key'] ?? '')); ?>"><?php p((string)($tplCategory['label'] ?? '')); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div id="tc-template-category-results" class="tc-select-combobox__results" role="listbox" hidden></div>
                                        <div id="tc-template-category-status" class="tc-select-combobox__status helpdesk-text-muted" role="status" aria-live="polite" hidden></div>
                                    </div>
                                    <div class="tc-field-error" id="tc-template-category_key-error" data-tc-template-error="category_key" hidden></div>
                                </div>
                                <div class="helpdesk-form-group">
                                    <label for="tc-template-priority-search" class="helpdesk-form-label"><?php p($l->t('request_template_priority')); ?></label>
                                    <div class="tc-select-combobox" id="tc-template-priority-combobox">
                                        <input type="text" id="tc-template-priority-search" class="helpdesk-form-control" role="combobox"
                                            aria-expanded="false" aria-autocomplete="list" aria-controls="tc-template-priority-results"
                                            aria-describedby="tc-template-priority-error" autocomplete="off" spellcheck="false">
                                        <select id="tc-template-priority" class="tc-select-combobox__native" tabindex="-1" aria-hidden="true">
                                            <option value=""><?php p($l->t('request_template_priority_none')); ?></option>
                                            <?php foreach ($requestTemplatePriorities as $tplPriority): ?>
                                                <option value="<?php p((string)$tplPriority); ?>"><?php p($l->t('priority_' . $tplPriority)); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div id="tc-template-priority-results" class="tc-select-combobox__results" role="listbox" hidden></div>
                                        <div id="tc-template-priority-status" class="tc-select-combobox__status helpdesk-text-muted" role="status" aria-live="polite" hidden></div>
                                    </div>
                                    <div class="tc-field-error" id="tc-template-priority-error" data-tc-template-error="priority" hidden></div>
                                </div>
                                <div class="helpdesk-form-group">
                                    <label for="tc-template-sort-order" class="helpdesk-form-label"><?php p($l->t('request_template_sort_order')); ?></label>
                                    <input type="number" id="tc-template-sort-order" class="helpdesk-form-control" min="0" max="9999" step="1" value="0" aria-describedby="tc-template-sort_order-error">
                                    <div class="tc-field-error" id="tc-template-sort_order-error" data-tc-template-error="sort_order" hidden></div>
                                </div>
                                <div class="helpdesk-form-group">
                                    <label class="helpdesk-form-checkbox" for="tc-template-is-active">
                                        <input type="checkbox" id="tc-template-is-active" checked aria-describedby="tc-template-is_active-error">
                                        <span><?php p($l->t('request_template_active')); ?></span>
                                    </label>
                                    <div class="tc-field-error" id="tc-template-is_active-error" data-tc-template-error="is_active" hidden></div>
                                </div>
                            </div>
                        </details>
                        <div id="tc-template-form-status" class="helpdesk-text-muted" role="status" aria-live="polite" hidden></div>
                        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
                            <button type="button" class="helpdesk-btn helpdesk-btn--ghost" id="tc-template-cancel"><?php p($l->t('cancel_button')); ?></button>
                            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="tc-template-submit"><?php p($l->t('request_template_save')); ?></button>
                        </div>
                    </form>
                </dialog>

                <dialog id="tc-request-template-delete-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="tc-request-template-delete-title" aria-describedby="tc-request-template-delete-desc">
                    <h2 id="tc-request-template-delete-title" class="helpdesk-dialog__title"><?php p($l->t('request_template_delete')); ?></h2>
                    <p id="tc-request-template-delete-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"></p>
                    <div class="helpdesk-form-actions ticket-detail-dialog-actions">
                        <button type="button" class="helpdesk-btn helpdesk-btn--ghost" id="tc-template-delete-cancel"><?php p($l->t('cancel_button')); ?></button>
                        <button type="button" class="helpdesk-btn helpdesk-btn--danger" id="tc-template-delete-confirm"><?php p($l->t('request_template_delete')); ?></button>
                    </div>
                </dialog>
                <?php endif; ?>
            </section>

            <?php if (!empty($_['canManage']) || !empty($_['guests'])): ?>
            <section class="tc-section" aria-labelledby="project-guests-heading">
                <div class="tc-project-detail__section-head">
                    <div>
                        <h2 id="project-guests-heading" class="tc-section__title"><?php p($l->t('guest_access')); ?></h2>
                        <p class="tc-section__lead"><?php p($l->t('project_detail_guests_lead')); ?></p>
                    </div>
                    <div class="tc-project-detail__section-actions">
                        <a href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.guestUser.create')); ?>" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm">
                            <?php p($l->t('create_guest_user')); ?>
                        </a>
                    </div>
                </div>

                <div class="helpdesk-card helpdesk-mb-md helpdesk-project-detail-guest-info-card">
                    <div class="helpdesk-card__body">
                        <div class="helpdesk-project-detail-guest-info-content">
                            <div class="helpdesk-project-detail-guest-info-icon-wrap" aria-hidden="true">
                                <?php print_unescaped(IconCatalog::render('info', 'helpdesk-project-detail-guest-info-icon')); ?>
                            </div>
                            <div class="helpdesk-project-detail-guest-info-main">
                                <h3 class="helpdesk-project-detail-guest-info-title">
                                    <?php p($l->t('what_are_guest_users')); ?>
                                </h3>
                                <p class="helpdesk-project-detail-guest-info-text">
                                    <?php p($l->t('guest_users_are_external')); ?>
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if (!empty($_['canManageGuests']) && !empty($_['allGuests'])): ?>
                    <div class="helpdesk-card helpdesk-mb-md">
                        <div class="helpdesk-card__header">
                            <h3 class="helpdesk-card__title"><?php p($l->t('grant_guest_access')); ?></h3>
                        </div>
                        <div class="helpdesk-card__body">
                            <form id="grant-guest-access-form" data-project-id="<?php p($project['id']); ?>">
                                <div class="helpdesk-form-group">
                                    <label for="guest-select" class="helpdesk-form-label"><?php p($l->t('select_guest_user')); ?></label>
                                    <select id="guest-select" name="guest_user_id" required class="helpdesk-form-control" aria-required="true">
                                        <option value=""><?php p($l->t('choose_guest_user')); ?></option>
                                        <?php foreach ($_['allGuests'] as $guest): ?>
                                            <option value="<?php p($guest['user_id']); ?>">
                                                <?php p($guest['display_name']); ?> (<?php p($guest['email']); ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="helpdesk-form-actions">
                                    <button type="submit" class="helpdesk-btn helpdesk-btn--primary">
                                        <?php print_unescaped(IconCatalog::render('plus')); ?>
                                        <?php p($l->t('grant_access')); ?>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="helpdesk-card">
                    <div class="helpdesk-card__header">
                        <h3 class="helpdesk-card__title"><?php p($l->t('guests_with_access')); ?> (<?php p((string)count($_['guests'])); ?>)</h3>
                    </div>
                    <div class="helpdesk-card__body">
                        <?php if (empty($_['guests'])): ?>
                            <div class="helpdesk-empty">
                                <div class="helpdesk-empty__icon" aria-hidden="true">
                                    <?php print_unescaped(IconCatalog::render('user')); ?>
                                </div>
                                <h3 class="helpdesk-empty__title"><?php p($l->t('no_guest_access_yet')); ?></h3>
                                <p class="helpdesk-empty__text"><?php p($l->t('no_guests_access_project_description')); ?></p>
                            </div>
                        <?php else: ?>
                            <div class="helpdesk-grid helpdesk-grid--2">
                                <?php foreach ($_['guests'] as $guest): ?>
                                    <div class="helpdesk-member-card helpdesk-project-detail-member-card">
                                        <div class="helpdesk-member-card__info">
                                            <div class="helpdesk-member-avatar helpdesk-project-detail-guest-avatar" aria-hidden="true">
                                                <?php p(strtoupper(substr((string)($guest['display_name'] ?? '?'), 0, 1))); ?>
                                            </div>
                                            <div class="helpdesk-member-text">
                                                <div class="helpdesk-member-topline">
                                                    <span class="helpdesk-member-name"><?php p($guest['display_name']); ?></span>
                                                    <span class="helpdesk-badge helpdesk-project-detail-guest-badge"><?php p($l->t('guest')); ?></span>
                                                </div>
                                                <div class="helpdesk-member-email"><?php p($guest['email']); ?></div>
                                                <div class="helpdesk-member-meta">
                                                    <small class="helpdesk-text-muted">
                                                        <?php p($l->t('access_granted')); ?>: <?php p($formatDate($guest['granted_at'] ?? '')); ?>
                                                    </small>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="helpdesk-member-actions">
                                            <?php if (!empty($_['canManageGuests'])): ?>
                                            <button type="button" class="helpdesk-btn helpdesk-btn--sm helpdesk-btn--danger"
                                                data-revoke-guest-access
                                                data-user-id="<?php p($guest['user_id']); ?>"
                                                data-project-id="<?php p($project['id']); ?>"
                                                data-display-name="<?php p($guest['display_name']); ?>"
                                                aria-label="<?php p($l->t('revoke_access')); ?>">
                                                <?php print_unescaped(IconCatalog::render('trash-2')); ?>
                                                <span class="tc-project-detail-revoke-label"><?php p($l->t('revoke_access')); ?></span>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </section>
            <?php endif; ?>
<?php include __DIR__ . '/../common/page-end.php'; ?>
