<?php

/**
 * Ticket kanban board
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

use OCA\Ticketcheck\Service\IconCatalog;

/** @var \OCP\IL10N $l */
$l = $_['l'];
/** @var \OCA\Ticketcheck\Service\LocaleFormatService|null $localeFormat */
$localeFormat = $_['localeFormat'] ?? null;

// Dynamic category labels (TicketCategoryService::labelMap()); unknown
// keys render as the raw key — never a stale l10n guess.
$categoryLabelMap = is_array($_['categoryLabelMap'] ?? null) ? $_['categoryLabelMap'] : [];
$categoryLabel = static function (?string $key) use ($categoryLabelMap): string {
	$key = strtolower((string)$key);
	return $categoryLabelMap[$key] ?? $key;
};
$tickets = $_['tickets'] ?? [];
$statusCatalog = is_array($_['statusCatalog'] ?? null) ? $_['statusCatalog'] : [];
$statusOptions = is_array($_['statusOptions'] ?? null) ? $_['statusOptions'] : [];
$statusLabelMap = is_array($_['statusLabelMap'] ?? null) ? $_['statusLabelMap'] : [];
if ($statusOptions === []) {
    $statusOptions = [
        ['key' => 'new', 'label' => $l->t('status_new'), 'stateClass' => 'open', 'enabled' => true],
        ['key' => 'in_progress', 'label' => $l->t('status_in_progress'), 'stateClass' => 'open', 'enabled' => true],
        ['key' => 'waiting', 'label' => $l->t('status_waiting'), 'stateClass' => 'waiting', 'enabled' => true],
        ['key' => 'done', 'label' => $l->t('status_done'), 'stateClass' => 'closed', 'enabled' => true],
    ];
}
foreach ($statusOptions as $opt) {
    $k = (string)($opt['key'] ?? '');
    if ($k !== '' && !isset($statusLabelMap[$k])) { $statusLabelMap[$k] = (string)($opt['label'] ?? $k); }
}
$legacyAlias = static fn(string $s): string => match(strtolower(trim($s))) {
    'open' => 'new', 'working', 'inprogress' => 'in_progress', 'waiting_customer' => 'waiting', 'resolved', 'closed' => 'done', default => strtolower(trim($s)),
};
$columns = [];
$columnMeta = [];
foreach ($statusOptions as $opt) {
    $k = (string)($opt['key'] ?? '');
    if ($k === '') continue;
    $columns[$k] = [];
    $columnMeta[$k] = $opt;
}
// Keep unknown/disabled statuses with tickets as archival columns.
foreach ($tickets as $ticket) {
    $status = $legacyAlias((string)$ticket->getStatus());
    if (!isset($columns[$status])) {
        $columns[$status] = [];
        $columnMeta[$status] = ['key' => $status, 'label' => $statusLabelMap[$status] ?? $status, 'stateClass' => 'open', 'enabled' => false, 'archived' => true];
    }
    $columns[$status][] = $ticket;
}
// Hide empty disabled/archived columns
foreach ($columns as $k => $items) {
    $meta = $columnMeta[$k] ?? [];
    $enabled = !empty($meta['enabled']);
    $archived = !empty($meta['archived']);
    if (!$enabled && $items === [] && $k !== '') {
        unset($columns[$k], $columnMeta[$k]);
    }
}

$priorityBadgeClass = static function (string $priority): string {
    return match ($priority) {
        'urgent' => 'tc-badge--critical',
        'high' => 'tc-badge--warning',
        'low' => 'tc-badge--muted',
        default => 'tc-badge--default',
    };
};

$statusBadgeClass = static function (string $status): string {
    if (in_array($status, ['working', 'open', 'in_progress'], true)) {
        return 'helpdesk-badge helpdesk-badge--in-progress';
    }
    if (in_array($status, ['resolved', 'closed', 'done'], true)) {
        return 'helpdesk-badge helpdesk-badge--done';
    }
    if ($status === 'waiting') {
        return 'helpdesk-badge helpdesk-badge--waiting';
    }

    return 'helpdesk-badge helpdesk-badge--new';
};

$kanbanColumnClass = static function (string $columnStatus, array $meta = []): string {
    $state = (string)($meta['stateClass'] ?? 'open');
    $class = 'tc-kanban__column tc-kanban__column--state-' . preg_replace('/[^a-z-]/', '', $state);
    if (in_array($columnStatus, ['new','in_progress','waiting','done'], true)) {
        $class .= ' tc-kanban__column--' . str_replace('_', '-', $columnStatus);
    }
    if (empty($meta['enabled']) || !empty($meta['archived'])) {
        $class .= ' tc-kanban__column--archived';
    }
    return $class;
};

// #42 collapsed Done rail: when done/closed tickets are hidden
// (hide_done=1, the controller default) a closed column that currently
// holds ZERO tickets renders as a slim drop rail instead of a full empty
// column. The column element, its h2, count node and cards list all stay
// in the DOM so kanban-dnd.js drop/count hooks keep working. A closed
// column that actually contains tickets (e.g. the status=done filter,
// where the controller does not exclude done rows) renders unchanged.
$kanbanHideDone = (string)($_['currentFilters']['hide_done'] ?? '1') !== '0';
$kanbanRailColumns = [];
if ($kanbanHideDone) {
    foreach ($columns as $railStatus => $railItems) {
        $railMeta = $columnMeta[$railStatus] ?? [];
        $railIsClosed = $railStatus === 'done'
            || ((string)($railMeta['stateClass'] ?? '') === 'closed');
        if ($railIsClosed && $railItems === []) {
            $kanbanRailColumns[$railStatus] = true;
        }
    }
}
$kanbanHasRail = $kanbanRailColumns !== [];
?>

<?php include __DIR__ . '/common/page-start.php'; ?>

<?php include __DIR__ . '/common/tickets-filters.php'; ?>

            <?php
            $ticketCount = count($tickets);
            include __DIR__ . '/common/tickets-list-bar.php';

            // #42: real GET URL that brings done tickets back, preserving the
            // active filters. Reuses the view-toggle query builder when the
            // shared partial has defined it (it is included just above); the
            // whole currentFilters map is passed as overrides so keys the
            // view-toggle subset does not list (resource, team, ...) survive,
            // with hide_done=0 forced last. The fallback keeps the link
            // functional if include order ever changes.
            $kanbanShowDoneQuery = [];
            foreach ((array)($_['currentFilters'] ?? []) as $kanbanFilterKey => $kanbanFilterValue) {
                if (is_string($kanbanFilterKey) && $kanbanFilterValue !== null && $kanbanFilterValue !== '') {
                    $kanbanShowDoneQuery[$kanbanFilterKey] = (string)$kanbanFilterValue;
                }
            }
            $kanbanShowDoneQuery['hide_done'] = '0';
            if (is_callable($ticketViewLink ?? null)) {
                $kanbanShowDoneUrl = $ticketViewLink('ticketcheck.ticket.kanban', $kanbanShowDoneQuery);
            } else {
                $kanbanShowDoneUrl = $_['urlGenerator']->linkToRoute('ticketcheck.ticket.kanban')
                    . '?' . http_build_query($kanbanShowDoneQuery, '', '&', PHP_QUERY_RFC3986);
            }
            ?>

            <div class="tc-kanban-scroll">
            <div class="tc-kanban<?php if ($kanbanHasRail): ?> tc-kanban--done-rail<?php endif; ?>" role="region" aria-label="<?php p($l->t('kanban_board')); ?>" aria-describedby="tc-kanban-dnd-hint">
                <p id="tc-kanban-dnd-hint" class="tc-sr-only"><?php p($l->t('kanban_dnd_hint')); ?></p>
                <?php foreach ($columns as $status => $items): $meta = $columnMeta[$status] ?? ['key'=>$status,'label'=>$statusLabelMap[$status] ?? $status,'stateClass'=>'open','enabled'=>false];
                    $kanbanIsRail = isset($kanbanRailColumns[$status]);
                    $kanbanRailHintId = 'tc-kanban-rail-hint-' . preg_replace('/[^a-z0-9_-]/i', '', (string)$status);
                ?>
                    <section class="<?php p($kanbanColumnClass($status, $meta)); ?><?php if ($kanbanIsRail): ?> tc-kanban__column--rail<?php endif; ?>"
                        aria-labelledby="tc-kanban-col-<?php p($status); ?>"
                        <?php if ($kanbanIsRail): ?>aria-describedby="<?php p($kanbanRailHintId); ?>" tabindex="-1"<?php endif; ?>
                        data-kanban-status="<?php p($status); ?>"
                        data-status-state="<?php p((string)($meta['stateClass'] ?? 'open')); ?>">
                        <header class="tc-kanban__column-header">
                            <h2 id="tc-kanban-col-<?php p($status); ?>" class="tc-kanban__column-title">
                                <span class="tc-kanban__column-marker" aria-hidden="true"></span>
                                <span class="tc-kanban__column-label"><?php p((string)($meta['label'] ?? ($statusLabelMap[$status] ?? $status))); ?></span>
                                <span class="tc-kanban__count" data-kanban-count>(<?php p((string) count($items)); ?>)</span>
                            </h2>
                        </header>
                        <?php if ($kanbanIsRail): ?>
                            <div class="tc-kanban__rail-body">
                                <span class="tc-kanban__rail-hint" id="<?php p($kanbanRailHintId); ?>">
                                    <?php print_unescaped(IconCatalog::render('check-circle')); ?>
                                    <span class="tc-sr-only"><?php p($l->t('kanban_done_drop_hint')); ?></span>
                                </span>
                                <a class="tc-kanban__rail-expand"
                                    href="<?php p($kanbanShowDoneUrl); ?>"
                                    title="<?php p($l->t('show_done_tickets')); ?>"
                                    aria-label="<?php p($l->t('show_done_tickets')); ?>">
                                    <?php print_unescaped(IconCatalog::render('eye')); ?>
                                    <span class="tc-sr-only"><?php p($l->t('show_done_tickets')); ?></span>
                                </a>
                            </div>
                        <?php endif; ?>
                        <ul class="tc-kanban__cards" data-kanban-cards>
                            <li class="tc-kanban__empty" <?php if ($items !== []): ?>hidden<?php endif; ?>>
                                <p class="tc-muted"><?php p($l->t('none')); ?></p>
                            </li>
                            <?php if ($items !== []): ?>
                                <?php foreach ($items as $item):
                                    $ticketUrl = $_['urlGenerator']->linkToRoute('ticketcheck.ticket.show', ['id' => $item->getId()]);
                                    $priority = (string) $item->getPriority();
                                    $rawStatus = (string) $item->getStatus();
                                    $createdAt = $item->getCreatedAt();
                                    $createdLabel = $localeFormat !== null
                                        ? $localeFormat->formatDate($createdAt->format('Y-m-d'), 'medium', $l)
                                        : $createdAt->format('Y-m-d');
                                    ?>
                                    <li class="tc-kanban__card"
                                        data-ticket-id="<?php p((string) $item->getId()); ?>"
                                        data-ticket-title="<?php p($item->getTitle()); ?>"
                                        data-current-status="<?php p($status); ?>">
                                        <div class="tc-kanban__card-controls">
                                            <button type="button"
                                                class="tc-kanban__drag-handle"
                                                draggable="true"
                                                aria-label="<?php p(strtr($l->t('kanban_drag_handle'), [
                                                    '{title}' => $item->getTitle(),
                                                ])); ?>"
                                                title="<?php p($l->t('kanban_drag_handle_title')); ?>">
                                                <span aria-hidden="true"><?php print_unescaped(IconCatalog::render('grip-vertical')); ?></span>
                                            </button>
                                            <label class="tc-sr-only" for="tc-kanban-status-<?php p((string) $item->getId()); ?>">
                                                <?php p(strtr($l->t('kanban_change_status_for'), [
                                                    '{title}' => $item->getTitle(),
                                                ])); ?>
                                            </label>
                                            <span class="tc-kanban__status-wrap">
                                                <select id="tc-kanban-status-<?php p((string) $item->getId()); ?>"
                                                    class="tc-kanban__status-select"
                                                    data-kanban-status-select
                                                    data-ticket-id="<?php p((string) $item->getId()); ?>"
                                                    aria-label="<?php p(strtr($l->t('kanban_change_status_for'), [
                                                        '{title}' => $item->getTitle(),
                                                    ])); ?>">
                                                    <?php
                                                        // Prefer server transition targets; fall back to all board statuses.
                                                        $cardStatusOptions = [$status];
                                                        $known = array_values(array_filter(array_map(static fn($o) => (string)($o['key'] ?? ''), (array)($_['statusOptions'] ?? []))));
                                                        if (class_exists('\\OCA\\Ticketcheck\\Db\\Ticket')) {
                                                            $legacyTargets = \OCA\Ticketcheck\Db\Ticket::allowedTransitionTargets($status);
                                                            $cardStatusOptions = array_merge([$status], $legacyTargets);
                                                        }
                                                        // Add any enabled board statuses not already present (custom statuses / dynamic registry).
                                                        foreach ($known as $k) { if ($k !== '' && !in_array($k, $cardStatusOptions, true)) { $cardStatusOptions[] = $k; } }
                                                        foreach ($cardStatusOptions as $columnStatus):
                                                            $colLabel = (string)(($_['statusLabelMap'] ?? [])[$columnStatus] ?? $l->t('status_' . $columnStatus));
                                                    ?>
                                                        <option value="<?php p($columnStatus); ?>" <?php if ($columnStatus === $status): ?>selected<?php endif; ?>><?php p($colLabel); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <span class="tc-kanban__status-chevron" aria-hidden="true"><?php print_unescaped(IconCatalog::render('chevron-right')); ?></span>
                                            </span>
                                        </div>
                                        <a href="<?php p($ticketUrl); ?>"
                                            class="tc-card tc-card--interactive"
                                            aria-label="<?php
                                                $kanbanAriaParts = [
                                                    strtr($l->t('view_ticket_number_title'), [
                                                        '{number}' => (string) $item->getTicketNumber(),
                                                        '{title}' => $item->getTitle(),
                                                    ]),
                                                    $l->t('priority_' . $priority),
                                                ];
                                                if ($item->getCategory()) {
                                                    $kanbanAriaParts[] = $categoryLabel($item->getCategory());
                                                }
                                                p(implode(', ', $kanbanAriaParts));
                                            ?>">
                                            <div class="tc-card__body">
                                                <h3 class="tc-kanban__card-title">
                                                    <span class="tc-sr-only"><?php p($l->t('ticket')); ?> </span>
                                                    #<?php p((string) $item->getTicketNumber()); ?> — <?php p($item->getTitle()); ?>
                                                </h3>
                                                <p class="tc-kanban__card-meta tc-muted">
                                                    <?php p($item->getCustomerName()); ?>
                                                    · <?php p($createdLabel); ?>
                                                </p>
                                                <div class="tc-kanban__card-footer">
                                                    <?php $rawStatusLabel = (string)(($_['statusLabelMap'] ?? [])[$rawStatus] ?? ($_['statusLabelMap'][$status] ?? $l->t('status_' . $rawStatus))); $rawState = (string)(($columnMeta[$status]['stateClass'] ?? ($status==='done'?'closed':($status==='waiting'?'waiting':'open')))); ?>
                                                    <span class="<?php p($statusBadgeClass($rawStatus)); ?> tc-kanban__status-badge helpdesk-badge--state-<?php p($rawState); ?>"
                                                        data-kanban-card-status
                                                        title="<?php p($rawStatusLabel); ?>"
                                                        aria-hidden="true">
                                                        <?php p($rawStatusLabel); ?>
                                                    </span>
                                                    <span class="tc-badge <?php p($priorityBadgeClass($priority)); ?>" aria-hidden="true">
                                                        <?php p($l->t('priority_' . $priority)); ?>
                                                    </span>
                                                    <?php if ($item->getCategory()): ?>
                                                        <span class="tc-badge tc-badge--muted" aria-hidden="true">
                                                            <?php p($categoryLabel($item->getCategory())); ?>
                                                        </span>
                                                    <?php endif; ?>
                                                    <?php
                                                    // NH-05: avatar stack — primary + co-assignees (initials, +N).
                                                    $coRows = $_['coAssigneeMap'][(int)$item->getId()] ?? [];
                                                    $primaryUid = trim((string)($item->getAssignedTo() ?? ''));
                                                    $primaryName = $primaryUid !== ''
                                                        ? (string)($_['assigneeNameMap'][$primaryUid] ?? $primaryUid)
                                                        : '';
                                                    $stackTotal = ($primaryUid !== '' ? 1 : 0) + count($coRows);
                                                    if ($stackTotal > 0):
                                                    ?>
                                                        <span class="tc-avatar-stack" role="img"
                                                            aria-label="<?php p($l->t('assigned_people_count', [(string)$stackTotal])); ?>"
                                                            title="<?php p(implode(', ', array_filter(array_merge([$primaryName], array_map(static function ($r) { return $r['display_name'] ?? $r['user_id']; }, $coRows))))); ?>">
                                                            <?php
                                                            $stack = [];
                                                            if ($primaryName !== '') {
                                                                $stack[] = $primaryName;
                                                            }
                                                            foreach ($coRows as $r) {
                                                                $stack[] = (string)($r['display_name'] ?? $r['user_id']);
                                                            }
                                                            foreach (array_slice($stack, 0, 3) as $nm):
                                                                $ini = mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N} ]/u', '', $nm), 0, 1));
                                                            ?>
                                                                <span class="tc-avatar-stack__item" aria-hidden="true"><?php p($ini); ?></span>
                                                            <?php endforeach; ?>
                                                            <?php if ($stackTotal > 3): ?>
                                                                <span class="tc-avatar-stack__item tc-avatar-stack__item--more" aria-hidden="true">+<?php p($stackTotal - 3); ?></span>
                                                            <?php endif; ?>
                                                        </span>
                                                    <?php endif; ?>
                                                    <?php foreach ((($_['ticketResourceMap'] ?? [])[$item->getId()] ?? []) as $tcRp): ?>
                                                        <span class="tc-resource-chip<?php if (empty($tcRp['enabled'])) p(' tc-resource-chip--disabled'); ?>">
                                                            <?php p($tcRp['label']); ?>
                                                        </span>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </ul>
                    </section>
                <?php endforeach; ?>
            </div>
            </div>

<?php include __DIR__ . '/common/page-end.php'; ?>
