// @ts-check
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');
const { ensureAuthenticated } = require('./helpers/auth-guard');

/**
 * Inbound-mail settings sub-page: deterministic UI behaviour proofs.
 * Live IMAP/SMTP handshakes are NOT exercised here (no real mailbox) — the
 * wire-level protocol coverage lives in tests/Unit/ImapSyncClientTest.php.
 */

const SECTION_URL = '/apps/ticketcheck/settings/inbound-mail';
const COMPOSE_DIR = path.resolve(__dirname, '..', '..', '..');

function dcExec(args) {
  return execFileSync('docker', ['compose', 'exec', '-T', ...args], {
    cwd: COMPOSE_DIR,
    encoding: 'utf8',
    timeout: 60_000,
  });
}

function occ(...args) {
  return dcExec(['-u', 'www-data', 'nextcloud', 'php', 'occ', ...args]);
}

async function openSection(page) {
  await page.goto(SECTION_URL, { waitUntil: 'domcontentloaded' });
  await ensureAuthenticated(page);
  await page.waitForSelector('#settings-inbound-mail-heading', { timeout: 30_000 });

  // Fixture hygiene: a leftover enabled mailbox (manual probe, interrupted
  // run) breaks the deterministic gating assertions — restore the disabled
  // baseline before each test.
  const requesttoken = await page.evaluate(() => document.head?.dataset?.requesttoken ?? '');
  if (requesttoken !== '') {
    const status = await page.request.get('/index.php/apps/ticketcheck/api/settings/inbound-imap/status', {
      headers: { requesttoken },
    });
    const data = await status.json().catch(() => null);
    if (data?.status?.enabled === true) {
      await page.request.post('/index.php/apps/ticketcheck/api/settings/inbound-imap/disable', {
        headers: { requesttoken },
      });
      // Status card renders server-side — reload so the healed state shows.
      await page.goto(SECTION_URL, { waitUntil: 'domcontentloaded' });
      await page.waitForSelector('#settings-inbound-mail-heading', { timeout: 30_000 });
    }
  }
}

test.describe('TicketCheck inbound-mail settings', () => {
  test.beforeAll(() => {
    // Fixture hygiene: a leftover successful connection test (manual probe,
    // interrupted run) keeps test_passed true and renders the Enable button
    // enabled — the gating assertions below require the untested baseline.
    // occ + graceful restart because appconfig is APCu-cached in web workers.
    try {
      execFileSync('docker', ['compose', 'ps', 'nextcloud'], { cwd: COMPOSE_DIR, encoding: 'utf8', timeout: 30_000 });
    } catch (e) {
      test.skip(true, 'docker compose stack not reachable: ' + String(e).slice(0, 200));
    }
    occ('config:app:delete', 'ticketcheck', 'inbound_imap_test_passed_hash');
    occ('config:app:delete', 'ticketcheck', 'inbound_imap_test_passed_at');
    dcExec(['nextcloud', 'apache2ctl', '-k', 'graceful']);
  });
  test('renders status card, form steps, and gated action buttons', async ({ page }) => {
    await openSection(page);

    await expect(page.locator('#tc-imap-status-card')).toBeVisible();
    await expect(page.locator('#tc-imap-status-line')).toBeVisible();
    await expect(page.locator('#tc-inbound-mail-form')).toBeVisible();

    // Numbered setup steps must render as identifiable fieldsets/cards.
    await expect(page.locator('#tc-imap-address')).toBeVisible();
    await expect(page.locator('#tc-imap-routing-table')).toBeVisible();

    // Enable stays disabled until a test run passed; disable until enabled.
    await expect(page.locator('#tc-imap-enable-btn')).toBeDisabled();
    await expect(page.locator('#tc-imap-disable-btn')).toBeDisabled();
    await expect(page.locator('#tc-imap-save-btn')).toBeEnabled();
  });

  test('auth-mode radio toggles password vs OAuth blocks', async ({ page }) => {
    await openSection(page);

    const passwordBlock = page.locator('#tc-imap-password-block');
    const oauthBlock = page.locator('#tc-imap-oauth-block');

    await page.locator('#tc-imap-auth-oauth').check();
    await expect(oauthBlock).toBeVisible();
    await expect(passwordBlock).toBeHidden();

    await page.locator('#tc-imap-auth-password').check();
    await expect(passwordBlock).toBeVisible();
    await expect(oauthBlock).toBeHidden();
  });

  test('send_via_smtp checkbox toggles the SMTP override fieldset', async ({ page }) => {
    await openSection(page);

    const smtpToggle = page.locator('#tc-imap-send-smtp');
    const smtpBlock = page.locator('#tc-imap-smtp-block');

    if (await smtpToggle.isChecked()) {
      await smtpToggle.uncheck();
    }
    await expect(smtpBlock).toBeHidden();

    await smtpToggle.check();
    await expect(smtpBlock).toBeVisible();
    await expect(page.locator('#tc-imap-smtp-host')).toBeVisible();
  });

  test('missing DSGVO ack renders inline field errors with aria-invalid', async ({ page }) => {
    await openSection(page);

    // Structurally valid form (native HTML5 validation passes), server rejects.
    await page.locator('#tc-imap-address').fill('e2e@example.com');
    const dsgvo = page.locator('#tc-imap-dsgvo');
    if (await dsgvo.isChecked()) {
      await dsgvo.uncheck();
    }

    const responsePromise = page.waitForResponse(
      (r) => r.url().includes('/api/settings/inbound-imap') && r.request().method() === 'POST',
    );
    await page.locator('#tc-imap-save-btn').click();
    const response = await responsePromise;
    expect(response.status()).toBe(422);

    // WCAG 3.3.1/3.3.3: named controls get aria-invalid + an inline error.
    await expect(page.locator('#tc-imap-dsgvo[aria-invalid="true"]')).toBeVisible();
    await expect(page.locator('.tc-field-error').first()).toBeVisible();
  });

  test('numeric routing key pins fields.routing error on the routing table', async ({ page }) => {
    await openSection(page);

    // Structurally valid form; server must reject the numeric map key.
    await page.locator('#tc-imap-address').fill('e2e@example.com');
    const dsgvo = page.locator('#tc-imap-dsgvo');
    if (!(await dsgvo.isChecked())) {
      await dsgvo.check();
    }
    // SMTP override off keeps its inputs out of the submitted payload.
    const smtpToggle = page.locator('#tc-imap-send-smtp');
    if (await smtpToggle.isChecked()) {
      await smtpToggle.uncheck();
    }
    await page.locator('#tc-imap-routing-add').click();
    await page.locator('input[name="route_key"]').last().fill('123');

    const responsePromise = page.waitForResponse(
      (r) => r.url().includes('/api/settings/inbound-imap') && r.request().method() === 'POST',
    );
    await page.locator('#tc-imap-save-btn').click();
    const response = await responsePromise;
    expect(response.status()).toBe(422);

    // The map-level field error pins to the table (data-field="routing").
    await expect(page.locator('#tc-imap-routing-table')).toHaveAttribute('aria-invalid', 'true');
    const err = page.locator('#tc-field-error-routing');
    await expect(err).toBeVisible();
    await expect(err).toContainText(/routing/i);

    // Result line surfaces the server message in error styling, not muted help.
    const result = page.locator('#tc-imap-result');
    await expect(result).toHaveClass(/helpdesk-form-error/);
    await expect(result).toHaveAttribute('role', 'alert');
  });

  test('hidden SMTP block cannot block save via native validation', async ({ page }) => {
    await openSection(page);

    await page.locator('#tc-imap-address').fill('e2e@example.com');
    const dsgvo = page.locator('#tc-imap-dsgvo');
    if (!(await dsgvo.isChecked())) {
      await dsgvo.check();
    }
    // Plain save — no orchestrated probe wanted in this test.
    await page.locator('#tc-imap-enable-after-test').uncheck();

    // Poison the hidden SMTP port, then hide the block: a disabled control is
    // exempt from constraint validation, so save must still reach the server.
    const smtpToggle = page.locator('#tc-imap-send-smtp');
    if (!(await smtpToggle.isChecked())) {
      await smtpToggle.check();
    }
    await page.locator('#tc-imap-smtp-port').fill('0');
    await smtpToggle.uncheck();
    await expect(page.locator('#tc-imap-smtp-port')).toBeDisabled();

    const responsePromise = page.waitForResponse(
      (r) => r.url().includes('/api/settings/inbound-imap') && r.request().method() === 'POST',
    );
    await page.locator('#tc-imap-save-btn').click();
    const response = await responsePromise;
    expect([200, 422]).toContain(response.status());
  });

  test('routing table add-row creates an editable row', async ({ page }) => {
    await openSection(page);

    const before = await page.locator('#tc-imap-routing-body tr').count();
    await page.locator('#tc-imap-routing-add').click();
    await expect(page.locator('#tc-imap-routing-body tr')).toHaveCount(before + 1);
  });

  test('orchestrated save keeps config and classifies the failure', async ({ page }) => {
    await openSection(page);

    // DEC-22/MH-27: single-request save → test → enable. With no usable
    // credential the probe cannot run — the response must still persist the
    // config, keep enabled=false, and carry an error_class for the reveal.
    await expect(page.locator('#tc-imap-enable-after-test')).toBeChecked();
    await page.locator('#tc-imap-address').fill('e2e-orchestrated@example.com');
    const dsgvo = page.locator('#tc-imap-dsgvo');
    if (!(await dsgvo.isChecked())) {
      await dsgvo.check();
    }
    await page.locator('#tc-imap-password').fill('');

    const responsePromise = page.waitForResponse(
      (r) => r.url().includes('/api/settings/inbound-imap') && r.request().method() === 'POST',
      { timeout: 60_000 },
    );
    await page.locator('#tc-imap-save-btn').click();
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.success).toBe(true);
    expect(data.enabled).toBe(false);
    // The stored secret may or may not exist in this env — the contract is
    // a classified failure + persisted config, not a specific class.
    expect(['auth', 'cert', 'network', 'private_host', 'blocked']).toContain(data.error_class);
    expect(data.status).toBeDefined();
    expect(data.status.address).toBe('e2e-orchestrated@example.com');
    expect(data.status.enabled).toBe(false);

    // The error surfaced on the result line (server message, error styling).
    const result = page.locator('#tc-imap-result');
    await expect(result).toHaveClass(/helpdesk-form-error/);
    await expect(result).not.toBeEmpty();
  });

  test('relay registry add / keep-token / remove roundtrip', async ({ page }) => {
    await openSection(page);

    // Form preconditions: valid mailbox address + DSGVO ack; plain save.
    await page.locator('#tc-imap-address').fill('e2e@example.com');
    const dsgvo = page.locator('#tc-imap-dsgvo');
    if (!(await dsgvo.isChecked())) {
      await dsgvo.check();
    }
    await page.locator('#tc-imap-enable-after-test').uncheck();

    const save = async () => {
      const responsePromise = page.waitForResponse(
        (r) => r.url().includes('/api/settings/inbound-imap') && r.request().method() === 'POST',
      );
      await page.locator('#tc-imap-save-btn').click();
      return responsePromise;
    };
    const removeAllRows = async () => {
      const rows = page.locator('#tc-imap-relay-body tr');
      while ((await rows.count()) > 0) {
        await rows.first().locator('.tc-imap-relay-remove').click();
      }
    };

    // Start clean (interrupted runs may leave a registry behind).
    await removeAllRows();
    await page.locator('#tc-imap-relay-authserv').fill('');
    expect((await save()).status()).toBe(200);
    await openSection(page);

    // OFF state: no phantom rows, table hidden, add button present.
    await expect(page.locator('#tc-imap-relay-body tr')).toHaveCount(0);
    await expect(page.locator('#tc-imap-relay-table-wrap')).toBeHidden();
    await expect(page.locator('#tc-imap-relay-add')).toBeVisible();

    // Add one relay with a token.
    await page.locator('#tc-imap-relay-add').click();
    const row = page.locator('#tc-imap-relay-body tr').last();
    await row.locator('input[name="relay_address"]').fill('relay-e2e@example.org');
    await row.locator('input[name="relay_token"]').fill('e2e_relay_token_123456');
    await page.locator('#tc-imap-relay-authserv').fill('mx.example.org');
    expect((await save()).status()).toBe(200);

    // Reload: the token is never echoed back; the row renders masked.
    await openSection(page);
    await expect(page.locator('#tc-imap-relay-body tr')).toHaveCount(1);
    const reloaded = page.locator('#tc-imap-relay-body tr').first();
    await expect(reloaded.locator('input[name="relay_address"]')).toHaveValue('relay-e2e@example.org');
    await expect(reloaded.locator('input[name="relay_token"]')).toHaveValue('');
    await expect(reloaded.locator('input[name="relay_token"]')).toHaveAttribute('placeholder', /keep current token/);
    await expect(page.locator('#tc-imap-relay-authserv')).toHaveValue('mx.example.org');
    // No scroll trap: the card-transform recipe keeps the table inside its
    // wrap at every project viewport, and cells carry data-cell labels.
    const overflow = await page.locator('#tc-imap-relay-table-wrap')
      .evaluate((el) => el.scrollWidth - el.clientWidth);
    expect(overflow).toBeLessThanOrEqual(1);
    expect(await reloaded.locator('td[data-cell]').count()).toBeGreaterThan(0);

    // Absent-preserve: save the untouched row again → token survives.
    expect((await save()).status()).toBe(200);
    await openSection(page);
    await expect(page.locator('#tc-imap-relay-body tr').first().locator('input[name="relay_token"]'))
      .toHaveAttribute('placeholder', /keep current token/);

    // Remove the only row (and the authserv value) → feature off again.
    await page.locator('#tc-imap-relay-body .tc-imap-relay-remove').first().click();
    await page.locator('#tc-imap-relay-authserv').fill('');
    expect((await save()).status()).toBe(200);
    await openSection(page);
    await expect(page.locator('#tc-imap-relay-body tr')).toHaveCount(0);
    await expect(page.locator('#tc-imap-relay-table-wrap')).toBeHidden();
  });

  test('relay invalid token renders inline field error on the table', async ({ page }) => {
    await openSection(page);
    await page.locator('#tc-imap-address').fill('e2e@example.com');
    const dsgvo = page.locator('#tc-imap-dsgvo');
    if (!(await dsgvo.isChecked())) {
      await dsgvo.check();
    }
    await page.locator('#tc-imap-enable-after-test').uncheck();

    await page.locator('#tc-imap-relay-add').click();
    const row = page.locator('#tc-imap-relay-body tr').last();
    // Browser-valid email, server-invalid token (too short) → the field map
    // must pin to the table, not a bare toast (api-security §5).
    await row.locator('input[name="relay_address"]').fill('relay-e2e2@example.org');
    await row.locator('input[name="relay_token"]').fill('short');

    const responsePromise = page.waitForResponse(
      (r) => r.url().includes('/api/settings/inbound-imap') && r.request().method() === 'POST',
    );
    await page.locator('#tc-imap-save-btn').click();
    expect((await responsePromise).status()).toBe(422);

    await expect(page.locator('#tc-imap-relay-table')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#tc-field-error-trusted_relays')).toBeVisible();
    // The invalid registry was rejected: nothing persisted.
    await openSection(page);
    await expect(page.locator('#tc-imap-relay-body tr')).toHaveCount(0);
  });

  test('status endpoint never returns secrets', async ({ page }) => {
    await openSection(page);

    const status = await page.evaluate(async () => {
      const r = await fetch('/apps/ticketcheck/api/settings/inbound-imap/status', {
        headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
        credentials: 'same-origin',
      });
      return { code: r.status, body: await r.text() };
    });

    expect(status.code).toBe(200);
    const body = JSON.parse(status.body);
    const s = body.status || {};
    // Only boolean *_set/has_* markers — never values.
    expect(s.password).toBeUndefined();
    expect(s.access_token).toBeUndefined();
    expect(s.refresh_token).toBeUndefined();
    expect(s.client_secret).toBeUndefined();
    expect((s.smtp || {}).password).toBeUndefined();
    expect(typeof s.has_password).toBe('boolean');
    expect(typeof s.has_oauth_tokens).toBe('boolean');
  });
});
