<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * #35 — user-facing templates must never render raw user identifiers
 * (UIDs are opaque on OIDC/SAML/LDAP backends). Every uid-ish getter must go
 * through a display-name map/helper before reaching `p()`/`print`.
 *
 * Same signature as the farm gate `check-raw-identifier-render.py`.
 */
class RawIdentifierRenderContractTest extends TestCase
{
    /** uid-ish getters whose return value is a user identifier, not a name */
    private const UID_GETTERS = 'AssignedTo|CreatedBy|UserId|ActorUid|OwnerId|RequestedBy|ReporterUid|DeletedBy|EditedBy|ModifiedBy|ApprovedBy|ClaimedBy|UploadedBy|InvitedBy|UpdatedBy';

    public function testNoTemplateRendersRawUserIdentifier(): void
    {
        $root = dirname(__DIR__, 2) . '/templates';
        $pattern = '/\b(?:p|print_unescaped|print)\s*\(\s*\$[A-Za-z_]\w*->get(?:' . self::UID_GETTERS . ')\(\)\s*\)/';
        $hits = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $f) {
            if (!$f->isFile() || $f->getExtension() !== 'php') {
                continue;
            }
            foreach (file($f->getPathname()) as $i => $line) {
                if (preg_match($pattern, $line)) {
                    $hits[] = $f->getFilename() . ':' . ($i + 1);
                }
            }
        }
        $this->assertSame([], $hits, 'templates render raw user identifiers — resolve via display-name map first');
    }

    public function testTicketsListResolvesAssigneeThroughNameMap(): void
    {
        $tpl = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/tickets.php');
        $this->assertStringContainsString('assigneeNameMap', $tpl);
        $this->assertStringNotContainsString('p($ticket->getAssignedTo())', $tpl);
        $kanban = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/tickets-kanban.php');
        $this->assertStringContainsString('assigneeNameMap', $kanban);
    }
}
