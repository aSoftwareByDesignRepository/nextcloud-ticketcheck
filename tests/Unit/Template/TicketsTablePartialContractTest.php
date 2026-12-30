<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Template;

use PHPUnit\Framework\TestCase;

/**
 * Issue #41 — one shared staff tickets table partial.
 *
 * Static contract for the extraction: both /tickets and /projects/{id} must
 * render templates/common/tickets-table.php instead of owning their own
 * <table> + mobile card mirror, and the hooks JS/E2E/contracts rely on must
 * survive the move. The project variant keeps its legacy
 * tc-project-detail-ticket* hooks as toggle pass-throughs.
 */
final class TicketsTablePartialContractTest extends TestCase
{
    private function read(string $rel): string
    {
        $path = dirname(__DIR__, 3) . '/' . $rel;
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    public function testSharedPartialExistsAndOwnsTableCardsAndHooks(): void
    {
        $partial = $this->read('templates/common/tickets-table.php');

        // The partial owns the table/card pair and the tablecards marker.
        self::assertStringContainsString('<table', $partial);
        self::assertStringContainsString('</table>', $partial);
        self::assertStringContainsString('class="tc-table-wrap"', $partial);
        self::assertStringContainsString('<!-- tablecards:ok', $partial);
        self::assertStringContainsString('<caption class="tc-sr-only">', $partial);
        self::assertStringContainsString('<ul class="tc-list-cards', $partial);

        // Row navigation + status hooks used by list-row-click.js / E2E.
        self::assertStringContainsString('data-list-row-href=', $partial);
        self::assertStringContainsString('data-ticket-status=', $partial);

        // Bulk-selection row checkboxes move with the rows.
        self::assertStringContainsString('class="ticket-checkbox"', $partial);
        self::assertStringContainsString('data-ticket-id=', $partial);

        // Row actions are the shared View/Edit/Delete partial (View-only when
        // edit/delete vars are absent).
        self::assertStringContainsString("include __DIR__ . '/list-row-actions.php'", $partial);

        // The mobile mirror loops the same ticket set.
        self::assertSame(2, substr_count($partial, 'foreach ($tickets as $ticket)'), 'table and card loops both iterate the tickets');
    }

    public function testToggleContractIsDeclaredAndReadFromUnderscoreView(): void
    {
        $partial = $this->read('templates/common/tickets-table.php');

        foreach ([
            'showSelect',
            'showProject',
            'showRequester',
            'showCreated',
            'showCategory',
            'showStatus',
            'showPriority',
            'showAssignee',
            'showActions',
            'showDescription',
            'showColgroup',
            'rowClickable',
            'tableExtraClass',
            'cardsExtraClass',
            'rowExtraClass',
            'cardExtraClass',
            'rowDataHookName',
        ] as $toggle) {
            self::assertMatchesRegularExpression(
                '/\$_\\[[\'"]' . preg_quote($toggle, '/') . '[\'"]\\]\s*\?\?/',
                $partial,
                "toggle {$toggle} must be read from \$_ with a default",
            );
        }

        // Safe default: a bare include must not render bulk checkboxes or
        // whole-row click navigation.
        self::assertStringContainsString("\$_['showSelect'] ?? false", $partial);
        self::assertStringContainsString("\$_['rowClickable'] ?? false", $partial);
    }

    public function testTicketsPageIncludesPartialAndNoLongerOwnsATable(): void
    {
        $tickets = $this->read('templates/tickets.php');

        self::assertStringContainsString("common/tickets-table.php", $tickets);
        self::assertStringNotContainsString('<table', $tickets, 'tickets.php table markup moved into the partial');

        // Bulk bar + select-all stay in tickets.php (not part of the partial).
        self::assertStringContainsString('id="bulk-actions-bar"', $tickets);
        self::assertStringContainsString('id="select-all-tickets"', $tickets);

        // /tickets runs the full column set with selection + row click.
        self::assertStringContainsString("\$_['showSelect'] = true", $tickets);
        self::assertStringContainsString("\$_['rowClickable'] = true", $tickets);
        self::assertStringContainsString("\$_['showColgroup'] = true", $tickets);
        self::assertStringContainsString("\$_['tableExtraClass'] = 'tc-tickets-table'", $tickets);
        self::assertStringContainsString("\$_['showDescription'] = true", $tickets);

        // Maps stay explicit at the call site (RawIdentifier + category
        // render-site contracts scan tickets.php for these names).
        self::assertStringContainsString('assigneeNameMap', $tickets);
        self::assertStringContainsString('categoryLabelMap', $tickets);
        self::assertStringContainsString('coAssigneeMap', $tickets);
    }

    public function testProjectDetailIncludesPartialWithoutOwnTableAndPassesHooksThrough(): void
    {
        $detail = $this->read('templates/projects/detail.php');

        self::assertStringContainsString("common/tickets-table.php", $detail);
        self::assertStringNotContainsString('<table', $detail, 'project tickets table markup moved into the partial');

        // The old table class survives as a toggle pass-through, not a <table>.
        self::assertStringContainsString("\$_['tableExtraClass'] = 'tc-project-detail-tickets-table'", $detail);
        self::assertStringNotContainsString('class="helpdesk-table tc-table tc-project-detail-tickets-table"', $detail);

        // Legacy project hooks preserved through toggles.
        self::assertStringContainsString("\$_['cardsExtraClass'] = 'tc-project-detail-ticket-cards'", $detail);
        self::assertStringContainsString("\$_['rowExtraClass'] = 'tc-project-detail-ticket-row'", $detail);
        self::assertStringContainsString("\$_['cardExtraClass'] = 'tc-project-detail-ticket-card'", $detail);
        self::assertStringContainsString("\$_['rowDataHookName'] = 'data-project-detail-ticket-row'", $detail);
        self::assertStringContainsString('data-project-detail-ticket-row', $detail);

        // AC-41-3: select off; requester/category/assignee on.
        self::assertStringContainsString("\$_['showSelect'] = false", $detail);
        foreach (['showRequester', 'showCategory', 'showAssignee', 'showCreated', 'showStatus', 'showPriority', 'showActions'] as $toggle) {
            self::assertStringContainsString("\$_['{$toggle}'] = true", $detail, "project must enable {$toggle}");
        }
        // Project column stays off (the page is already project-scoped).
        self::assertStringContainsString("\$_['showProject'] = false", $detail);
        // Project rows keep the explicit View action instead of row-click nav.
        self::assertStringContainsString("\$_['rowClickable'] = false", $detail);

        // The empty state stays in the page template (not routed through table).
        self::assertStringContainsString('project_detail_no_recent_tickets', $detail);
    }

    public function testProjectControllerBuildsTheDisplayMapsForRecentTickets(): void
    {
        $controller = $this->read('lib/Controller/ProjectController.php');

        self::assertStringContainsString('ticketAssigneeNameMap((array) $recentTickets)', $controller);
        self::assertStringContainsString('ticketCategoryLabelMap()', $controller);
        self::assertStringContainsString("'assigneeNameMap' => \$recentTicketAssigneeMap", $controller);
        self::assertStringContainsString("'categoryLabelMap' => \$recentTicketCategoryLabelMap", $controller);
        // Distinct uid resolution goes through IUserManager, not raw getAssignedTo() in a template.
        self::assertStringContainsString('$this->userManager->get($uid)', $controller);
        self::assertStringContainsString('$this->ticketCategoryService->labelMap()', $controller);
    }

    public function testProjectColumnToggleIsAvailableForFutureCustomerMigration(): void
    {
        $partial = $this->read('templates/common/tickets-table.php');
        // The third duplicate (customers/detail.php) maps onto the same
        // project-column toggle; keep the cell + card line in the partial.
        self::assertStringContainsString("\$_['showProject']", $partial);
        self::assertStringContainsString('tc-tickets-table__col-project', $partial);
        self::assertStringContainsString('tc-tickets-table__project', $partial);
    }
}
