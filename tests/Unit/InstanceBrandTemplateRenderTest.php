<?php

declare(strict_types=1);

/**
 * Render contracts for the #37/#38 branded surfaces:
 *  - templates/portal/login-unavailable.php: the "Sign in with <instance>"
 *    action appears only when a safe core login URL was supplied, the reason
 *    keeps role=alert, and all dynamic output is escaped;
 *  - templates/access-denied.php and templates/needs-role.php: the fallback
 *    "Back to %s" label is parameterized with the instance name.
 *
 * Runs without a Nextcloud kernel via the shared template stubs.
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class InstanceBrandTemplateRenderTest extends TestCase
{
    /**
     * @param array<string, mixed> $params
     */
    /**
     * Minimal IL10N stand-in: known branded keys keep their %s contract,
     * every other key renders as its msgid (deterministic for assertions).
     */
    private function fakeL10n(): object
    {
        return new class {
            /**
             * @param array<int, mixed> $parameters
             */
            public function t(string $text, array $parameters = []): string
            {
                $map = [
                    'portal_sign_in' => 'Sign in',
                    'portal_login_unavailable' => 'Sign in is currently disabled by your organisation.',
                    'portal_contact_admin' => 'If you cannot sign in, contact your helpdesk administrator.',
                    'sign_in_with_instance' => 'Sign in with %s',
                    'back_to_nextcloud' => 'Back to %s',
                ];
                $out = $map[$text] ?? $text;
                if ($parameters !== []) {
                    $out = str_replace('%s', (string)$parameters[0], $out);
                }
                return $out;
            }
        };
    }

    private function render(string $template, array $params): string
    {
        require_once __DIR__ . '/Support/template_stubs.php';

        $l = $this->fakeL10n();
        $_ = $params;
        ob_start();
        include dirname(__DIR__, 2) . '/templates/' . $template . '.php';
        return (string)ob_get_clean();
    }

    /**
     * @param array<string, mixed> $params
     */
    private function renderUnavailable(array $params): string
    {
        return $this->render('portal/login-unavailable', $params);
    }

    public function testRendersBrandedSignInActionWithSafeLoginUrl(): void
    {
        $html = $this->renderUnavailable([
            'reason' => 'Sign in is currently disabled by your organisation.',
            'ncLoginUrl' => '/index.php/login?redirect_url=%2Findex.php%2Fapps%2Fticketcheck%2Fportal%2Ftickets%2Fcreate',
            'instanceName' => 'Acme Workspace',
        ]);

        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('Sign in is currently disabled by your organisation.', $html);
        self::assertStringContainsString(
            'href="/index.php/login?redirect_url=%2Findex.php%2Fapps%2Fticketcheck%2Fportal%2Ftickets%2Fcreate"',
            $html,
        );
        self::assertStringContainsString('class="primary tc-btn"', $html);
        self::assertStringContainsString('Sign in with Acme Workspace', $html);
        self::assertStringContainsString('contact your helpdesk administrator', $html);
    }

    public function testOmitsSignInActionWhenNoLoginUrl(): void
    {
        $html = $this->renderUnavailable([
            'reason' => 'disabled',
            'instanceName' => 'Acme Workspace',
        ]);

        self::assertStringNotContainsString('<a ', $html);
        self::assertStringNotContainsString('Sign in with', $html);
        // The explanation and alert role are retained.
        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('disabled', $html);
    }

    public function testDefaultsBrandNameWhenInstanceNameMissing(): void
    {
        $html = $this->renderUnavailable([
            'reason' => '',
            'ncLoginUrl' => '/index.php/login',
        ]);

        self::assertStringContainsString('Sign in with Nextcloud', $html);
        // Empty reason falls back to the catalog unavailable message.
        self::assertStringContainsString('Sign in is currently disabled by your organisation.', $html);
    }

    public function testEscapesBrandNameAndLoginUrl(): void
    {
        $html = $this->renderUnavailable([
            'reason' => 'r',
            'ncLoginUrl' => '/login?x="><script>alert(1)</script>',
            'instanceName' => '<b>Acme</b>',
        ]);

        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;Acme&lt;/b&gt;', $html);
        // The attribute-breaking quote is encoded as well.
        self::assertStringContainsString('x=&quot;&gt;', $html);
    }

    public function testAccessDeniedFallbackLabelUsesInstanceName(): void
    {
        // No homeLabel passed — the template fallback must parameterize the key.
        $html = $this->render('access-denied', [
            'homeUrl' => '/apps/files',
            'portalUrl' => '',
            'message' => 'No access.',
            'instanceName' => 'Acme Workspace',
        ]);

        self::assertStringContainsString('Back to Acme Workspace', $html);
        self::assertStringContainsString('href="/apps/files"', $html);
        self::assertStringNotContainsString('Back to %s', $html);
    }

    public function testNeedsRoleFallbackLabelUsesInstanceName(): void
    {
        $html = $this->render('needs-role', [
            'homeUrl' => '/apps/files',
            'message' => 'No role yet.',
            'hint' => 'Ask an admin.',
            'instanceName' => 'Acme Workspace',
        ]);

        self::assertStringContainsString('Back to Acme Workspace', $html);
        self::assertStringContainsString('href="/apps/files"', $html);
        self::assertStringNotContainsString('Back to %s', $html);
    }

    public function testAccessDeniedUsesProvidedParameterizedLabelVerbatim(): void
    {
        // The middleware supplies the already-translated label; the template
        // must print it through ButtonHtml escaping without re-translating.
        $html = $this->render('access-denied', [
            'homeUrl' => '/logout',
            'homeLabel' => 'Zurück zu Acme Workspace',
            'instanceName' => 'Acme Workspace',
        ]);

        self::assertStringContainsString('Zurück zu Acme Workspace', $html);
    }

    public function testNavigationExitButtonUsesParameterizedInstanceName(): void
    {
        $urlGenerator = $this->createMock(\OCP\IURLGenerator::class);
        $urlGenerator->method('linkToDefaultPageUrl')->willReturn('/index.php/apps/files');
        $urlGenerator->method('linkToRoute')->willReturn('/index.php/apps/ticketcheck/portal/logout');

        $html = $this->render('common/navigation', [
            'navigation' => [],
            'navMode' => 'guest',
            'isGuest' => true,
            // NC-managed portal session renders the pinned "Back to %s" exit block.
            'isNcManagedPortalUser' => true,
            'instanceName' => 'Acme Workspace',
            'urlGenerator' => $urlGenerator,
            'urls' => [],
        ]);

        self::assertStringContainsString('tc-nav__exit-btn tc-nav__back-home', $html);
        // Link target/icons/classes unchanged by #38.
        self::assertStringContainsString('href="/index.php/apps/files"', $html);
        self::assertStringContainsString('tc-nav__icon', $html);
        self::assertStringContainsString('Back to Acme Workspace', $html);
        self::assertStringNotContainsString('Back to Nextcloud', $html);
        self::assertStringNotContainsString('%s', $html);
    }

    public function testNavigationExitButtonDefaultsBrandWhenParamMissing(): void
    {
        $urlGenerator = $this->createMock(\OCP\IURLGenerator::class);
        $urlGenerator->method('linkToDefaultPageUrl')->willReturn('/');
        $urlGenerator->method('linkToRoute')->willReturn('/logout');

        $html = $this->render('common/navigation', [
            'navigation' => [],
            'navMode' => 'guest',
            // Legacy param spelling: isRequester also opens the exit block.
            'isRequester' => true,
            'urlGenerator' => $urlGenerator,
            'urls' => [],
        ]);

        self::assertStringContainsString('Back to Nextcloud', $html);
    }
}
