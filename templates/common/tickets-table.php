<?php

/**
 * Shared staff tickets table + mobile card mirror (#41).
 *
 * One markup owner for the ticket list used by /tickets and the project
 * detail "recent tickets" section (and future staff surfaces). The partial
 * renders BOTH the desktop <table> (inside .tc-table-wrap) and the sibling
 * .tc-list-cards mobile mirror from the same ticket entities — keep the two
 * loops in sync, the ≤640px CSS switch shows one or the other.
 *
 * Data (all read from $_ with safe defaults):
 * @var array<int,\OCA\Ticketcheck\Db\Ticket> $_['tickets']
 * @var \OCP\IL10N $_['l']
 * @var \OCP\IURLGenerator $_['urlGenerator']
 * @var \OCA\Ticketcheck\Service\LocaleFormatService|null $_['localeFormat']
 * @var array<string,string> $_['assigneeNameMap']  uid => display name
 * @var array<int,array<int,array{display_name?:string,user_id?:string}>> $_['coAssigneeMap']
 * @var array<string,string> $_['statusLabelMap']    status key => label
 * @var array<string,string> $_['categoryLabelMap'] category key => label
 * @var array<int,array<int,array{label:string,enabled?:bool}>> $_['ticketResourceMap']
 * @var array<int|string,string> $_['projectNameMap'] project id => name (showProject)
 *
 * Toggle contract (all optional; defaults reproduce a compact staff table
 * without bulk selection):
 *   showSelect      bool  row checkboxes + select column (bulk list)
 *   showProject     bool  project column / card meta line
 *   showRequester   bool  customer/requester column (default true)
 *   showCreated     bool  created date column (default true)
 *   showCategory    bool  category column (default true)
 *   showStatus      bool  status badge column (default true)
 *   showPriority    bool  priority badge column (default true)
 *   showAssignee    bool  assigned-to column + card block (default true)
 *   showActions     bool  row actions (default true)
 *   showDescription bool  card description excerpt (default false; /tickets on)
 *   showColgroup    bool  render the tickets column-width colgroup
 *   rowClickable    bool  data-list-row-href + tc-list-row--clickable
 *   tableExtraClass string extra <table> class(es), e.g. tc-project-detail-tickets-table
 *   cardsExtraClass string extra <ul class="tc-list-cards"> class(es)
 *   rowExtraClass   string extra <tr> class(es), e.g. tc-project-detail-ticket-row
 *   cardExtraClass  string extra mobile <li> class(es), e.g. tc-project-detail-ticket-card
 *   titleCellExtraClass  string extra title <th> class(es)
 *   numberExtraClass     string extra table ticket-number <span> class(es)
 *   cardNumberExtraClass string extra card ticket-number <span> class(es)
 *   rowDataHookName string validated data-* attribute name stamped with the
 *                    ticket id on every <tr> and card <li>
 *                    (e.g. data-project-detail-ticket-row)
 *   tableCaption    string sr-only table caption
 *   cardsAriaLabel  string aria-label for the mobile card list
 *
 * Note: the staff /tickets table currently renders a status BADGE only — the
 * per-row inline status <select> lives on the Kanban board
 * (templates/tickets-kanban.php, data-kanban-status-select). The badge carries
 * data-ticket-status so row status is available to hooks/tests without a
 * second source of truth.
 */

use OCA\Ticketcheck\Service\IconCatalog;

$tickets = is_array($_['tickets'] ?? null) ? $_['tickets'] : [];
if ($tickets === []) {
    return;
}

/** @var \OCP\IL10N $l */
$l = $_['l'];
$localeFormat = $_['localeFormat'] ?? null;
$urlGenerator = $_['urlGenerator'];

$showSelect = (bool)($_['showSelect'] ?? false);
$showProject = (bool)($_['showProject'] ?? false);
$showRequester = (bool)($_['showRequester'] ?? true);
$showCreated = (bool)($_['showCreated'] ?? true);
$showCategory = (bool)($_['showCategory'] ?? true);
$showStatus = (bool)($_['showStatus'] ?? true);
$showPriority = (bool)($_['showPriority'] ?? true);
$showAssignee = (bool)($_['showAssignee'] ?? true);
$showActions = (bool)($_['showActions'] ?? true);
$showDescription = (bool)($_['showDescription'] ?? false);
$showColgroup = (bool)($_['showColgroup'] ?? false);
$rowClickable = (bool)($_['rowClickable'] ?? false);

$tableExtraClass = trim((string)($_['tableExtraClass'] ?? ''));
$cardsExtraClass = trim((string)($_['cardsExtraClass'] ?? ''));
$rowExtraClass = trim((string)($_['rowExtraClass'] ?? ''));
$cardExtraClass = trim((string)($_['cardExtraClass'] ?? ''));
$titleCellExtraClass = trim((string)($_['titleCellExtraClass'] ?? ''));
$numberExtraClass = trim((string)($_['numberExtraClass'] ?? ''));
$cardNumberExtraClass = trim((string)($_['cardNumberExtraClass'] ?? ''));
$rowDataHookName = trim((string)($_['rowDataHookName'] ?? ''));
if ($rowDataHookName !== '' && !preg_match('/^data-[a-z0-9][a-z0-9-]*$/', $rowDataHookName)) {
    // Caller-controlled but template-side; never emit an arbitrary attribute.
    $rowDataHookName = '';
}

$tableCaption = (string)($_['tableCaption'] ?? $l->t('tickets_list_section'));
$cardsAriaLabel = (string)($_['cardsAriaLabel'] ?? $tableCaption);

$assigneeNameMap = is_array($_['assigneeNameMap'] ?? null) ? $_['assigneeNameMap'] : [];
$coAssigneeMap = is_array($_['coAssigneeMap'] ?? null) ? $_['coAssigneeMap'] : [];
$statusLabelMap = is_array($_['statusLabelMap'] ?? null) ? $_['statusLabelMap'] : [];
$categoryLabelMap = is_array($_['categoryLabelMap'] ?? null) ? $_['categoryLabelMap'] : [];
$ticketResourceMap = is_array($_['ticketResourceMap'] ?? null) ? $_['ticketResourceMap'] : [];
$projectNameMap = is_array($_['projectNameMap'] ?? null) ? $_['projectNameMap'] : [];

// Dynamic category labels (TicketCategoryService::labelMap()); unknown
// keys render as the raw key — never a stale l10n guess.
$categoryLabel = static function (?string $key) use ($categoryLabelMap): string {
    $key = strtolower((string)$key);
    return $categoryLabelMap[$key] ?? $key;
};

// Legacy status aliases — same compatibility map TicketController uses for
// statusLabelMap, so surfaces without the map (project detail) render the
// same label the old inline alias handling produced.
$statusAliases = [
    'open' => 'new',
    'working' => 'in_progress',
    'inprogress' => 'in_progress',
    'waiting_customer' => 'waiting',
    'resolved' => 'done',
    'closed' => 'done',
];
$statusLabel = static function (string $raw) use ($statusLabelMap, $statusAliases, $l): string {
    $canonical = $statusAliases[$raw] ?? $raw;
    return (string)($statusLabelMap[$raw]
        ?? $statusLabelMap[$canonical]
        ?? $l->t('status_' . $canonical));
};

$projectNameForTicket = static function (\OCA\Ticketcheck\Db\Ticket $ticket) use ($projectNameMap): string {
    $projectId = (int)($ticket->getProjectId() ?? 0);
    if ($projectId <= 0) {
        return '';
    }
    return (string)($projectNameMap[$projectId] ?? '');
};
?>

                    <div class="tc-table-wrap">
                        <table class="helpdesk-table tc-table<?php if ($tableExtraClass !== ''): ?> <?php p($tableExtraClass); ?><?php endif; ?>"><!-- tablecards:ok — mobile mirror: tc-list-cards sibling below -->
                            <caption class="tc-sr-only"><?php p($tableCaption); ?></caption>
                            <?php if ($showColgroup): ?>
                            <colgroup>
                                <?php if ($showSelect): ?><col class="tc-tickets-table__col-select"><?php endif; ?>
                                <col class="tc-tickets-table__col-title">
                                <?php if ($showProject): ?><col class="tc-tickets-table__col-project"><?php endif; ?>
                                <?php if ($showRequester): ?><col class="tc-tickets-table__col-customer"><?php endif; ?>
                                <?php if ($showCreated): ?><col class="tc-tickets-table__col-created"><?php endif; ?>
                                <?php if ($showCategory): ?><col class="tc-tickets-table__col-category"><?php endif; ?>
                                <?php if ($showStatus): ?><col class="tc-tickets-table__col-status"><?php endif; ?>
                                <?php if ($showPriority): ?><col class="tc-tickets-table__col-priority"><?php endif; ?>
                                <?php if ($showAssignee): ?><col class="tc-tickets-table__col-assignee"><?php endif; ?>
                                <?php if ($showActions): ?><col class="tc-tickets-table__col-actions"><?php endif; ?>
                            </colgroup>
                            <?php endif; ?>
                            <thead>
                                <tr>
                                    <?php if ($showSelect): ?>
                                    <th scope="col" class="tc-tickets-table__select-col">
                                        <span class="tc-sr-only"><?php p($l->t('tickets_table_header_select')); ?></span>
                                    </th>
                                    <?php endif; ?>
                                    <th scope="col"><?php p($l->t('title')); ?></th>
                                    <?php if ($showProject): ?>
                                    <th scope="col"><?php p($l->t('project')); ?></th>
                                    <?php endif; ?>
                                    <?php if ($showRequester): ?>
                                    <th scope="col"><?php p($l->t('customer')); ?></th>
                                    <?php endif; ?>
                                    <?php if ($showCreated): ?>
                                    <th scope="col"><?php p($l->t('created')); ?></th>
                                    <?php endif; ?>
                                    <?php if ($showCategory): ?>
                                    <th scope="col"><?php p($l->t('category')); ?></th>
                                    <?php endif; ?>
                                    <?php if ($showStatus): ?>
                                    <th scope="col"><?php p($l->t('status')); ?></th>
                                    <?php endif; ?>
                                    <?php if ($showPriority): ?>
                                    <th scope="col"><?php p($l->t('priority')); ?></th>
                                    <?php endif; ?>
                                    <?php if ($showAssignee): ?>
                                    <th scope="col"><?php p($l->t('assigned_to')); ?></th>
                                    <?php endif; ?>
                                    <?php if ($showActions): ?>
                                    <th scope="col"><?php p($l->t('actions')); ?></th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($tickets as $ticket):
                                    $ticketUpdatedAt = $ticket->getUpdatedAt();
                                    $daysSinceUpdate = $ticketUpdatedAt !== null
                                        ? (new DateTime())->diff($ticketUpdatedAt)->days
                                        : 0;
                                    $isOld = $daysSinceUpdate > 3 && !in_array($ticket->getStatus(), ['done', 'resolved', 'closed'], true);
                                    $isUrgent = $ticket->getPriority() === 'urgent';
                                    $isHigh = $ticket->getPriority() === 'high';
                                    $rowAccent = '';
                                    if ($isUrgent) {
                                        $rowAccent = 'tc-tickets-row--urgent';
                                    } elseif ($isHigh) {
                                        $rowAccent = 'tc-tickets-row--high';
                                    }
                                    $createdAt = $ticket->getCreatedAt();
                                    $createdLabel = $localeFormat !== null
                                        ? $localeFormat->formatDate($createdAt->format('Y-m-d'), 'medium', $l)
                                        : $createdAt->format('Y-m-d');
                                    $ticketShowHref = $urlGenerator->linkToRoute('ticketcheck.ticket.show', ['id' => $ticket->getId()]);
                                    $statusRaw = (string)$ticket->getStatus();
                                    $statusText = $statusLabel($statusRaw);
                                    $projectName = $showProject ? $projectNameForTicket($ticket) : '';
                                    $trClasses = ['tc-tickets-row'];
                                    if ($rowClickable) {
                                        $trClasses[] = 'tc-list-row--clickable';
                                    }
                                    if ($rowAccent !== '') {
                                        $trClasses[] = $rowAccent;
                                    }
                                    if ($rowExtraClass !== '') {
                                        $trClasses[] = $rowExtraClass;
                                    }
                                    ?>
                                    <tr class="<?php p(implode(' ', $trClasses)); ?>"
                                        <?php if ($rowClickable): ?>data-list-row-href="<?php p($ticketShowHref); ?>"<?php endif; ?>
                                        <?php if ($rowDataHookName !== ''): ?><?php echo $rowDataHookName; ?>="<?php p((string)$ticket->getId()); ?>"<?php endif; ?>>
                                        <?php if ($showSelect): ?>
                                        <td class="tc-tickets-table__select tc-list-row__no-nav">
                                            <label class="helpdesk-form-checkbox helpdesk-ticket-card__select">
                                                <input type="checkbox"
                                                    class="ticket-checkbox"
                                                    data-ticket-id="<?php p((string)$ticket->getId()); ?>"
                                                    aria-label="<?php p(strtr($l->t('select_ticket'), ['{title}' => $ticket->getTitle()])); ?>">
                                            </label>
                                        </td>
                                        <?php endif; ?>
                                        <th scope="row" class="tc-tickets-table__ticket<?php if ($titleCellExtraClass !== ''): ?> <?php p($titleCellExtraClass); ?><?php endif; ?>">
                                            <div class="tc-tickets-table__title-line">
                                                <a class="tc-tickets-table__title-link"
                                                    href="<?php p($ticketShowHref); ?>"
                                                    aria-label="<?php p(strtr($l->t('view_ticket_number_title'), [
                                                        '{number}' => (string)$ticket->getTicketNumber(),
                                                        '{title}' => $ticket->getTitle(),
                                                    ])); ?>">
                                                    <span class="tc-tickets-table__title-text">
                                                        <?php p($ticket->getTitle()); ?>
                                                    </span>
                                                </a>
                                                <?php if ($isOld): ?>
                                                    <span class="helpdesk-badge helpdesk-badge--priority-high helpdesk-ticket-card__stale-badge">
                                                        <?php
                                                        if ($daysSinceUpdate === 1) {
                                                            p($l->t('day_old'));
                                                        } else {
                                                            p(strtr($l->t('days_old'), ['{count}' => (string)$daysSinceUpdate]));
                                                        }
                                                        ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                            <span class="tc-tickets-table__meta<?php if ($numberExtraClass !== ''): ?> <?php p($numberExtraClass); ?><?php endif; ?>" aria-hidden="true">
                                                #<?php p($ticket->getTicketNumber()); ?>
                                            </span>
                                        </th>
                                        <?php if ($showProject): ?>
                                        <td class="tc-tickets-table__project">
                                            <?php if ($projectName !== ''): ?>
                                                <?php p($projectName); ?>
                                            <?php else: ?>
                                                <span class="helpdesk-text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <?php endif; ?>
                                        <?php if ($showRequester): ?>
                                        <td><?php p($ticket->getCustomerName()); ?></td>
                                        <?php endif; ?>
                                        <?php if ($showCreated): ?>
                                        <td><?php p($createdLabel); ?></td>
                                        <?php endif; ?>
                                        <?php if ($showCategory): ?>
                                        <td>
                                            <?php if ($ticket->getCategory()): ?>
                                                <span class="helpdesk-badge helpdesk-ticket-card__category-badge"
                                                    title="<?php p($categoryLabel($ticket->getCategory())); ?>"
                                                    aria-label="<?php p($l->t('category') . ': ' . $categoryLabel($ticket->getCategory())); ?>">
                                                    <?php p($categoryLabel($ticket->getCategory())); ?>
                                                </span>
                                            <?php endif; ?>
                                            <?php foreach ((($ticketResourceMap[$ticket->getId()] ?? [])) as $tcRp): ?>
                                                <span class="tc-resource-chip<?php if (empty($tcRp['enabled'])) p(' tc-resource-chip--disabled'); ?>">
                                                    <?php p($tcRp['label']); ?>
                                                </span>
                                            <?php endforeach; ?>
                                            <?php if (!$ticket->getCategory()): ?>
                                                <span class="helpdesk-text-muted"><?php p($l->t('none')); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <?php endif; ?>
                                        <?php if ($showStatus): ?>
                                        <td>
                                            <span class="helpdesk-badge helpdesk-badge--<?php p(str_replace('_', '-', $statusRaw)); ?>"
                                                data-ticket-status="<?php p($statusRaw); ?>"
                                                title="<?php p($statusText); ?>"
                                                aria-label="<?php p($l->t('status') . ': ' . $statusText); ?>">
                                                <?php p($statusText); ?>
                                            </span>
                                        </td>
                                        <?php endif; ?>
                                        <?php if ($showPriority): ?>
                                        <td>
                                            <span class="helpdesk-badge helpdesk-badge--priority-<?php p($ticket->getPriority()); ?>"
                                                title="<?php p($l->t('priority_' . $ticket->getPriority())); ?>"
                                                aria-label="<?php p($l->t('priority') . ': ' . $l->t('priority_' . $ticket->getPriority())); ?>">
                                                <?php p($l->t('priority_' . $ticket->getPriority())); ?>
                                            </span>
                                        </td>
                                        <?php endif; ?>
                                        <?php if ($showAssignee): ?>
                                        <td class="tc-tickets-table__assignee">
                                            <?php if ($ticket->getAssignedTo()): ?>
                                                <span class="helpdesk-text-muted">
                                                    <?php print_unescaped(IconCatalog::render('user', 'helpdesk-ticket-card__assignee-icon')); ?>
                                                    <?php p($assigneeNameMap[$ticket->getAssignedTo()] ?? $ticket->getAssignedTo()); ?>
                                                </span>
                                                <?php $coList = $coAssigneeMap[(int)$ticket->getId()] ?? []; if (!empty($coList)): $totalAssigned = 1 + count($coList); ?>
                                                    <span class="helpdesk-badge tc-coassignee-badge" role="img"
                                                        aria-label="<?php p($l->t('assigned_people_count', [(string)$totalAssigned])); ?>"
                                                        title="<?php p(implode(', ', array_map(static function ($r) { return $r['display_name'] ?? $r['user_id']; }, $coList))); ?>">+<?php p(count($coList)); ?></span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="helpdesk-text-muted"><?php p($l->t('unassigned')); ?></span>
                                                <?php $coList = $coAssigneeMap[(int)$ticket->getId()] ?? []; if (!empty($coList)): $totalAssigned = count($coList); ?>
                                                    <span class="helpdesk-badge tc-coassignee-badge" role="img"
                                                        aria-label="<?php p($l->t('assigned_people_count', [(string)$totalAssigned])); ?>"
                                                        title="<?php p(implode(', ', array_map(static function ($r) { return $r['display_name'] ?? $r['user_id']; }, $coList))); ?>">+<?php p(count($coList)); ?></span>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <?php endif; ?>
                                        <?php if ($showActions): ?>
                                        <td class="tc-tickets-table__actions tc-list-row__no-nav">
                                            <?php
                                            $listActionsViewHref = $ticketShowHref;
                                            $listActionsViewAriaLabel = $l->t('view_ticket_details');
                                            $listActionsEditHref = null;
                                            $listActionsEditButton = null;
                                            $listActionsDelete = null;
                                            $listActionsIconOnly = false;
                                            include __DIR__ . '/list-row-actions.php';
                                            ?>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <ul class="tc-list-cards<?php if ($cardsExtraClass !== ''): ?> <?php p($cardsExtraClass); ?><?php endif; ?>" aria-label="<?php p($cardsAriaLabel); ?>">
                        <?php foreach ($tickets as $ticket):
                            $ticketUpdatedAt = $ticket->getUpdatedAt();
                            $daysSinceUpdate = $ticketUpdatedAt !== null
                                ? (new DateTime())->diff($ticketUpdatedAt)->days
                                : 0;
                            $isOld = $daysSinceUpdate > 3 && !in_array($ticket->getStatus(), ['done', 'resolved', 'closed'], true);
                            $isUrgent = $ticket->getPriority() === 'urgent';
                            $isHigh = $ticket->getPriority() === 'high';
                            $borderClass = '';
                            if ($isUrgent) {
                                $borderClass = 'helpdesk-card--urgent';
                            } elseif ($isHigh) {
                                $borderClass = 'helpdesk-card--highlighted';
                            }
                            $createdAt = $ticket->getCreatedAt();
                            $createdLabel = $localeFormat !== null
                                ? $localeFormat->formatDate($createdAt->format('Y-m-d'), 'medium', $l)
                                : $createdAt->format('Y-m-d');
                            $ticketShowHref = $urlGenerator->linkToRoute('ticketcheck.ticket.show', ['id' => $ticket->getId()]);
                            $statusRaw = (string)$ticket->getStatus();
                            $statusText = $statusLabel($statusRaw);
                            $projectName = $showProject ? $projectNameForTicket($ticket) : '';
                            $liClasses = ['tc-card', 'helpdesk-card'];
                            if ($rowClickable) {
                                $liClasses[] = 'tc-list-row--clickable';
                            }
                            if ($borderClass !== '') {
                                $liClasses[] = $borderClass;
                            }
                            if ($cardExtraClass !== '') {
                                $liClasses[] = $cardExtraClass;
                            }
                            ?>
                            <li class="<?php p(implode(' ', $liClasses)); ?>"
                                <?php if ($rowClickable): ?>data-list-row-href="<?php p($ticketShowHref); ?>"<?php endif; ?>
                                <?php if ($rowDataHookName !== ''): ?><?php echo $rowDataHookName; ?>="<?php p((string)$ticket->getId()); ?>"<?php endif; ?>>
                                <div class="helpdesk-card__body">
                                    <?php if ($showSelect): ?>
                                    <label class="helpdesk-form-checkbox helpdesk-ticket-card__select tc-list-row__no-nav">
                                        <input type="checkbox"
                                            class="ticket-checkbox"
                                            data-ticket-id="<?php p((string)$ticket->getId()); ?>"
                                            aria-label="<?php p(strtr($l->t('select_ticket'), ['{title}' => $ticket->getTitle()])); ?>">
                                    </label>
                                    <?php endif; ?>
                                    <div class="helpdesk-ticket-card__header">
                                        <div class="helpdesk-ticket-card__main">
                                            <h3 class="helpdesk-ticket-card__title">
                                                <a class="helpdesk-ticket-card__title-link"
                                                    href="<?php p($ticketShowHref); ?>"
                                                    aria-label="<?php p(strtr($l->t('view_ticket_number_title'), [
                                                        '{number}' => (string)$ticket->getTicketNumber(),
                                                        '{title}' => $ticket->getTitle(),
                                                    ])); ?>">
                                                    <span class="helpdesk-ticket-card__title-text"><?php p($ticket->getTitle()); ?></span>
                                                </a>
                                                <?php if ($isOld): ?>
                                                    <span class="helpdesk-badge helpdesk-badge--priority-high helpdesk-ticket-card__stale-badge">
                                                        <?php
                                                        if ($daysSinceUpdate === 1) {
                                                            p($l->t('day_old'));
                                                        } else {
                                                            p(strtr($l->t('days_old'), ['{count}' => (string)$daysSinceUpdate]));
                                                        }
                                                        ?>
                                                    </span>
                                                <?php endif; ?>
                                            </h3>
                                            <div class="helpdesk-text-muted helpdesk-ticket-card__meta">
                                                <span class="helpdesk-ticket-card__number<?php if ($cardNumberExtraClass !== ''): ?> <?php p($cardNumberExtraClass); ?><?php endif; ?>">#<?php p($ticket->getTicketNumber()); ?></span>
                                                <?php if ($showProject && $projectName !== ''): ?>
                                                    • <?php p($projectName); ?>
                                                <?php endif; ?>
                                                <?php if ($showRequester): ?>
                                                    • <?php p($ticket->getCustomerName()); ?>
                                                <?php endif; ?>
                                                <?php if ($showCreated): ?>
                                                    • <?php p($createdLabel); ?>
                                                <?php endif; ?>
                                                <?php if ($showCategory && $ticket->getCategory()): ?>
                                                    • <span class="helpdesk-badge helpdesk-ticket-card__category-badge"
                                                        title="<?php p($categoryLabel($ticket->getCategory())); ?>"
                                                        aria-label="<?php p($l->t('category') . ': ' . $categoryLabel($ticket->getCategory())); ?>">
                                                        <?php p($categoryLabel($ticket->getCategory())); ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($showDescription): ?>
                                            <p class="helpdesk-text-muted helpdesk-ticket-card__description">
                                                <?php p(mb_substr($ticket->getDescription(), 0, 150)); ?>
                                                <?php if (mb_strlen($ticket->getDescription()) > 150): ?>...<?php endif; ?>
                                            </p>
                                            <?php endif; ?>
                                        </div>
                                        <div class="helpdesk-ticket-card__status">
                                            <?php if ($showStatus): ?>
                                            <span class="helpdesk-badge helpdesk-badge--<?php p(str_replace('_', '-', $statusRaw)); ?>"
                                                data-ticket-status="<?php p($statusRaw); ?>"
                                                title="<?php p($statusText); ?>"
                                                aria-label="<?php p($l->t('status') . ': ' . $statusText); ?>">
                                                <?php p($statusText); ?>
                                            </span>
                                            <?php endif; ?>
                                            <?php if ($showPriority): ?>
                                            <span class="helpdesk-badge helpdesk-badge--priority-<?php p($ticket->getPriority()); ?>"
                                                title="<?php p($l->t('priority_' . $ticket->getPriority())); ?>"
                                                aria-label="<?php p($l->t('priority') . ': ' . $l->t('priority_' . $ticket->getPriority())); ?>">
                                                <?php p($l->t('priority_' . $ticket->getPriority())); ?>
                                            </span>
                                            <?php endif; ?>
                                            <?php if ($showAssignee): ?>
                                                <?php if ($ticket->getAssignedTo()): ?>
                                                    <div class="helpdesk-text-muted helpdesk-ticket-card__assignee">
                                                        <?php print_unescaped(IconCatalog::render('user', 'helpdesk-ticket-card__assignee-icon')); ?>
                                                        <?php p($assigneeNameMap[$ticket->getAssignedTo()] ?? $ticket->getAssignedTo()); ?>
                                                        <?php $coList = $coAssigneeMap[(int)$ticket->getId()] ?? []; if (!empty($coList)): $totalAssigned = 1 + count($coList); ?>
                                                            <span class="helpdesk-badge tc-coassignee-badge" role="img"
                                                                aria-label="<?php p($l->t('assigned_people_count', [(string)$totalAssigned])); ?>"
                                                                title="<?php p(implode(', ', array_map(static function ($r) { return $r['display_name'] ?? $r['user_id']; }, $coList))); ?>">+<?php p(count($coList)); ?></span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="helpdesk-text-muted helpdesk-ticket-card__unassigned">
                                                        <?php p($l->t('unassigned')); ?>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <?php if ($showActions): ?>
                                    <div class="helpdesk-ticket-card__actions tc-list-row__no-nav">
                                        <?php
                                        $listActionsViewHref = $ticketShowHref;
                                        $listActionsViewAriaLabel = $l->t('view_ticket_details');
                                        $listActionsEditHref = null;
                                        $listActionsEditButton = null;
                                        $listActionsDelete = null;
                                        $listActionsIconOnly = false;
                                        include __DIR__ . '/list-row-actions.php';
                                        ?>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
