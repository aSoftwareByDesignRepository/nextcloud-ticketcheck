<?php

/**
 * Ticket list template - Enhanced filters and better visual hierarchy
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

use OCA\Ticketcheck\Service\IconCatalog;

/** @var \OCP\IUser|null $currentUser */
$currentUser = $_['currentUser'] ?? null;
$currentUserId = $currentUser ? $currentUser->getUID() : null;

/** @var \OCP\IL10N $l */
$l = $_['l'];
/** @var \OCA\Ticketcheck\Service\LocaleFormatService|null $localeFormat */
$localeFormat = $_['localeFormat'] ?? null;

// #41: the table + mobile card mirror now live in ONE shared partial
// (templates/common/tickets-table.php). TicketController builds these maps
// in buildTicketListTemplateParams(); normalize them here so the partial's
// data contract is explicit and type-safe. The literal map names are also
// pinned by tests/js/category-render-sites.test.mjs and
// tests/Unit/RawIdentifierRenderContractTest.php.
$_['assigneeNameMap'] = is_array($_['assigneeNameMap'] ?? null) ? $_['assigneeNameMap'] : [];
$_['coAssigneeMap'] = is_array($_['coAssigneeMap'] ?? null) ? $_['coAssigneeMap'] : [];
$_['statusLabelMap'] = is_array($_['statusLabelMap'] ?? null) ? $_['statusLabelMap'] : [];
$_['categoryLabelMap'] = is_array($_['categoryLabelMap'] ?? null) ? $_['categoryLabelMap'] : [];
$_['ticketResourceMap'] = is_array($_['ticketResourceMap'] ?? null) ? $_['ticketResourceMap'] : [];

// Shared-partial toggles: /tickets keeps the full bulk-select list with
// every column, row-click navigation and the tickets table/card hooks.
$_['showSelect'] = true;
$_['showProject'] = false;
$_['showRequester'] = true;
$_['showCreated'] = true;
$_['showCategory'] = true;
$_['showStatus'] = true;
$_['showPriority'] = true;
$_['showAssignee'] = true;
$_['showActions'] = true;
$_['showDescription'] = true;
$_['showColgroup'] = true;
$_['rowClickable'] = true;
$_['tableExtraClass'] = 'tc-tickets-table';
$_['cardsExtraClass'] = '';
$_['rowExtraClass'] = '';
$_['cardExtraClass'] = '';
$_['tableCaption'] = $l->t('tickets_list_section');
$_['cardsAriaLabel'] = $l->t('tickets_list_section');
?>

<?php include __DIR__ . '/common/page-start.php'; ?>

<?php include __DIR__ . '/common/tickets-filters.php'; ?>

            <section class="tc-section" aria-labelledby="tickets-list-heading">
                <h2 id="tickets-list-heading" class="tc-sr-only"><?php p($l->t('tickets_list_section')); ?></h2>

            <?php
            $ticketCount = count($_['tickets']);
            include __DIR__ . '/common/tickets-list-bar.php';
            ?>

            <!-- Ticket List -->
            <?php if (empty($_['tickets'])): ?>
                <div class="tc-empty helpdesk-empty tc-tickets-empty"
                    role="region"
                    aria-labelledby="tickets-empty-title">
                    <div class="helpdesk-empty__icon" aria-hidden="true">
                        <?php print_unescaped(IconCatalog::render('file-text')); ?>
                    </div>
                    <h3 id="tickets-empty-title" class="helpdesk-empty__title"><?php p($l->t('no_tickets_found')); ?></h3>
                    <p class="helpdesk-empty__text">
                        <?php if ($ticketsListHasActiveFilters): ?>
                            <?php p($l->t('try_adjusting_filters_or_create_ticket')); ?>
                        <?php else: ?>
                            <?php p($l->t('create_first_ticket_to_get_started')); ?>
                        <?php endif; ?>
                    </p>
                    <div class="tc-tickets-empty__actions">
                        <?php if (!array_key_exists('canCreateTicket', $_) || !empty($_['canCreateTicket'])): ?>
                        <a href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.ticket.create')); ?>"
                            class="helpdesk-btn helpdesk-btn--primary helpdesk-btn--lg">
                            <?php p($l->t('create_first_ticket')); ?>
                        </a>
                        <?php endif; ?>
                        <?php if ($ticketsListHasActiveFilters): ?>
                            <a href="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.ticket.index')); ?>"
                                class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--lg">
                                <?php p($l->t('clear_filters')); ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div id="bulk-actions-bar"
                    class="tc-bulk-bar"
                    role="region"
                    aria-label="<?php p($l->t('bulk_actions')); ?>"
                    hidden>
                    <p class="tc-bulk-bar__summary" id="bulk-selection-summary">
                        <span id="selected-count">0</span>
                        <?php p($l->t('tickets_selected')); ?>
                    </p>
                    <p id="bulk-export-hint" class="tc-sr-only"><?php p($l->t('export_bulk_selected_hint')); ?></p>
                    <div class="tc-bulk-bar__actions" role="group" aria-label="<?php p($l->t('bulk_actions')); ?>">
                        <button type="button" id="bulk-assign" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm">
                            <?php p($l->t('assign')); ?>
                        </button>
                        <button type="button" id="bulk-coassign" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm">
                            <?php p($l->t('add_co_assignee')); ?>
                        </button>
                        <button type="button" id="bulk-priority" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm">
                            <?php p($l->t('priority')); ?>
                        </button>
                        <button type="button" id="bulk-status" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm">
                            <?php p($l->t('status')); ?>
                        </button>
                        <button type="button" id="bulk-close" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm">
                            <?php p($l->t('close')); ?>
                        </button>
                        <?php if (!empty($_['canExportData'])): ?>
                            <button type="button"
                                id="bulk-export"
                                class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm"
                                data-tc-bulk-export
                                aria-describedby="bulk-export-hint">
                                <?php p($l->t('export_bulk_selected')); ?>
                            </button>
                        <?php endif; ?>
                        <?php if (!empty($_['canBulkDelete'])): ?>
                            <button type="button" id="bulk-delete" class="helpdesk-btn helpdesk-btn--danger helpdesk-btn--sm">
                                <?php p($l->t('delete')); ?>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="helpdesk-ticket-list__toolbar helpdesk-mb-sm">
                    <label class="helpdesk-form-checkbox helpdesk-ticket-list__select-all" for="select-all-tickets">
                        <input type="checkbox" id="select-all-tickets">
                        <span><?php p($l->t('select_all_tickets')); ?></span>
                    </label>
                </div>

                <div class="tc-tickets-list">
                    <?php include __DIR__ . '/common/tickets-table.php'; ?>
                </div>
            <?php endif; ?>

            </section>

<?php include __DIR__ . '/common/page-end.php'; ?>