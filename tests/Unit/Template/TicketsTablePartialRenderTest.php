<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Template;

use OCA\Ticketcheck\Db\Ticket;
use PHPUnit\Framework\TestCase;

/**
 * Real include render of templates/common/tickets-table.php (#41) without a
 * Nextcloud kernel, using the same p()/print_unescaped() stubs as
 * MemberAvailabilityHintRenderTest.
 *
 * Two call modes are pinned:
 *  - full /tickets mode: row checkboxes + row-click hooks + status badge hook;
 *  - project detail mode: no checkboxes/row-click, requester/category/assignee
 *    values, legacy data-project-detail-ticket-row hooks, explicit View action.
 *
 * NOTE on "inline status select": the current staff /tickets table renders a
 * status BADGE only (the per-row status <select> lives on the Kanban board,
 * templates/tickets-kanban.php). The shared partial therefore pins the badge
 * + data-ticket-status hook; adding a working per-row <select> to the list is
 * a new row action explicitly out of scope for #41 (SPEC §3.5).
 */
final class TicketsTablePartialRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/Unit/Support/template_stubs.php';
    }

    private function l10n(): object
    {
        return new class {
            public function getLanguageCode(): string
            {
                return 'en';
            }

            /** @param array<int|string, mixed> $parameters */
            public function t(string $text, array $parameters = []): string
            {
                return $parameters === [] ? $text : vsprintf($text, $parameters);
            }
        };
    }

    private function urlGenerator(): object
    {
        return new class {
            /** @param array<string, mixed> $params */
            public function linkToRoute(string $route, array $params = []): string
            {
                return '/apps/ticketcheck/tickets/' . (int)($params['id'] ?? 0);
            }
        };
    }

    private function ticket(int $id, array $overrides = []): Ticket
    {
        $ticket = new Ticket();
        $ticket->setId($id);
        $ticket->setTicketNumber('TC-' . (1000 + $id));
        $ticket->setTitle($overrides['title'] ?? ('Ticket ' . $id));
        $ticket->setDescription($overrides['description'] ?? ('Description ' . $id));
        $ticket->setCustomerName($overrides['customer'] ?? 'Jane Customer');
        $ticket->setCategory(array_key_exists('category', $overrides) ? $overrides['category'] : 'bug');
        $ticket->setStatus($overrides['status'] ?? 'new');
        $ticket->setPriority($overrides['priority'] ?? 'high');
        $ticket->setAssignedTo(array_key_exists('assigned', $overrides) ? $overrides['assigned'] : 'alice');
        $ticket->setCreatedAt(new \DateTime('-2 days'));
        $ticket->setUpdatedAt(new \DateTime('-1 day'));
        return $ticket;
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars): string
    {
        $file = dirname(__DIR__, 3) . '/templates/common/tickets-table.php';
        self::assertFileExists($file);
        $_ = array_merge([
            'l' => $this->l10n(),
            'urlGenerator' => $this->urlGenerator(),
            'localeFormat' => null,
            'tickets' => [$this->ticket(1), $this->ticket(2, ['status' => 'in_progress', 'assigned' => null, 'category' => ''])],
            'assigneeNameMap' => ['alice' => 'Alice Agent'],
            'coAssigneeMap' => [],
            'statusLabelMap' => [],
            'categoryLabelMap' => ['bug' => 'Bug report'],
            'ticketResourceMap' => [],
            'projectNameMap' => [],
        ], $vars);

        ob_start();
        try {
            include $file;
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function testFullTicketsModeRendersCheckboxesRowHrefsAndStatusHook(): void
    {
        $html = $this->render([
            'showSelect' => true,
            'showColgroup' => true,
            'rowClickable' => true,
            'showDescription' => true,
            'tableExtraClass' => 'tc-tickets-table',
            'tableCaption' => 'tickets_list_section',
            'cardsAriaLabel' => 'tickets_list_section',
        ]);

        // Two tickets × (table checkbox + card checkbox).
        self::assertSame(4, substr_count($html, 'class="ticket-checkbox"'));
        self::assertStringContainsString('data-ticket-id="1"', $html);

        // Row click navigation on both <tr> and card <li> (one each per ticket).
        self::assertSame(2, substr_count($html, 'data-list-row-href="/apps/ticketcheck/tickets/1"'));

        // Status badge + hook (the actual /tickets status control).
        self::assertStringContainsString('data-ticket-status="new"', $html);
        self::assertStringContainsString('helpdesk-badge--new', $html);
        self::assertStringContainsString('status_new', $html);

        // All nine staff columns.
        foreach (['tickets_table_header_select', '>title<', '>customer<', '>created<', '>category<', '>status<', '>priority<', '>assigned_to<', '>actions<'] as $header) {
            self::assertStringContainsString($header, $html, "missing header {$header}");
        }
        self::assertStringContainsString('tc-tickets-table__col-assignee', $html);

        // Card mirror + tablecards convention.
        self::assertStringContainsString('tc-list-cards', $html);
        self::assertStringContainsString('tablecards:ok', $html);

        // Assignee display name resolves through the map (never raw uid-only).
        self::assertStringContainsString('Alice Agent', $html);
        self::assertStringContainsString('Bug report', $html);
    }

    public function testProjectModeRendersNoSelectOrRowClickButAllTriageFieldsAndHooks(): void
    {
        $html = $this->render([
            'showSelect' => false,
            'showProject' => false,
            'showRequester' => true,
            'showCreated' => true,
            'showCategory' => true,
            'showStatus' => true,
            'showPriority' => true,
            'showAssignee' => true,
            'showActions' => true,
            'showDescription' => false,
            'showColgroup' => false,
            'rowClickable' => false,
            'tableExtraClass' => 'tc-project-detail-tickets-table',
            'cardsExtraClass' => 'tc-project-detail-ticket-cards',
            'rowExtraClass' => 'tc-project-detail-ticket-row',
            'cardExtraClass' => 'tc-project-detail-ticket-card',
            'titleCellExtraClass' => 'tc-project-detail-tickets-table__title',
            'numberExtraClass' => 'tc-project-detail-tickets-table__num',
            'cardNumberExtraClass' => 'tc-project-detail-ticket-card__num',
            'rowDataHookName' => 'data-project-detail-ticket-row',
            'tableCaption' => 'recent_tickets',
            'cardsAriaLabel' => 'recent_tickets',
        ]);

        // No bulk selection and no whole-row navigation on the project surface.
        self::assertStringNotContainsString('ticket-checkbox', $html);
        self::assertStringNotContainsString('data-list-row-href', $html);
        self::assertStringNotContainsString('tc-list-row--clickable', $html);

        // Legacy project hooks preserved on table, rows and cards.
        self::assertStringContainsString('helpdesk-table tc-table tc-project-detail-tickets-table', $html);
        self::assertStringContainsString('<ul class="tc-list-cards tc-project-detail-ticket-cards"', $html);
        // One <tr> per ticket carries the project row class (accent classes may precede it).
        self::assertSame(2, substr_count($html, 'tc-project-detail-ticket-row"'), 'row class attribute closes once per <tr>');
        // Each id is stamped on both the <tr> and the card <li>.
        self::assertSame(2, substr_count($html, 'data-project-detail-ticket-row="1"'));
        self::assertSame(2, substr_count($html, 'data-project-detail-ticket-row="2"'));
        self::assertStringContainsString('tc-project-detail-ticket-card', $html);
        self::assertStringContainsString('tc-project-detail-tickets-table__title', $html);
        self::assertStringContainsString('tc-project-detail-tickets-table__num', $html);

        // AC-41-3 triage data: requester, category, assignee.
        self::assertStringContainsString('Jane Customer', $html);
        self::assertStringContainsString('Bug report', $html);
        self::assertStringContainsString('Alice Agent', $html);
        self::assertStringContainsString('>customer<', $html);
        self::assertStringContainsString('>category<', $html);
        self::assertStringContainsString('>assigned_to<', $html);

        // Explicit View action (shared actions partial), not row-click.
        self::assertStringContainsString('tc-list-inline-actions', $html);
        self::assertStringContainsString('href="/apps/ticketcheck/tickets/1"', $html);
        self::assertStringContainsString('aria-label="view_ticket_details"', $html);

        // Caption + card aria use the project label.
        self::assertStringContainsString('<caption class="tc-sr-only">recent_tickets</caption>', $html);
        self::assertStringContainsString('aria-label="recent_tickets"', $html);

        // Description excerpt is a /tickets-only card element.
        self::assertStringNotContainsString('helpdesk-ticket-card__description', $html);

        // The mobile mirror carries the same triage fields.
        self::assertStringContainsString('helpdesk-ticket-card__meta', $html);
        self::assertStringContainsString('helpdesk-ticket-card__assignee', $html);
    }

    public function testProjectColumnToggleRendersProjectNameForFutureCustomerSurface(): void
    {
        $html = $this->render([
            'showSelect' => false,
            'showProject' => true,
            'showRequester' => false,
            'showCategory' => false,
            'showAssignee' => false,
            'showColgroup' => true,
            'projectNameMap' => [7 => 'Acme rollout'],
        ]);

        // Default tickets have no project id → muted dash cell; the toggle
        // still emits the project header and cell contract.
        self::assertStringContainsString('>project<', $html);
        self::assertStringContainsString('tc-tickets-table__project', $html);
        self::assertStringContainsString('tc-tickets-table__col-project', $html);
    }

    public function testEmptyTicketsRendersNothingBecauseCallerOwnsEmptyState(): void
    {
        $html = $this->render(['tickets' => []]);
        self::assertSame('', trim($html));
    }

    public function testInvalidRowDataHookNameIsNotEmittedAsAttribute(): void
    {
        $html = $this->render([
            'rowDataHookName' => 'onmouseover=alert(1) data-x',
        ]);
        self::assertStringNotContainsString('onmouseover', $html);
        self::assertStringNotContainsString('alert(1)', $html);
    }
}
