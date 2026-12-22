<?php

/**
 * Ticket detail template - Two-column layout with enhanced design
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

use OCA\Ticketcheck\Service\IconCatalog;
use OCA\Ticketcheck\Service\PortalTicketDisplay;

$_['isGuest'] = false;
$_['isAdmin'] = $_['isAdmin'] ?? false;

/** @var \OCP\IL10N $l */
$l = $_['l'];
/** @var \OCA\Ticketcheck\Service\LocaleFormatService|null $localeFormat */
$localeFormat = $_['localeFormat'] ?? null;
?>

<?php include __DIR__ . '/common/page-start.php'; ?>

            <?php if (!empty($_['mergeDropped']) && (int)$_['mergeDropped'] > 0): ?>
            <div class="helpdesk-alert helpdesk-alert--warning helpdesk-mb-md" role="status" aria-live="polite">
                <span class="helpdesk-alert__icon" aria-hidden="true"><?php print_unescaped(IconCatalog::render('alert-triangle')); ?></span>
                <div class="helpdesk-alert__content">
                    <p class="helpdesk-alert__title"><?php p($l->t('merge_relations_dropped_title')); ?></p>
                    <p class="helpdesk-alert__text"><?php p($l->t('merge_relations_dropped_text', [(int)$_['mergeDropped']])); ?></p>
                </div>
            </div>
            <?php endif; ?>

            <!-- Status + actions (title is in tc-page-header from shell) -->
            <div class="ticket-detail-header helpdesk-mb-md">
                <div class="ticket-detail-header__row">
                    <div class="ticket-detail-header__main">
                        <div class="ticket-detail-header__meta" role="group" aria-label="<?php p($l->t('status_and_priority')); ?>">
                            <?php
                                $stKey = (string)$_['ticket']->getStatus();
                                $stLabel = (string)(($_['statusLabelMap'] ?? [])[$stKey] ?? $stKey);
                                $stState = 'open';
                                foreach ((array)($_['statusCatalog'] ?? []) as $_sm) { if ((string)($_sm['key'] ?? '') === $stKey) { $stState = (string)($_sm['stateClass'] ?? $stState); break; } }
                                if (!isset($_['statusLabelMap'][$stKey])) {
                                    $norm = str_replace(['waiting_customer','resolved','closed','working','inprogress','open'], ['waiting','done','done','in_progress','in_progress','new'], $stKey);
                                    if (isset(($_['statusLabelMap'] ?? [])[$norm])) { $stLabel = (string)$_['statusLabelMap'][$norm]; }
                                    $stState = in_array($norm, ['done'], true) ? 'closed' : (in_array($norm,['waiting'],true)?'waiting':'open');
                                }
                            ?>
                            <span class="helpdesk-badge helpdesk-badge--<?php p(str_replace('_', '-', $stKey)); ?> helpdesk-badge--state-<?php p($stState); ?>"
                                  title="<?php p($stLabel); ?>"
                                  aria-label="<?php p($l->t('status') . ': ' . $stLabel); ?>"
                                  data-status-key="<?php p($stKey); ?>"
                                  data-status-state="<?php p($stState); ?>">
                                <?php p($stLabel); ?>
                            </span>
                            <span class="helpdesk-badge helpdesk-badge--priority-<?php p($_['ticket']->getPriority()); ?>"
                                  aria-label="<?php p($l->t('priority') . ': ' . $l->t('priority_' . $_['ticket']->getPriority())); ?>">
                                <?php p($l->t('priority_' . $_['ticket']->getPriority())); ?>
                            </span>
                            <?php if ((bool)$_['ticket']->getSenderUnverified()): ?>
                            <span class="helpdesk-badge helpdesk-badge--unverified"
                                  title="<?php p($l->t('sender_unverified_badge_help')); ?>"
                                  aria-label="<?php p($l->t('sender_unverified_badge')); ?>">
                                <?php p($l->t('sender_unverified_badge')); ?>
                            </span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="ticket-detail-header__actions">
                        <?php if ($_['canEdit']): ?>
                            <div class="ticket-detail-header__primary" role="group" aria-label="<?php p($l->t('ticket_edit_actions')); ?>">
                                <a href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.ticket.edit', ['id' => $_['ticket']->getId()])); ?>"
                                    class="helpdesk-btn helpdesk-btn--primary"
                                    title="<?php p($l->t('edit_ticket')); ?>">
                                    <?php print_unescaped(IconCatalog::render('edit')); ?>
                                    <?php p($l->t('edit_ticket')); ?>
                                </a>
                            </div>
                            <div class="ticket-detail-header__tools" role="group" aria-label="<?php p($l->t('ticket_structure_actions')); ?>">
                                <button type="button"
                                    class="helpdesk-btn helpdesk-btn--secondary"
                                    id="split-ticket-btn"
                                    data-ticket-id="<?php p($_['ticket']->getId()); ?>"
                                    data-ticket-number="<?php p($_['ticket']->getTicketNumber()); ?>"
                                    title="<?php p($l->t('split_ticket_help')); ?>"
                                    aria-label="<?php p($l->t('split_ticket')); ?>">
                                    <?php print_unescaped(IconCatalog::render('git-branch')); ?>
                                    <?php p($l->t('split_ticket')); ?>
                                </button>
                                <button type="button"
                                    class="helpdesk-btn helpdesk-btn--secondary"
                                    id="merge-ticket-btn"
                                    data-ticket-id="<?php p($_['ticket']->getId()); ?>"
                                    data-ticket-number="<?php p($_['ticket']->getTicketNumber()); ?>"
                                    title="<?php p($l->t('merge_ticket_help')); ?>"
                                    aria-label="<?php p($l->t('merge_into_another_ticket')); ?>">
                                    <?php print_unescaped(IconCatalog::render('merge')); ?>
                                    <?php p($l->t('merge_into_another_ticket')); ?>
                                </button>
                            </div>
                        <?php endif; ?>
                        <?php if ($_['canDelete']): ?>
                            <div class="ticket-detail-header__danger" role="group" aria-label="<?php p($l->t('ticket_danger_actions')); ?>">
                                <button type="button"
                                    class="helpdesk-btn helpdesk-btn--danger"
                                    data-delete-ticket-id="<?php p($_['ticket']->getId()); ?>"
                                    data-ticket-name="<?php p('#' . $_['ticket']->getTicketNumber() . ' ' . $_['ticket']->getTitle()); ?>"
                                    title="<?php p($l->t('delete_ticket_help')); ?>"
                                    aria-label="<?php p($l->t('delete_ticket')); ?>">
                                    <?php print_unescaped(IconCatalog::render('trash-2')); ?>
                                    <?php p($l->t('delete_ticket')); ?>
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php include __DIR__ . '/common/ticket-detail-quick-actions.php'; ?>

            <?php if (!empty($_['timeCaptureEnabled'])): ?>
            <?php include __DIR__ . '/common/time-capture-panel.php'; ?>
            <?php endif; ?>

            <div class="ticket-detail-layout">
            <div class="ticket-detail-layout__main">

            <!-- Description -->
            <div class="helpdesk-card ticket-detail-section">
                <div class="helpdesk-card__header">
                    <h2 class="helpdesk-card__title"><?php p($l->t('Description')); ?></h2>
                </div>
                <div class="helpdesk-card__body">
                    <?php if (!empty($_['defectReportUrl'])): ?>
                        <p class="ticket-detail-source">
                            <a href="<?php p($_['defectReportUrl']); ?>">
                                <?php p($l->t('source_defect_report')); ?>
                            </a>
                        </p>
                    <?php endif; ?>
                    <p class="ticket-detail-description"><?php print_unescaped(\OCA\Ticketcheck\Support\Linkify::linkify((string)$_['ticket']->getDescription())); ?></p>
                    <?php if (!empty($_['ticketHasGeo'])): ?>
                        <div class="tc-geo-block">
                            <div class="tc-geo-map tc-geo-map--viewer"
                                data-tc-geo
                                data-lat="<?php p(number_format((float)$_['geoLat'], 7, '.', '')); ?>"
                                data-lng="<?php p(number_format((float)$_['geoLng'], 7, '.', '')); ?>"
                                data-aria-label="<?php p($l->t('report_location_map') . ' ' . number_format((float)$_['geoLat'], 6) . ', ' . number_format((float)$_['geoLng'], 6)); ?>">
                            </div>
                            <p class="tc-geo-coords">
                                <a href="<?php p($_['geoOsmUrl']); ?>" target="_blank" rel="noopener noreferrer">
                                    <?php p($l->t('open_in_openstreetmap')); ?><span class="hidden-visually"><?php p($l->t('(opens in a new tab)')); ?></span>
                                </a>
                            </p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Attachments - Right after description -->
            <?php $staffAttachments = is_array($_['attachments'] ?? null) ? $_['attachments'] : []; ?>
            <?php $showStandaloneAttachmentActions = !empty($_['canComment']); ?>
            <?php if ($staffAttachments !== [] || $showStandaloneAttachmentActions): ?>
                <div class="helpdesk-card ticket-detail-section helpdesk-card--highlighted">
                    <div class="helpdesk-card__header">
                        <h2 class="helpdesk-card__title">
                            <?php p($l->t('attached_files')); ?>
                            <span class="helpdesk-badge ticket-detail-neutral-badge"><?php p(count($staffAttachments)); ?></span>
                        </h2>
                    </div>
                    <div class="helpdesk-card__body">
                        <?php if ($showStandaloneAttachmentActions): ?>
                            <div class="helpdesk-form-group tc-field portal-attachment-actions">
                                <form id="upload-form"
                                    data-ticket-id="<?php p((string)$_['ticket']->getId()); ?>"
                                    enctype="multipart/form-data">
                                    <label class="helpdesk-form-label" id="ticket-attachments-heading" for="file-input"><?php p($l->t('upload_files')); ?></label>
                                    <?php if (!empty($_['filesAttachmentsAvailable'])): ?>
                                        <div class="tc-files-attach" data-tc-files-attach data-tc-files-attach-mode="immediate">
                                            <button type="button" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm" data-tc-files-attach-open data-ticket-id="<?php p((string)$_['ticket']->getId()); ?>"><?php p($l->t('attach_from_nextcloud_files')); ?></button>
                                            <span class="tc-files-attach__status helpdesk-text-muted" data-tc-files-attach-status role="status" aria-live="polite"></span>
                                        </div>
                                    <?php endif; ?>
                                    <div class="ticket-detail-upload-dropzone"
                                        data-attachment-dropzone="ticket-detail-upload"
                                        role="button"
                                        tabindex="0"
                                        aria-labelledby="ticket-attachments-heading"
                                        aria-describedby="file-input-help file-input-status">
                                        <?php print_unescaped(IconCatalog::render('upload', 'ticket-detail-upload-dropzone-icon')); ?>
                                        <span class="ticket-detail-upload-dropzone-title"><?php p($l->t('Click to choose files')); ?></span>
                                        <span id="file-input-status"
                                            class="ticket-detail-upload-dropzone-subtitle"
                                            data-upload-files-status
                                            role="status"
                                            aria-live="polite"><?php p($l->t('or_drag_drop_here')); ?></span>
                                    </div>
                                    <input type="file"
                                        id="file-input"
                                        name="attachments[]"
                                        multiple
                                        accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.odp,.txt,.rtf,.zip,.7z"
                                        class="ticket-detail-upload-hidden-input"
                                        aria-labelledby="ticket-attachments-heading">
                                    <span id="file-input-help" class="helpdesk-form-help"><?php p($l->t('max_file_size_allowed')); ?></span>
                                    <div id="upload-attachment-preview"
                                        class="ticket-detail-upload-preview"
                                        aria-live="polite"></div>
                                    <div class="helpdesk-form-actions ticket-detail-form-actions-compact">
                                        <button type="submit" class="helpdesk-btn helpdesk-btn--primary helpdesk-btn--sm"><?php p($l->t('upload_from_device')); ?></button>
                                    </div>
                                </form>
                            </div>
                        <?php endif; ?>
                        <?php if ($staffAttachments !== []): ?>
                        <div class="ticket-detail-attachment-grid" role="list">
                            <?php foreach ($_['attachments'] as $attachment):
                                $attUrls = \OCA\Ticketcheck\Service\AttachmentDisplayHelper::buildUrls(
                                    $_['urlGenerator'],
                                    'ticketcheck.ticket.downloadAttachment',
                                    ['ticketId' => $_['ticket']->getId(), 'attachmentId' => $attachment->getId()],
                                    $attachment,
                                );
                                $downloadUrl = $attUrls['download'];
                                $previewUrl = $attUrls['preview'];
                                if (!empty($_['canMoveItems'])):
                            ?>
                                <label class="ticket-detail-attachment-select" data-attachment-select hidden>
                                    <input type="checkbox"
                                        class="ticket-detail-select-checkbox"
                                        data-select-attachment="<?php p((string)$attachment->getId()); ?>"
                                        aria-label="<?php p($l->t('select_attachment_for_move')); ?>">
                                </label>
                            <?php
                                endif;
                                include __DIR__ . '/common/ticket-attachment-card.php';
                            endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Linked Tickets -->
            <div class="helpdesk-card ticket-detail-section" id="linked-tickets-section">
                <div class="helpdesk-card__header ticket-detail-card-header-row">
                    <h2 class="helpdesk-card__title"><?php p($l->t('linked_tickets')); ?></h2>
                    <?php if ($_['canEdit'] ?? false): ?>
                        <button type="button" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm" id="add-link-btn" data-ticket-id="<?php p($_['ticket']->getId()); ?>" aria-label="<?php p($l->t('add_link')); ?>">
                            <?php p($l->t('add_link')); ?>
                        </button>
                    <?php endif; ?>
                </div>
                <div class="helpdesk-card__body">
                    <div id="linked-tickets-list" data-initial-links="<?php p(htmlspecialchars(json_encode($_['links'] ?? []), ENT_QUOTES, 'UTF-8')); ?>">
                        <?php if (empty($_['links'])): ?>
                            <p class="helpdesk-text-muted helpdesk-text-sm"><?php p($l->t('no_linked_tickets')); ?></p>
                        <?php else: ?>
                            <ul class="helpdesk-list ticket-detail-reset-list">
                            <?php foreach ($_['links'] ?? [] as $link): ?>
                                <?php $other = $link['linked_ticket'] ?? null; $otherId = $other['id'] ?? $link['linked_ticket_id']; $otherNum = $other['ticket_number'] ?? ''; $otherTitle = $other['title'] ?? ''; $type = $link['link_type'] ?? 'related'; ?>
                                <li class="helpdesk-linked-item ticket-detail-linked-item-row" data-linked-id="<?php p($otherId); ?>" data-link-type="<?php p($type); ?>">
                                    <a href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.ticket.show', ['id' => $otherId])); ?>" class="ticket-detail-linked-anchor">#<?php p($otherNum); ?> — <?php p($otherTitle); ?></a>
                                    <span class="helpdesk-badge ticket-detail-linked-badge"><?php p($l->t('link_type_' . $type)); ?></span>
                                    <?php if ($_['canEdit'] ?? false): ?>
                                        <button type="button" class="helpdesk-btn helpdesk-btn--icon helpdesk-btn--sm remove-link-btn" data-ticket-id="<?php p($_['ticket']->getId()); ?>" data-linked-id="<?php p($otherId); ?>" data-link-type="<?php p($type); ?>" aria-label="<?php p($l->t('remove_link')); ?>">
                                            <?php print_unescaped(IconCatalog::render('x', 'helpdesk-btn__icon')); ?>
                                        </button>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Watchers (CC) -->
            <?php if ($_['canEdit'] ?? false): ?>
            <div class="helpdesk-card ticket-detail-section" id="watchers-section">
                <div class="helpdesk-card__header ticket-detail-card-header-row">
                    <h2 class="helpdesk-card__title"><?php p($l->t('watchers')); ?></h2>
                    <button type="button" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm" id="add-watcher-btn" data-ticket-id="<?php p($_['ticket']->getId()); ?>" aria-label="<?php p($l->t('add_watcher')); ?>">
                        <?php p($l->t('add_watcher')); ?>
                    </button>
                </div>
                <div class="helpdesk-card__body">
                    <div id="watchers-list" data-initial-watchers="<?php p(htmlspecialchars(json_encode($_['watchers'] ?? []), ENT_QUOTES, 'UTF-8')); ?>">
                        <?php if (empty($_['watchers'])): ?>
                            <p class="helpdesk-text-muted helpdesk-text-sm"><?php p($l->t('no_watchers')); ?></p>
                        <?php else: ?>
                            <ul class="helpdesk-list ticket-detail-reset-list">
                                <?php foreach ($_['watchers'] ?? [] as $w): ?>
                                    <li class="helpdesk-watcher-item ticket-detail-watcher-item-row">
                                        <span><?php p($w['display_name'] ?? $w['user_id']); ?></span>
                                        <button type="button" class="helpdesk-btn helpdesk-btn--icon helpdesk-btn--sm remove-watcher-btn" data-ticket-id="<?php p($_['ticket']->getId()); ?>" data-user-id="<?php p($w['user_id']); ?>" aria-label="<?php p($l->t('remove_watcher')); ?>">
                                            <?php print_unescaped(IconCatalog::render('x', 'helpdesk-btn__icon')); ?>
                                        </button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Co-assignees (TC-MULTI-ASSIGN) -->
            <?php if ($_['canEdit'] ?? false): ?>
            <div class="helpdesk-card ticket-detail-section" id="coassignees-section">
                <div class="helpdesk-card__header ticket-detail-card-header-row">
                    <h2 class="helpdesk-card__title"><?php p($l->t('co_assignees')); ?></h2>
                    <button type="button" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm" id="add-coassignee-btn" data-ticket-id="<?php p($_['ticket']->getId()); ?>" aria-label="<?php p($l->t('add_co_assignee')); ?>">
                        <?php p($l->t('add_co_assignee')); ?>
                    </button>
                </div>
                <div class="helpdesk-card__body">
                    <div id="coassignees-list" data-initial-coassignees="<?php p(htmlspecialchars(json_encode($_['coAssignees'] ?? []), ENT_QUOTES, 'UTF-8')); ?>">
                        <?php if (empty($_['coAssignees'])): ?>
                            <p class="helpdesk-text-muted helpdesk-text-sm"><?php p($l->t('no_co_assignees')); ?></p>
                        <?php else: ?>
                            <ul class="helpdesk-list ticket-detail-reset-list">
                                <?php foreach ($_['coAssignees'] ?? [] as $ca): ?>
                                    <li class="helpdesk-watcher-item ticket-detail-watcher-item-row">
                                        <span><?php p($ca['display_name'] ?? $ca['user_id']); ?></span>
                                        <button type="button" class="helpdesk-btn helpdesk-btn--icon helpdesk-btn--sm remove-coassignee-btn" data-ticket-id="<?php p($_['ticket']->getId()); ?>" data-user-id="<?php p($ca['user_id']); ?>" aria-label="<?php p($l->t('remove_co_assignee')); ?>">
                                            <?php print_unescaped(IconCatalog::render('x', 'helpdesk-btn__icon')); ?>
                                        </button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <p class="helpdesk-text-muted helpdesk-text-sm ticket-detail-coassignee-hint"><?php p($l->t('co_assignees_hint')); ?></p>
                </div>
            </div>

            <!-- Teams (NH-01 persistent team queue) -->
            <div class="helpdesk-card ticket-detail-section" id="teams-section">
                <div class="helpdesk-card__header ticket-detail-card-header-row">
                    <h2 class="helpdesk-card__title"><?php p($l->t('teams')); ?></h2>
                    <button type="button" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm" id="add-team-btn" data-ticket-id="<?php p($_['ticket']->getId()); ?>" aria-label="<?php p($l->t('assign_team')); ?>">
                        <?php p($l->t('assign_team')); ?>
                    </button>
                </div>
                <div class="helpdesk-card__body">
                    <div id="teams-list">
                        <?php if (empty($_['teamRows'])): ?>
                            <p class="helpdesk-text-muted helpdesk-text-sm"><?php p($l->t('no_teams')); ?></p>
                        <?php else: ?>
                            <ul class="helpdesk-list ticket-detail-reset-list">
                                <?php foreach ($_['teamRows'] ?? [] as $tm): ?>
                                    <li class="helpdesk-watcher-item ticket-detail-watcher-item-row">
                                        <span><?php print_unescaped(IconCatalog::render('users', 'helpdesk-btn__icon')); ?> <?php p($tm['display_name'] ?? $tm['group_id']); ?></span>
                                        <button type="button" class="helpdesk-btn helpdesk-btn--icon helpdesk-btn--sm remove-team-btn" data-ticket-id="<?php p($_['ticket']->getId()); ?>" data-group-id="<?php p($tm['group_id']); ?>" aria-label="<?php p($l->t('remove_team')); ?>">
                                            <?php print_unescaped(IconCatalog::render('x', 'helpdesk-btn__icon')); ?>
                                        </button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($_['claimableTeams'])): ?>
                        <button type="button" class="helpdesk-btn helpdesk-btn--primary helpdesk-btn--sm" id="claim-team-btn" data-ticket-id="<?php p($_['ticket']->getId()); ?>">
                            <?php p($l->t('claim_ticket')); ?>
                        </button>
                        <p class="helpdesk-text-muted helpdesk-text-sm"><?php p($l->t('claim_ticket_hint')); ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Comments thread + reply (single conversation card) -->
            <div class="helpdesk-card ticket-detail-section ticket-detail-comments-card" data-ticket-id="<?php p($_['ticket']->getId()); ?>" data-can-move="<?php p(!empty($_['canMoveItems']) ? '1' : '0'); ?>">
                <div class="helpdesk-card__header">
                    <h2 class="helpdesk-card__title">
                        <?php p($l->t('comments_and_activity')); ?>
                        <span class="helpdesk-badge ticket-detail-neutral-badge"><?php p(count($_['comments'])); ?></span>
                    </h2>
                    <?php if (!empty($_['canMoveItems'])): ?>
                        <button type="button"
                            class="helpdesk-btn helpdesk-btn--secondary ticket-detail-select-toggle"
                            data-select-mode-toggle
                            aria-pressed="false">
                            <?php p($l->t('select_items')); ?>
                        </button>
                    <?php endif; ?>
                </div>

                <div class="helpdesk-card__body ticket-detail-comments-body">
                <?php if (empty($_['comments'])): ?>
                        <div class="helpdesk-empty ticket-detail-empty-comments">
                            <div class="helpdesk-empty__icon ticket-detail-empty-comments-icon-wrap">
                                <?php print_unescaped(IconCatalog::render('message-square', 'ticket-detail-empty-comments-icon')); ?>
                            </div>
                            <h3 class="helpdesk-empty__title ticket-detail-empty-comments-title"><?php p($l->t('no_comments_yet')); ?></h3>
                            <p class="helpdesk-empty__text"><?php p($l->t('be_first_to_comment')); ?></p>
                        </div>
                <?php else: ?>
                        <div class="ticket-detail-comments-list" data-comment-list>
                            <?php
                            $threadItems = is_array($_['threadItems'] ?? null) ? $_['threadItems'] : [];
                            $canMoveItems = !empty($_['canMoveItems']);
                            $index = 0;
                            foreach ($threadItems as $item):
                                if (($item['type'] ?? 'comment') === 'move'):
                                    $line = $item['data'];
                                    $cc = (int)($line['commentCount'] ?? 0);
                                    $ac = (int)($line['attachmentCount'] ?? 0);
                                    $counterpart = $line['counterpart'] ?? 'generic';
                                    $commentsText = $l->n('move_line_count_comments', 'move_line_count_comments_plural', $cc);
                                    $attachmentsText = $l->n('move_line_count_attachments', 'move_line_count_attachments_plural', $ac);
                                    if ($cc > 0 && $ac > 0) {
                                        $countText = $l->t('move_line_count_both', [$commentsText, $attachmentsText]);
                                    } elseif ($cc > 0) {
                                        $countText = $commentsText;
                                    } else {
                                        $countText = $attachmentsText;
                                    }
                            ?>
                                <div class="ticket-detail-system-line" role="note">
                                    <?php print_unescaped(IconCatalog::render('merge', 'ticket-detail-system-line__icon')); ?>
                                    <span class="ticket-detail-system-line__text">
                                        <?php if (($line['direction'] ?? '') === 'out'): ?>
                                            <?php p($l->t('move_line_out', [(string)($line['actorName'] ?? ''), $countText])); ?>
                                        <?php else: ?>
                                            <?php p($l->t('move_line_in', [(string)($line['actorName'] ?? ''), $countText])); ?>
                                        <?php endif; ?>
                                        <?php if (is_array($counterpart)): ?>
                                            <a class="ticket-detail-system-line__link" href="<?php p($counterpart['url']); ?>">
                                                #<?php p($counterpart['number']); ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="helpdesk-text-muted"><?php p($l->t('move_line_counterpart_generic')); ?></span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            <?php
                                continue;
                                endif;
                                $commentData = $item['data'];
                                $comment = $commentData['comment'];
                                $commentAttachments = $commentData['attachments'];
                                $isInternal = $comment->getIsInternal();
                                $isDeleted = !empty($commentData['deleted']);
                                $isEven = $index % 2 === 0;
                                $index++;
                                $boundAttachmentIds = array_map(static fn ($a): int => (int)$a->getId(), $commentAttachments);
                            ?>
                                <div class="ticket-detail-comment-item <?php p($isEven ? 'ticket-detail-comment-item--even' : 'ticket-detail-comment-item--odd'); ?> <?php if ($isInternal) p('ticket-detail-comment-item--internal'); ?> <?php if ($isDeleted) p('ticket-detail-comment-item--tombstone'); ?>"
                                     data-comment-id="<?php p((string)$comment->getId()); ?>"
                                     <?php if (!$isDeleted && $boundAttachmentIds !== []): ?>data-attachment-ids="<?php p(implode(',', $boundAttachmentIds)); ?>"<?php endif; ?>
                                     data-comment-internal="<?php p($isInternal ? '1' : '0'); ?>">
                                    <div class="ticket-detail-comment-row">
                                        <?php if ($canMoveItems && !$isDeleted): ?>
                                            <label class="ticket-detail-comment-select" data-comment-select hidden>
                                                <input type="checkbox"
                                                    class="ticket-detail-select-checkbox"
                                                    data-select-comment="<?php p((string)$comment->getId()); ?>"
                                                    aria-label="<?php p($l->t('select_comment_for_move_by', [
                                                        $comment->getAuthorName(),
                                                        $comment->getCreatedAt()->format('Y-m-d H:i'),
                                                    ])); ?>">
                                            </label>
                                        <?php endif; ?>
                                        <div class="ticket-detail-comment-avatar">
                                            <?php p(strtoupper(substr($comment->getAuthorName(), 0, 1))); ?>
                                        </div>
                                        <div class="ticket-detail-comment-main">
                                            <div class="ticket-detail-comment-meta">
                                                <strong class="ticket-detail-comment-author"><?php p($comment->getAuthorName()); ?></strong>
                                                <span class="helpdesk-text-muted ticket-detail-comment-time">
                                                    <?php
                                                    $commentAt = $comment->getCreatedAt();
                                                    p($localeFormat !== null
                                                        ? $localeFormat->formatDateTime($commentAt, 'medium', 'short', $l)
                                                        : $commentAt->format('Y-m-d H:i'));
                                                    ?>
                                                </span>
                                                <?php if ($isInternal): ?>
                                                    <span class="helpdesk-badge helpdesk-badge--priority-high">
                                                        <?php print_unescaped(IconCatalog::render('lock', 'ticket-detail-comment-private-icon')); ?>
                                                        <?php p($l->t('private')); ?>
                                                    </span>
                                                <?php endif; ?>
                                                <?php if (!empty($commentData['editedAt'])): ?>
                                                    <span class="ticket-detail-comment-edited helpdesk-text-muted" title="<?php
                                                        $editedAt = $commentData['editedAt'];
                                                        p($editedAt instanceof \DateTimeInterface
                                                            ? ($localeFormat !== null
                                                                ? $localeFormat->formatDateTime($editedAt, 'medium', 'short', $l)
                                                                : $editedAt->format('Y-m-d H:i'))
                                                            : '');
                                                    ?>">
                                                        <?php if (!empty($commentData['editedByName'])): ?>
                                                            <?php p($l->t('comment_edited_by', [(string)$commentData['editedByName']])); ?>
                                                        <?php else: ?>
                                                            <?php p($l->t('comment_edited')); ?>
                                                        <?php endif; ?>
                                                    </span>
                                                <?php endif; ?>
                                                <?php
                                                $movedFrom = $commentData['movedFrom'] ?? null;
                                                if ($movedFrom !== null):
                                                ?>
                                                    <span class="ticket-detail-comment-moved helpdesk-text-muted">
                                                        <?php print_unescaped(IconCatalog::render('merge', 'ticket-detail-comment-moved-icon')); ?>
                                                        <?php if (is_array($movedFrom)): ?>
                                                            <?php p($l->t('comment_moved_from')); ?>
                                                            <a class="ticket-detail-comment-moved-link" href="<?php p($movedFrom['url']); ?>">#<?php p($movedFrom['number']); ?></a>
                                                        <?php else: ?>
                                                            <?php p($l->t('comment_moved_from_generic')); ?>
                                                        <?php endif; ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($isDeleted): ?>
                                                <p class="ticket-detail-comment-tombstone helpdesk-text-muted">
                                                    <?php print_unescaped(IconCatalog::render('trash-2', 'ticket-detail-comment-tombstone-icon')); ?>
                                                    <?php if (!empty($commentData['deletedByName'])): ?>
                                                        <?php p($l->t('comment_tombstone_by', [(string)$commentData['deletedByName']])); ?>
                                                    <?php else: ?>
                                                        <?php p($l->t('comment_tombstone')); ?>
                                                    <?php endif; ?>
                                                </p>
                                            <?php else: ?>
                                            <p class="ticket-detail-comment-content" data-comment-content><?php p($comment->getContent()); ?></p>

                                            <?php if (!empty($commentAttachments)): ?>
                                                <div class="ticket-detail-comment-attachments <?php p($isEven ? 'ticket-detail-comment-attachments--even' : 'ticket-detail-comment-attachments--odd'); ?>">
                                                    <div class="helpdesk-text-muted ticket-detail-comment-attachments-label"><?php p($l->t('attachments_colon')); ?></div>
                                                    <div class="ticket-detail-comment-attachments-list">
                                                        <?php foreach ($commentAttachments as $attachment):
                                                            $attUrls = \OCA\Ticketcheck\Service\AttachmentDisplayHelper::buildUrls(
                                                                $_['urlGenerator'],
                                                                'ticketcheck.ticket.downloadAttachment',
                                                                ['ticketId' => $_['ticket']->getId(), 'attachmentId' => $attachment->getId()],
                                                                $attachment,
                                                            );
                                                            $downloadUrl = $attUrls['download'];
                                                            $previewUrl = $attUrls['preview'];
                                                            include __DIR__ . '/common/ticket-comment-attachment-item.php';
                                                        endforeach; ?>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php
                                        $hasMenu = !empty($commentData['canEdit'])
                                            || !empty($commentData['canDelete'])
                                            || !empty($commentData['toggleTarget'])
                                            || !empty($commentData['canPurge']);
                                        if ($hasMenu):
                                        ?>
                                        <div class="ticket-detail-comment-actions">
                                            <button type="button"
                                                class="ticket-detail-comment-kebab"
                                                data-comment-kebab
                                                aria-haspopup="menu"
                                                aria-expanded="false"
                                                aria-label="<?php p($l->t('comment_actions_by', [$comment->getAuthorName()])); ?>">
                                                <?php print_unescaped(IconCatalog::render('grip-vertical', 'ticket-detail-comment-kebab-icon')); ?>
                                            </button>
                                            <div class="ticket-detail-comment-menu" role="menu" hidden>
                                                <?php if (!empty($commentData['canEdit'])): ?>
                                                    <button type="button" role="menuitem" class="ticket-detail-comment-menu-item" data-comment-action="edit">
                                                        <?php p($l->t('comment_edit')); ?>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if (($commentData['toggleTarget'] ?? null) === 'internal'): ?>
                                                    <button type="button" role="menuitem" class="ticket-detail-comment-menu-item" data-comment-action="make-internal">
                                                        <?php p($l->t('comment_make_private')); ?>
                                                    </button>
                                                <?php elseif (($commentData['toggleTarget'] ?? null) === 'public'): ?>
                                                    <button type="button" role="menuitem" class="ticket-detail-comment-menu-item" data-comment-action="make-public">
                                                        <?php p($l->t('comment_make_public')); ?>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if (!empty($commentData['canDelete'])): ?>
                                                    <button type="button" role="menuitem" class="ticket-detail-comment-menu-item ticket-detail-comment-menu-item--danger" data-comment-action="delete">
                                                        <?php p($l->t('comment_delete')); ?>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if (!empty($commentData['canPurge'])): ?>
                                                    <button type="button" role="menuitem" class="ticket-detail-comment-menu-item ticket-detail-comment-menu-item--danger" data-comment-action="purge">
                                                        <?php p($l->t('comment_purge')); ?>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                <?php endif; ?>

                <?php if (!empty($_['canComment'])): ?>
                    <div class="ticket-detail-reply" role="region" aria-labelledby="ticket-detail-reply-title">
                        <h3 id="ticket-detail-reply-title" class="ticket-detail-reply__title"><?php p($l->t('add_comment')); ?></h3>
                        <p class="ticket-detail-reply__help helpdesk-text-muted"><?php p($l->t('portal_reply_section_help')); ?></p>
                        <form id="reply-form" class="tc-form" data-ticket-id="<?php p($_['ticket']->getId()); ?>"
                            data-ticket-number="<?php p($_['ticket']->getTicketNumber()); ?>"
                            data-customer-name="<?php p($_['ticket']->getCustomerName()); ?>"
                            data-customer-email="<?php p($_['ticket']->getCustomerEmail()); ?>"
                            data-title="<?php p($_['ticket']->getTitle()); ?>"
                            enctype="multipart/form-data"
                            novalidate>
                            <div id="reply-form-status"
                                class="helpdesk-alert ticket-detail-reply__status"
                                role="status"
                                aria-live="polite"
                                hidden></div>

                            <div class="helpdesk-form-group tc-field">
                                <label for="reply-content" class="helpdesk-form-label helpdesk-form-label--required">
                                    <?php p($l->t('Your Comment')); ?>
                                </label>
                                <textarea id="reply-content"
                                    name="content"
                                    rows="5"
                                    required
                                    aria-required="true"
                                    aria-describedby="reply-content-hint"
                                    placeholder="<?php p($l->t('type_comment_placeholder')); ?>"
                                    class="helpdesk-form-control"></textarea>
                                <span id="reply-content-hint" class="helpdesk-form-help"><?php p($l->t('comment_visible_to_customer')); ?></span>
                            </div>

                            <div class="helpdesk-form-group tc-field">
                                <label class="helpdesk-form-label" id="comment-attachments-heading" for="comment-attachments">
                                    <?php p($l->t('Attach Files (Optional)')); ?>
                                </label>
                                <?php if (!empty($_['filesAttachmentsAvailable'])): ?>
                                    <div class="tc-files-attach" data-tc-files-attach>
                                        <button type="button" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm" data-tc-files-attach-open data-ticket-id="<?php p((string)$_['ticket']->getId()); ?>"><?php p($l->t('attach_from_nextcloud_files')); ?></button>
                                        <span class="tc-files-attach__status helpdesk-text-muted" data-tc-files-attach-status role="status" aria-live="polite"></span>
                                    </div>
                                <?php endif; ?>
                                <div class="ticket-detail-upload-dropzone"
                                    data-attachment-dropzone="ticket-detail-reply"
                                    role="button"
                                    tabindex="0"
                                    aria-labelledby="comment-attachments-heading"
                                    aria-describedby="comment-attachments-help reply-files-status">
                                    <?php print_unescaped(IconCatalog::render('upload', 'ticket-detail-upload-dropzone-icon')); ?>
                                    <span class="ticket-detail-upload-dropzone-title"><?php p($l->t('Click to choose files')); ?></span>
                                    <span id="reply-files-status"
                                        class="ticket-detail-upload-dropzone-subtitle"
                                        data-reply-files-status
                                        role="status"
                                        aria-live="polite"><?php p($l->t('or_drag_drop_here')); ?></span>
                                </div>
                                <input type="file"
                                    id="comment-attachments"
                                    name="attachments[]"
                                    multiple
                                    accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.txt,.zip"
                                    class="ticket-detail-upload-hidden-input"
                                    aria-labelledby="comment-attachments-heading">
                                <span id="comment-attachments-help" class="helpdesk-form-help"><?php p($l->t('max_file_size_allowed')); ?></span>
                                <div id="comment-attachment-preview"
                                    class="ticket-detail-upload-preview"
                                    aria-live="polite"></div>
                            </div>

                            <?php if ($_['canCreateInternal']): ?>
                                <div class="helpdesk-form-group tc-field">
                                    <label class="helpdesk-form-checkbox" for="is-internal">
                                        <input type="checkbox" name="is_internal" id="is-internal" value="1">
                                        <span>
                                            <strong><?php p($l->t('private_note')); ?></strong> (<?php p($l->t('customer_wont_see_this')); ?>)
                                        </span>
                                    </label>
                                </div>
                            <?php endif; ?>

                            <div class="helpdesk-form-actions ticket-detail-form-actions-compact">
                                <button type="submit" class="helpdesk-btn helpdesk-btn--primary">
                                    <?php print_unescaped(IconCatalog::render('send')); ?>
                                    <?php p($l->t('add_comment')); ?>
                                </button>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
                </div>
            </div>

            </div><!-- ticket-detail-layout__main -->

            <aside class="ticket-detail-layout__aside ticket-detail-aside" aria-labelledby="ticket-detail-info-heading">
                <div class="helpdesk-card ticket-detail-section ticket-detail-aside-card">
                    <div class="helpdesk-card__header">
                        <h2 id="ticket-detail-info-heading" class="helpdesk-card__title"><?php p($l->t('ticket_information')); ?></h2>
                    </div>
                    <div class="helpdesk-card__body">
                        <div class="ticket-detail-info-grid">
                            <div>
                                <div class="helpdesk-text-muted ticket-detail-info-label"><?php p($l->t('Customer')); ?></div>
                                <?php if ($_['ticket']->getCustomerId() && !empty($_['isAdmin'])): ?>
                                    <a class="tc-link" href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.customer.show', ['id' => $_['ticket']->getCustomerId()])); ?>">
                                        <strong><?php p($_['ticket']->getCustomerName()); ?></strong>
                                    </a>
                                <?php else: ?>
                                    <strong><?php p($_['ticket']->getCustomerName()); ?></strong>
                                <?php endif; ?>
                            </div>
                            <div>
                                <div class="helpdesk-text-muted ticket-detail-info-label"><?php p($l->t('Email')); ?></div>
                                <a class="tc-link" href="mailto:<?php p($_['ticket']->getCustomerEmail()); ?>"><?php p($_['ticket']->getCustomerEmail()); ?></a>
                            </div>
                            <?php if (!empty($_['customerCanInvite'])): ?>
                                <div>
                                    <div class="helpdesk-text-muted ticket-detail-info-label"><?php p($l->t('portal_access')); ?></div>
                                    <button type="button" id="tc-invite-customer" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm"
                                        data-ticket-id="<?php p((int)$_['ticket']->getId()); ?>"
                                        data-invite-url="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.ticket.inviteCustomer', ['id' => (int)$_['ticket']->getId()])); ?>"
                                        aria-describedby="tc-invite-help">
                                        <?php p($l->t('invite_to_portal')); ?>
                                    </button>
                                    <div id="tc-invite-help" class="helpdesk-form-help"><?php p($l->t('invite_to_portal_help')); ?></div>
                                </div>
                            <?php endif; ?>
                            <?php if ($_['project']): ?>
                                <div>
                                    <div class="helpdesk-text-muted ticket-detail-info-label"><?php p($l->t('Project')); ?></div>
                                    <a class="tc-link" href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.project.show', ['id' => $_['project']['id']])); ?>">
                                        <?php p($_['project']['name']); ?>
                                    </a>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($_['invoicingCheckReceivablesUrl'])): ?>
                                <div>
                                    <div class="helpdesk-text-muted ticket-detail-info-label"><?php p($l->t('Invoicing')); ?></div>
                                    <a class="tc-link helpdesk-btn helpdesk-btn--secondary"
                                        href="<?php p($_['invoicingCheckReceivablesUrl']); ?>"
                                        aria-label="<?php p($l->t('Open receivables in the invoicing app')); ?>">
                                        <?php p($l->t('Open receivables')); ?>
                                    </a>
                                </div>
                            <?php endif; ?>
                            <div>
                                <div class="helpdesk-text-muted ticket-detail-info-label"><?php p($l->t('Category')); ?></div>
                                <strong><?php
                                    $catKey = strtolower((string)$_['ticket']->getCategory());
                                    $catMap = is_array($_['categoryLabelMap'] ?? null) ? $_['categoryLabelMap'] : [];
                                    p($catMap[$catKey] ?? $catKey);
                                ?></strong>
                            </div>
                            <?php $tcResPairs = is_array($_['ticketResources'] ?? null) ? $_['ticketResources'] : []; ?>
                            <?php if ($tcResPairs !== []): ?>
                            <div>
                                <div class="helpdesk-text-muted ticket-detail-info-label"><?php p($l->t('resources')); ?></div>
                                <div class="tc-resource-chips">
                                    <?php foreach ($tcResPairs as $rp): ?>
                                        <span class="tc-resource-chip<?php if (empty($rp['enabled'])) p(' tc-resource-chip--disabled'); ?>">
                                            <?php p($rp['label']); ?><?php if (empty($rp['enabled'])) p(' (' . $l->t('disabled_label') . ')'); ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            <div>
                                <div class="helpdesk-text-muted ticket-detail-info-label"><?php p($l->t('Created')); ?></div>
                                <strong><?php
                                    $createdAt = $_['ticket']->getCreatedAt();
                                    p($localeFormat !== null
                                        ? $localeFormat->formatDateTime($createdAt, 'medium', 'short', $l)
                                        : $createdAt->format('Y-m-d H:i'));
                                ?></strong>
                            </div>
                            <div>
                                <div class="helpdesk-text-muted ticket-detail-info-label"><?php p($l->t('last_updated')); ?></div>
                                <strong><?php
                                    $updatedAt = $_['ticket']->getUpdatedAt();
                                    p($localeFormat !== null
                                        ? $localeFormat->formatDateTime($updatedAt, 'medium', 'short', $l)
                                        : $updatedAt->format('Y-m-d H:i'));
                                ?></strong>
                            </div>
                        </div>
                    </div>
                </div>
            </aside>

            </div><!-- ticket-detail-layout -->

<?php if ($_['canEdit']): ?>
<!-- Merge ticket dialog -->
<dialog id="merge-ticket-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="merge-dialog-title" aria-describedby="merge-dialog-desc">
    <h2 id="merge-dialog-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('merge_into_another_ticket')); ?></h2>
    <p id="merge-dialog-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('merge_dialog_description')); ?></p>
    <form id="merge-ticket-form" method="dialog" novalidate>
        <div class="helpdesk-form-group tc-entity-search-picker tc-ticket-search-picker ticket-detail-dialog-picker">
            <label for="merge-target-input" id="merge-target-label" class="helpdesk-form-label"><?php p($l->t('merge_target_search_label')); ?></label>
            <div class="tc-entity-search-picker__shell">
                <span class="tc-entity-search-picker__leading" aria-hidden="true">
                    <?php print_unescaped(IconCatalog::render('search', 'tc-entity-search-picker__icon')); ?>
                </span>
                <input type="search"
                    id="merge-target-input"
                    class="tc-entity-search-picker__input"
                    placeholder="<?php p($l->t('merge_target_placeholder')); ?>"
                    autocomplete="off"
                    role="combobox"
                    aria-autocomplete="list"
                    aria-expanded="false"
                    aria-controls="merge-target-results"
                    aria-describedby="merge-target-help merge-target-status"
                    aria-required="true">
                <button type="button"
                    class="tc-entity-search-picker__clear"
                    data-tc-ticket-picker-clear
                    hidden
                    aria-label="<?php p($l->t('clear_selection')); ?>">
                    <?php print_unescaped(IconCatalog::render('x', 'tc-entity-search-picker__icon')); ?>
                </button>
            </div>
            <input type="hidden" id="merge-target-id" value="">
            <p id="merge-target-help" class="helpdesk-form-help tc-entity-search-picker__help"><?php p($l->t('merge_target_help')); ?></p>
            <p id="merge-target-status" class="tc-entity-search-picker__status ticket-detail-merge-status" role="status" aria-live="polite" aria-atomic="true" hidden></p>
            <div id="merge-target-results" class="tc-entity-search-picker__results ticket-detail-merge-results" role="listbox" aria-label="<?php p($l->t('merge_target_results')); ?>" hidden></div>
            <div id="merge-target-selection" class="ticket-detail-merge-selection" hidden aria-live="polite">
                <div class="ticket-detail-merge-selection__card">
                    <span id="merge-target-selection-number" class="ticket-detail-merge-option__number"></span>
                    <strong id="merge-target-selection-title" class="ticket-detail-merge-option__title"></strong>
                    <span id="merge-target-selection-meta" class="ticket-detail-merge-option__meta"></span>
                </div>
            </div>
        </div>
        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
            <button type="button" class="helpdesk-btn helpdesk-btn--ghost" id="merge-dialog-cancel"><?php p($l->t('cancel_button')); ?></button>
            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="merge-dialog-submit" disabled><?php p($l->t('merge')); ?></button>
        </div>
    </form>
</dialog>

<!-- Split ticket dialog -->
<dialog id="split-ticket-dialog" class="helpdesk-dialog ticket-detail-dialog ticket-detail-dialog--wide" aria-labelledby="split-dialog-title" aria-describedby="split-dialog-desc">
    <h2 id="split-dialog-title" class="helpdesk-dialog__title"><?php p($l->t('split_dialog_title')); ?></h2>
    <p id="split-dialog-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('split_dialog_description')); ?></p>
    <form id="split-ticket-form" method="dialog">
        <div id="split-tickets-container"></div>
        <button type="button" class="helpdesk-btn helpdesk-btn--ghost" id="split-add-another"><?php p($l->t('split_add_another')); ?></button>
        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
            <button type="button" class="helpdesk-btn helpdesk-btn--ghost" id="split-dialog-cancel"><?php p($l->t('cancel_button')); ?></button>
            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="split-dialog-submit"><?php p($l->t('split_ticket')); ?></button>
        </div>
    </form>
</dialog>

<!-- Add link dialog -->
<dialog id="add-link-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="add-link-title" aria-describedby="add-link-dialog-desc">
    <h2 id="add-link-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('add_link')); ?></h2>
    <p id="add-link-dialog-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('add_link_dialog_description')); ?></p>
    <form id="add-link-form" method="dialog" novalidate>
        <div class="helpdesk-form-group tc-entity-search-picker tc-ticket-search-picker">
                <label for="add-link-target-input" class="helpdesk-form-label"><?php p($l->t('link_target_search_label')); ?></label>
                <div class="tc-entity-search-picker__shell">
                    <span class="tc-entity-search-picker__leading" aria-hidden="true">
                        <?php print_unescaped(IconCatalog::render('search', 'tc-entity-search-picker__icon')); ?>
                    </span>
                    <input type="search"
                        id="add-link-target-input"
                        class="tc-entity-search-picker__input"
                        placeholder="<?php p($l->t('link_target_placeholder')); ?>"
                        autocomplete="off"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-expanded="false"
                        aria-controls="add-link-target-results"
                        aria-describedby="add-link-target-help add-link-target-status"
                        aria-required="true">
                    <button type="button"
                        class="tc-entity-search-picker__clear"
                        data-tc-ticket-picker-clear
                        hidden
                        aria-label="<?php p($l->t('clear_selection')); ?>">
                        <?php print_unescaped(IconCatalog::render('x', 'tc-entity-search-picker__icon')); ?>
                    </button>
                </div>
                <input type="hidden" id="add-link-target-id" value="">
                <p id="add-link-target-help" class="helpdesk-form-help tc-entity-search-picker__help"><?php p($l->t('link_target_help')); ?></p>
                <p id="add-link-target-status" class="tc-entity-search-picker__status ticket-detail-merge-status" role="status" aria-live="polite" aria-atomic="true" hidden></p>
                <div id="add-link-target-results" class="tc-entity-search-picker__results ticket-detail-merge-results" role="listbox" aria-label="<?php p($l->t('link_target_results')); ?>" hidden></div>
                <div id="add-link-target-selection" class="ticket-detail-merge-selection" hidden aria-live="polite">
                    <span class="ticket-detail-merge-selection-label"><?php p($l->t('selected_link_target')); ?></span>
                    <div class="ticket-detail-merge-selection__card">
                        <span id="add-link-target-selection-number" class="ticket-detail-merge-option__number"></span>
                        <strong id="add-link-target-selection-title" class="ticket-detail-merge-option__title"></strong>
                        <span id="add-link-target-selection-meta" class="ticket-detail-merge-option__meta"></span>
                    </div>
                </div>
            </div>
        <div class="helpdesk-form-group">
            <label for="add-link-type" class="helpdesk-form-label"><?php p($l->t('Link type')); ?></label>
            <select id="add-link-type" class="helpdesk-form-control">
                <option value="related"><?php p($l->t('link_type_related')); ?></option>
                <option value="blocks"><?php p($l->t('link_type_blocks')); ?></option>
                <option value="blocked_by"><?php p($l->t('link_type_blocked_by')); ?></option>
            </select>
            <p class="helpdesk-form-help"><?php p($l->t('link_type_help')); ?></p>
        </div>
        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
            <button type="button" class="helpdesk-btn helpdesk-btn--ghost" id="add-link-cancel"><?php p($l->t('cancel_button')); ?></button>
            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="add-link-submit" disabled><?php p($l->t('add_link')); ?></button>
        </div>
    </form>
</dialog>

<!-- Add watcher dialog -->
<dialog id="add-watcher-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="add-watcher-title" aria-describedby="add-watcher-dialog-desc">
    <h2 id="add-watcher-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('add_watcher')); ?></h2>
    <p id="add-watcher-dialog-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('add_watcher_dialog_description')); ?></p>
    <form id="add-watcher-form" method="dialog" novalidate>
        <div class="helpdesk-form-group tc-select-combobox ticket-detail-dialog-picker">
            <label for="add-watcher-search-input" class="helpdesk-form-label"><?php p($l->t('watcher_search_label')); ?></label>
            <input type="search"
                id="add-watcher-search-input"
                class="helpdesk-form-control"
                placeholder="<?php p($l->t('watcher_search_placeholder')); ?>"
                autocomplete="off"
                aria-controls="add-watcher-search-results"
                aria-expanded="false"
                aria-autocomplete="list"
                aria-describedby="add-watcher-search-help add-watcher-search-status"
                aria-required="true">
            <p id="add-watcher-search-help" class="helpdesk-form-help"><?php p($l->t('user_search_help')); ?></p>
            <p id="add-watcher-search-status" class="tc-select-combobox__status" role="status" aria-live="polite" aria-atomic="true" hidden></p>
            <select id="add-watcher-user-id" class="tc-select-combobox__native" tabindex="-1" aria-hidden="true">
                <option value=""><?php p($l->t('select_user_placeholder')); ?></option>
                <?php if (!empty($_['availableAgents'])): ?>
                    <?php foreach ($_['availableAgents'] as $agent): ?>
                        <option value="<?php p($agent['user_id']); ?>"><?php p($agent['user_name']); ?></option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
            <div id="add-watcher-search-results" class="tc-select-combobox__results" role="listbox" aria-label="<?php p($l->t('add_watcher')); ?>" hidden></div>
        </div>
        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
            <button type="button" class="helpdesk-btn helpdesk-btn--secondary" id="add-watcher-cancel"><?php p($l->t('cancel_button')); ?></button>
            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="add-watcher-submit" disabled><?php p($l->t('add_watcher')); ?></button>
        </div>
    </form>
</dialog>

<!-- Add co-assignee dialog -->
<dialog id="add-coassignee-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="add-coassignee-title" aria-describedby="add-coassignee-dialog-desc">
    <h2 id="add-coassignee-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('add_co_assignee')); ?></h2>
    <p id="add-coassignee-dialog-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('add_coassignee_dialog_description')); ?></p>
    <form id="add-coassignee-form" method="dialog" novalidate>
        <div class="helpdesk-form-group tc-select-combobox ticket-detail-dialog-picker">
            <label for="add-coassignee-search-input" class="helpdesk-form-label"><?php p($l->t('coassignee_search_label')); ?></label>
            <input type="search"
                id="add-coassignee-search-input"
                class="helpdesk-form-control"
                placeholder="<?php p($l->t('assignee_search_placeholder')); ?>"
                autocomplete="off"
                aria-controls="add-coassignee-search-results"
                aria-expanded="false"
                aria-autocomplete="list"
                aria-describedby="add-coassignee-search-help add-coassignee-search-status"
                aria-required="true">
            <p id="add-coassignee-search-help" class="helpdesk-form-help"><?php p($l->t('user_search_help')); ?></p>
            <p id="add-coassignee-search-status" class="tc-select-combobox__status" role="status" aria-live="polite" aria-atomic="true" hidden></p>
            <select id="add-coassignee-user-id" class="tc-select-combobox__native" tabindex="-1" aria-hidden="true">
                <option value=""><?php p($l->t('select_user_placeholder')); ?></option>
                <?php if (!empty($_['availableAgents'])): ?>
                    <?php foreach ($_['availableAgents'] as $agent): ?>
                        <option value="<?php p($agent['user_id']); ?>"><?php p($agent['user_name']); ?></option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
            <div id="add-coassignee-search-results" class="tc-select-combobox__results" role="listbox" aria-label="<?php p($l->t('add_co_assignee')); ?>" hidden></div>
        </div>
        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
            <button type="button" class="helpdesk-btn helpdesk-btn--secondary" id="add-coassignee-cancel"><?php p($l->t('cancel_button')); ?></button>
            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="add-coassignee-submit" disabled><?php p($l->t('add_co_assignee')); ?></button>
        </div>
    </form>
</dialog>

<!-- Assign team dialog -->
<dialog id="add-team-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="add-team-title" aria-describedby="add-team-dialog-desc">
    <h2 id="add-team-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('assign_team')); ?></h2>
    <p id="add-team-dialog-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('assign_team_dialog_description')); ?></p>
    <form id="add-team-form" method="dialog" novalidate>
        <div class="helpdesk-form-group ticket-detail-dialog-picker">
            <label for="add-team-group-id" class="helpdesk-form-label"><?php p($l->t('team_select_label')); ?></label>
            <select id="add-team-group-id" class="helpdesk-form-control" aria-required="true">
                <option value=""><?php p($l->t('team_loading')); ?></option>
            </select>
            <p id="add-team-status" class="tc-select-combobox__status" role="status" aria-live="polite" aria-atomic="true" hidden></p>
        </div>
        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
            <button type="button" class="helpdesk-btn helpdesk-btn--secondary" id="add-team-cancel"><?php p($l->t('cancel_button')); ?></button>
            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="add-team-submit" disabled><?php p($l->t('assign_team')); ?></button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php if (!empty($_['canMoveItems']) || !empty($_['comments'])): ?>
<!-- Edit comment dialog -->
<dialog id="comment-edit-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="comment-edit-title">
    <h2 id="comment-edit-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('comment_edit_dialog_title')); ?></h2>
    <form id="comment-edit-form" class="tc-form" method="dialog" novalidate>
        <input type="hidden" id="comment-edit-id" value="">
        <div class="helpdesk-form-group tc-field">
            <label for="comment-edit-content" class="helpdesk-form-label helpdesk-form-label--required">
                <?php p($l->t('Your Comment')); ?>
            </label>
            <textarea id="comment-edit-content"
                rows="5"
                required
                aria-required="true"
                maxlength="<?php p((string)($_['maxCommentChars'] ?? 10000)); ?>"
                aria-describedby="comment-edit-status"
                class="helpdesk-form-control"></textarea>
            <span class="tc-field-error" id="comment-edit-field-error" data-field-error="content" hidden></span>
        </div>
        <div id="comment-edit-status" class="helpdesk-alert ticket-detail-dialog-status" role="status" aria-live="polite" hidden></div>
        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
            <button type="button" class="helpdesk-btn helpdesk-btn--secondary" id="comment-edit-cancel"><?php p($l->t('cancel_button')); ?></button>
            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="comment-edit-submit"><?php p($l->t('save_button')); ?></button>
        </div>
    </form>
</dialog>

<!-- Delete comment confirm -->
<dialog id="comment-delete-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="comment-delete-title" aria-describedby="comment-delete-desc">
    <h2 id="comment-delete-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('comment_delete_dialog_title')); ?></h2>
    <p id="comment-delete-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('comment_delete_dialog_desc')); ?></p>
    <p id="comment-delete-attachment-note" class="helpdesk-alert ticket-detail-dialog-warning" role="note" hidden></p>
    <div class="helpdesk-form-actions ticket-detail-dialog-actions">
        <button type="button" class="helpdesk-btn helpdesk-btn--secondary" id="comment-delete-cancel"><?php p($l->t('cancel_button')); ?></button>
        <button type="button" class="helpdesk-btn helpdesk-btn--primary helpdesk-btn--danger" id="comment-delete-confirm"><?php p($l->t('comment_delete')); ?></button>
    </div>
</dialog>

<!-- Purge comment confirm (admin only) -->
<dialog id="comment-purge-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="comment-purge-title" aria-describedby="comment-purge-desc">
    <h2 id="comment-purge-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('comment_purge_dialog_title')); ?></h2>
    <p id="comment-purge-desc" class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('comment_purge_dialog_desc')); ?></p>
    <div class="helpdesk-form-actions ticket-detail-dialog-actions">
        <button type="button" class="helpdesk-btn helpdesk-btn--secondary" id="comment-purge-cancel"><?php p($l->t('cancel_button')); ?></button>
        <button type="button" class="helpdesk-btn helpdesk-btn--primary helpdesk-btn--danger" id="comment-purge-confirm"><?php p($l->t('comment_purge')); ?></button>
    </div>
</dialog>
<?php endif; ?>

<?php if (!empty($_['canMoveItems'])): ?>
<!-- Select-mode sticky action bar -->
<div class="ticket-detail-select-bar" data-select-bar hidden role="region" aria-label="<?php p($l->t('move_selection_bar')); ?>">
    <span class="ticket-detail-select-bar__count" data-select-count role="status" aria-live="polite">
        <?php p($l->n('move_selected_count', 'move_selected_count_plural', 0)); ?>
    </span>
    <div class="ticket-detail-select-bar__actions">
        <button type="button" class="helpdesk-btn helpdesk-btn--secondary" data-select-cancel>
            <?php p($l->t('cancel_button')); ?>
        </button>
        <button type="button" class="helpdesk-btn helpdesk-btn--primary" data-select-move disabled>
            <?php p($l->n('move_items_button', 'move_items_button_plural', 0)); ?>
        </button>
    </div>
</div>

<!-- Move items dialog -->
<dialog id="comment-move-dialog" class="helpdesk-dialog ticket-detail-dialog ticket-detail-move-dialog" aria-labelledby="comment-move-title">
    <h2 id="comment-move-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('move_dialog_title')); ?></h2>
    <p id="comment-move-recap" class="helpdesk-text-muted ticket-detail-dialog-desc" data-move-recap></p>
    <form id="comment-move-form" method="dialog" novalidate>
        <div class="helpdesk-form-group tc-entity-search-picker tc-ticket-search-picker" data-move-picker-root>
            <label for="move-target-search-input" class="helpdesk-form-label helpdesk-form-label--required">
                <?php p($l->t('move_target_label')); ?>
            </label>
            <input type="search"
                id="move-target-search-input"
                class="helpdesk-form-control"
                placeholder="<?php p($l->t('move_target_placeholder')); ?>"
                autocomplete="off"
                aria-controls="move-target-search-results"
                aria-expanded="false"
                aria-autocomplete="list"
                aria-describedby="move-target-search-status">
            <input type="hidden" id="move-target-ticket-id">
            <p id="move-target-search-status" class="tc-select-combobox__status" role="status" aria-live="polite" aria-atomic="true" hidden></p>
            <div id="move-target-search-results" class="tc-select-combobox__results" role="listbox" aria-label="<?php p($l->t('move_target_label')); ?>" hidden></div>
            <p class="helpdesk-form-help"><?php p($l->t('move_target_help')); ?></p>
        </div>
        <div id="comment-move-status" class="helpdesk-alert ticket-detail-dialog-status" role="alert" aria-live="assertive" hidden></div>
        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
            <button type="button" class="helpdesk-btn helpdesk-btn--secondary" id="comment-move-cancel"><?php p($l->t('cancel_button')); ?></button>
            <button type="submit" class="helpdesk-btn helpdesk-btn--primary" id="comment-move-submit" disabled><?php p($l->t('move_confirm_button')); ?></button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php include __DIR__ . '/common/page-end.php'; ?>
