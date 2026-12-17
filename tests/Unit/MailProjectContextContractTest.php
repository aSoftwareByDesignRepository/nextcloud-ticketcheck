<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * #34 — ticket-scoped notification mails must name their project scope:
 * "[<App>] [<Project>] <subject>" plus a "Project: <name>" row in both
 * HTML and text bodies. Members of several projects otherwise cannot
 * tell which project a ticket mail belongs to.
 *
 * Structural contract: every ticket-scoped subject composition goes
 * through ticketSubject(), and every ticket-mail body path emits the
 * shared projectRowHtml()/projectRowText() row.
 */
class MailProjectContextContractTest extends TestCase
{
    private const SOURCE = __DIR__ . '/../../lib/Service/EmailService.php';

    /** @return array<string, string> method name => method body */
    private function methodBodies(string $src): array
    {
        preg_match_all('/function (\w+)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE);
        $bodies = [];
        foreach ($m[1] as $i => [$name, $offset]) {
            $end = $m[1][$i + 1][1] ?? strlen($src);
            $bodies[$name] = substr($src, $offset, $end - $offset);
        }
        return $bodies;
    }

    public function testTicketScopedSubjectsGoThroughTicketSubject(): void
    {
        $src = (string) file_get_contents(self::SOURCE);
        $hits = [];
        preg_match_all("/sprintf\\(\\s*'\\[%s\\] %s',\\s*\\$appName/", $src, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [, $offset]) {
            // A raw "[<App>] <subject>" composition is only legal when the
            // subject does not interpolate ticket data — ticket-scoped
            // subjects must flow through ticketSubject() instead.
            $window = substr($src, $offset, 400);
            if (str_contains($window, '$ticket->get')) {
                $hits[] = substr_count(substr($src, 0, $offset), "\n") + 1;
            }
        }
        $this->assertSame([], $hits, 'ticket-scoped subject built without ticketSubject() at lines: ' . implode(', ', $hits));
    }

    public function testTicketMailBodiesEmitProjectRow(): void
    {
        $src = (string) file_get_contents(self::SOURCE);
        $bodies = $this->methodBodies($src);

        $expectations = [
            'renderTicketCreatedEmail' => 'projectRowHtml',
            'renderTicketCreatedEmailText' => 'projectRowText',
            'renderTicketUpdatedEmail' => 'projectRowHtml',
            'renderTicketUpdatedEmailText' => 'projectRowText',
            'renderStatusChangedEmail' => 'projectRowHtml',
            'renderStatusChangedEmailText' => 'projectRowText',
            'renderNewCommentEmail' => 'projectRowHtml',
            'renderNewCommentEmailText' => 'projectRowText',
            'renderAssignmentEmail' => 'projectRowHtml',
            'renderAssignmentEmailText' => 'projectRowText',
            'sendInternalNewTicketNotification' => 'projectRowHtml',
            'sendInternalCustomerCommentNotification' => 'projectRowHtml',
            'sendExternalLegDigest' => 'projectRowHtml',
        ];
        foreach ($expectations as $method => $needle) {
            $this->assertArrayHasKey($method, $bodies);
            $this->assertStringContainsString(
                $needle . '(', $bodies[$method],
                "$method must emit the shared project-scope row (#34)"
            );
        }
    }

    public function testTicketScopedSendersUseTicketSubject(): void
    {
        $src = (string) file_get_contents(self::SOURCE);
        $bodies = $this->methodBodies($src);

        foreach ([
            'sendTicketCreatedNotification',
            'sendTicketUpdatedNotification',
            'sendStatusChangedNotification',
            'sendNewCommentNotification',
            'sendAssignmentNotification',
            'sendInternalNewTicketNotification',
            'sendInternalCustomerCommentNotification',
            'sendExternalLegDigest',
        ] as $method) {
            $this->assertArrayHasKey($method, $bodies);
            $this->assertStringContainsString(
                'ticketSubject(', $bodies[$method],
                "$method must compose subjects via ticketSubject() (#34)"
            );
        }
    }

    public function testSubjectProjectSegmentIsHeaderSanitized(): void
    {
        $src = (string) file_get_contents(self::SOURCE);
        $bodies = $this->methodBodies($src);
        $this->assertStringContainsString(
            'emailHeaderSanitizer->sanitize(', $bodies['ticketSubject'],
            'project name enters a mail header — it must pass through EmailHeaderSanitizer'
        );
    }
}
