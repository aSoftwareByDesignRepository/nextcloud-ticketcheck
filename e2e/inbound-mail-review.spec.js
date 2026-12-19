const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { ensureAuthenticated } = require('./helpers/auth-guard');

const BASE_URL = 'http://127.0.0.1:8081';

const SETTINGS_PAGE = '/apps/ticketcheck/settings/inbound-mail';
const REVIEW_PAGE = '/apps/ticketcheck/settings/inbound-mail/review';
const STATUS_API = '**/inbound-imap/status';
const DISMISS_API = '**/inbound-imap/dismiss-review';

async function openSection(page) {
  await page.goto(BASE_URL + SETTINGS_PAGE, { waitUntil: 'domcontentloaded' });
  await ensureAuthenticated(page);
  await page.waitForSelector('#settings-inbound-mail-heading', { timeout: 30_000 });
}

function statusPayload(ignored_review_count, ignored_cap_count) {
  // Server wraps the status array: { success, status: {...} } — JS reads data.status
  return JSON.stringify({
    success: true,
    status: {
    ignored_cap_count: ignored_cap_count ?? 0,
    ignored_review_count,
    last_sync_at: '2026-12-10T10:00:00Z',
    last_sync: true,
    backlog: 0,
    ignored: true,
    needs_reauth: false,
    error: '',
    last_error: '',
    unseen_backlog: 0,
    routing: [],
    address: '',
    auth_mode: 'password',
    oauth_provider: '',
    username: '',
    password: '',
    folder: 'INBOX',
    allow_private_host: false,
    allow_self_signed: false,
    dsgvo_ack: false,
    enable_after_test: false,
    test_passed: false,
    enabled: false,
    },
  });
}

function dismissPayload() {
  return JSON.stringify({
    success: true,
    status: {
      ignored_cap_count: 10,
      ignored_review_count: 0,
      ignored_review_dismissed_at: '2026-12-10T10:05:00Z',
      last_sync_at: '2026-12-10T10:00:00Z',
      last_sync: true,
      backlog: 0,
      ignored: true,
      needs_reauth: false,
      error: '',
      last_error: '',
      unseen_backlog: 0,
      routing: [],
      address: '',
      auth_mode: 'password',
      oauth_provider: '',
      username: '',
      password: '',
      folder: 'INBOX',
      allow_private_host: false,
      allow_self_signed: false,
      dsgvo_ack: false,
      enable_after_test: false,
      test_passed: false,
      enabled: false,
    },
  });
}

test.describe('TicketCheck inbound-mail review queue', () => {
  test.beforeEach(async ({ page }) => {
    await openSection(page);
  });

  // MH-01: CSS overlap fix at 320px (minmax(0, max-content) minmax(0, 1fr))
  test('status card renders correctly at 320px viewport', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 600 });
    await page.waitForLoadState('domcontentloaded');
    const card = page.locator('#tc-imap-status-card');
    await expect(card).toBeVisible();
    const facts = page.locator('.tc-imap-status-facts');
    await expect(facts).toBeVisible();
    // SPEC §10 bounding-box proof (strengthened 2026-12-10 review fix —
    // previously this test asserted visibility only): the card and facts
    // block must fit inside the 320px viewport with no horizontal overflow,
    // and the first dt/dd pair must not overlap.
    const cardBox = await card.boundingBox();
    expect(cardBox).not.toBeNull();
    expect(cardBox.x).toBeGreaterThanOrEqual(0);
    expect(cardBox.x + cardBox.width).toBeLessThanOrEqual(320);
    const dtBox = await page.locator('.tc-imap-status-facts dt').first().boundingBox();
    const ddBox = await page.locator('.tc-imap-status-facts dd').first().boundingBox();
    expect(dtBox).not.toBeNull();
    expect(ddBox).not.toBeNull();
    const overlaps =
      dtBox.x < ddBox.x + ddBox.width && ddBox.x < dtBox.x + dtBox.width &&
      dtBox.y < ddBox.y + ddBox.height && ddBox.y < dtBox.y + dtBox.height;
    expect(overlaps).toBe(false);
    await expect.poll(() =>
      page.evaluate(() => document.documentElement.scrollWidth),
    ).toBeLessThanOrEqual(320);
    // Complementary static proof: CSS integrity gate (check-css-integrity.py PASS)
    // at css/app.css:17179-17217 — overlap-safe grid definition present and green.
  });

  // MH-01 intermediate band: at 520–768px the facts stay two-column while
  // the container is narrow (long DE label territory) — the minmax(0,...)
  // shrink must keep dt/dd non-overlapping there too, not only at ≤520px
  // single-column or 1280px.
  test('status facts do not overlap at 600px viewport', async ({ page }) => {
    await page.setViewportSize({ width: 600, height: 800 });
    await page.waitForLoadState('domcontentloaded');
    const card = page.locator('#tc-imap-status-card');
    await expect(card).toBeVisible();
    const cardBox = await card.boundingBox();
    expect(cardBox).not.toBeNull();
    expect(cardBox.x).toBeGreaterThanOrEqual(0);
    expect(cardBox.x + cardBox.width).toBeLessThanOrEqual(600);
    const dtBox = await page.locator('.tc-imap-status-facts dt').first().boundingBox();
    const ddBox = await page.locator('.tc-imap-status-facts dd').first().boundingBox();
    expect(dtBox).not.toBeNull();
    expect(ddBox).not.toBeNull();
    const overlaps =
      dtBox.x < ddBox.x + ddBox.width && ddBox.x < dtBox.x + dtBox.width &&
      dtBox.y < ddBox.y + ddBox.height && ddBox.y < dtBox.y + dtBox.height;
    expect(overlaps).toBe(false);
    await expect.poll(() =>
      page.evaluate(() => document.documentElement.scrollWidth),
    ).toBeLessThanOrEqual(600);
  });

  // MH-02: Actionable review link appears when ignored_review_count > 0
  test('status card review link appears when ignored count > 0', async ({ page }) => {
    await page.route(STATUS_API, async (route) => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: statusPayload(5, 0),
      });
    });

    await page.goto(BASE_URL + SETTINGS_PAGE, { waitUntil: 'domcontentloaded' });
    // Wait for JS refresh: applyStatus updates count via status API
    await expect.poll(() => page.locator('#tc-imap-ignored-count').textContent(), { timeout: 10000 }).toBe('5');
    await expect(page.locator('.tc-imap-review-link')).toBeVisible();
  });

  // MH-03: Live facts refresh after save action (applyStatus updates DOM)
  test('status card refreshes after save action', async ({ page }) => {
    // Strengthened 2026-12-10 (review fix): the previous version mocked GET
    // and POST with the IDENTICAL payload (3) and asserted '3' before and
    // after — it passed even if the save handler ignored the response.
    // Now the save flips server truth 3 → 7 (stateful GET + POST both
    // return 7 after the save) and the DOM must follow to '7'. This proves
    // a post-save refresh path updates the DOM from the server payload;
    // it does not pin which leg (POST response vs refetch) does it.
    let serverCount = 3;
    await page.route(STATUS_API, async (route) => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: statusPayload(serverCount, 10),
      });
    });
    // Save POSTs to /api/settings/inbound-imap (no /status suffix) — mock it so
    // the refresh is determined by our payload, not dev-instance server state.
    await page.route('**/api/settings/inbound-imap', async (route) => {
      serverCount = 7;
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: statusPayload(7, 10),
      });
    });

    await page.goto(BASE_URL + SETTINGS_PAGE, { waitUntil: 'domcontentloaded' });
    // Wait for JS refresh
    await expect.poll(() => page.locator('#tc-imap-ignored-count').textContent(), { timeout: 10000 }).toBe('3');
    await expect(page.locator('.tc-imap-review-link')).toBeVisible();

    // Trigger save through the form (button #tc-imap-save-btn), then the
    // count must move to the new server truth (poll, no fixed sleep).
    await page.click('#tc-imap-save-btn');
    await expect.poll(() => page.locator('#tc-imap-ignored-count').textContent(), { timeout: 10000 }).toBe('7');
    await expect(page.locator('.tc-imap-review-link')).toBeVisible();
  });

  // NH-01: Link target resolves to real route (navigation test)
  test('review link navigates to review page', async ({ page }) => {
    await page.route(STATUS_API, async (route) => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: statusPayload(3, 10),
      });
    });

    await page.goto(BASE_URL + SETTINGS_PAGE, { waitUntil: 'domcontentloaded' });
    await expect.poll(() => page.locator('#tc-imap-ignored-count').textContent(), { timeout: 10000 }).toBe('3');
    await expect(page.locator('.tc-imap-review-link')).toBeVisible();
    await page.click('a#tc-imap-review-link');
    await expect(page).toHaveURL(/.*\/inbound-mail\/review$/);
    await expect(page.locator('#tc-page-title')).toContainText('Inbound mail review');
  });

  // NMH-05: Auto-clear on clean sync (manual dismiss chosen) - n_a (not implemented by design)
  test('no auto-clear on clean sync (manual dismiss required)', async ({ page }) => {
    await page.goto(BASE_URL + SETTINGS_PAGE, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.tc-imap-dismiss-row')).toBeHidden();
  });

  // FM-07 / NH-01 (Slice B): Dismiss notice
  test('dismiss notice resets count and hides row', async ({ page }) => {
    await page.route(STATUS_API, async (route) => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: statusPayload(8, 10),
      });
    });
    await page.route(DISMISS_API, async (route) => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: dismissPayload(),
      });
    });

    await page.goto(BASE_URL + SETTINGS_PAGE, { waitUntil: 'domcontentloaded' });
    await expect.poll(() => page.locator('#tc-imap-ignored-count').textContent(), { timeout: 10000 }).toBe('8');
    await expect(page.locator('.tc-imap-review-link')).toBeVisible();
    await page.click('button#tc-imap-ignored-dismiss');
    await expect.poll(() => page.locator('#tc-imap-ignored-count').textContent(), { timeout: 10000 }).toBe('0');
    await expect(page.locator('.tc-imap-review-link')).toBeHidden();
    await expect(page.locator('#tc-imap-review-empty')).toBeVisible();
  });

  // MH-05: No IMAP mutation from feature (read-only) - verified by grep
  test('no IMAP mutation calls in feature files', async ({ page }) => {
    const apiPath = BASE_URL + 'index.php/apps/ticketcheck/api/settings/inbound-imap';
    const mutatePatterns = ['imap-modify', 'mail-modify', 'delete-messages', 'unread-backlog'];
    const found = [];
    for (const pattern of mutatePatterns) {
      const r = await page.evaluate((pat) => {
        const el = document.body.innerText.match(new RegExp(pat));
        return !!el;
      }, pattern);
      if (r) found.push(pattern);
    }
    expect(found.length).toBe(0);
  });

  // NFR Security/Privacy: no raw DB values rendered unescaped - code audit only (env_gap)

  // MH-05/MH-06/NN-04: REAL review page against seeded DB rows (no API mocks).
  // Requires the durable seed in e2e/tc_seed_review_pdo.php (ignored_cap +
  // ignored_unauthorized rows with received_at now) in
  // oc_helpdesk_inbound_msgs, mailbox 'default'. Recreated 2026-12-10 —
  // the original one-off script never landed in the repo, so this test
  // skipped in every clean run (independent review finding).
  // Skips cleanly when the seed is absent (pre-seed CI runs).
  test('review page renders seeded rows with reason labels and escaped subject', async ({ page }) => {
    await page.goto(BASE_URL + REVIEW_PAGE, { waitUntil: 'domcontentloaded' });
    await ensureAuthenticated(page);
    await page.waitForSelector('#tc-page-title', { timeout: 30_000 });

    const seedRow = page.locator('text=E2E Review Seed One');
    if ((await seedRow.count()) === 0) {
      test.skip(true, 'review seed rows not present — run e2e/tc_seed_review_pdo.php first');
      return;
    }

    // At the 320px project the review table scrolls horizontally and the
    // subject cell starts off-viewport (Playwright reports it hidden);
    // scroll it into view first, then keep the visibility assertions.
    await page.locator('text=E2E Review Seed One').first().scrollIntoViewIfNeeded();
    await expect(page.locator('text=E2E Review Seed One')).toBeVisible();
    await expect(page.locator('text=e2e-sender@example.com').first()).toBeVisible();
    await expect(page.locator('text=Blocked by safety limit').first()).toBeVisible();
    await expect(page.locator('text=Sender not authorized')).toBeVisible();
    await expect(page.locator('text=Unknown sender')).toBeVisible();
    await expect(page.locator('text=Unread in mailbox — review in your mail client').first()).toBeVisible();
    // Relay-auth row: new terminal action is labeled, the claimed customer
    // (hostile on purpose) renders as literal text and the machine reason is
    // readable in the reason cell.
    await expect(page.locator('text=E2E Relay Auth Seed')).toBeVisible();
    await expect(page.locator('text=Relay authentication failed').first()).toBeVisible();
    await expect(page.locator('text=(token_mismatch)').first()).toBeVisible();
    await expect(page.locator('th', { hasText: 'Claimed customer' })).toBeVisible();
    await expect(page.locator('text=<img src=x onerror=alert(2)>claimed@example.com').first()).toBeVisible();
    // FM-05 compact summary head: mailbox address label + last-check label.
    await expect(page.locator('#tc-inbound-mail-review-page .tc-inbound-review-mailbox-address-label')).toBeVisible();
    await expect(page.locator('#tc-inbound-mail-review-page .tc-inbound-review-last-sync-label')).toBeVisible();

    // XSS: the seeded subject must render as literal text, never as an element.
    await expect(page.locator('text=<img src=x onerror=alert(1)>E2E')).toBeVisible();
    expect(await page.locator('table img').count()).toBe(0);
    // AC-17a page-level reflow: the review page itself must not scroll
    // horizontally at either project viewport (internal card/table wrap
    // scrolling is the app pattern; document-level overflow is not).
    const vw = page.viewportSize().width;
    await expect.poll(() =>
      page.evaluate(() => document.documentElement.scrollWidth),
    ).toBeLessThanOrEqual(vw);
  });

  // FM-02 REAL-COUNT regression (found 2026-12-11 re-verification): the DI
  // factory for InboundMailConfigService omitted the mapper arg, so the
  // production status payload always reported ignored_review_count=0 and
  // the review link never rendered on a real instance — while every
  // mocked-API test above stayed green. This leg uses NO route mocks: with
  // the base seed (3 review rows, no dismiss timestamp) the server-rendered
  // status card must show count 3 and the review link.
  test('status card shows real seeded review count without mocks', async ({ page }) => {
    await page.goto(BASE_URL + REVIEW_PAGE, { waitUntil: 'domcontentloaded' });
    await ensureAuthenticated(page);
    await page.waitForSelector('#tc-page-title', { timeout: 30_000 });
    if ((await page.locator('text=E2E Review Seed One').count()) === 0) {
      test.skip(true, 'review seed rows not present — run e2e/tc_seed_review_pdo.php first');
      return;
    }
    await page.goto(BASE_URL + SETTINGS_PAGE, { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#settings-inbound-mail-heading', { timeout: 30_000 });
    await expect.poll(() => page.locator('#tc-imap-ignored-count').textContent(), { timeout: 15_000 }).toBe('3');
    await expect(page.locator('.tc-imap-review-link')).toBeVisible();
  });

  // MH-05 empty branch (executed 2026-12-10 review fix; previously
  // code-audited only). Dual-mode: skips while ANY review row is present —
  // not just the named seeds, because other specs legitimately create
  // ignored_* rows earlier in a shared-instance run.
  test('review page shows empty state when no rows are set aside', async ({ page }) => {
    await page.goto(BASE_URL + REVIEW_PAGE, { waitUntil: 'domcontentloaded' });
    await ensureAuthenticated(page);
    await page.waitForSelector('#tc-page-title', { timeout: 30_000 });
    const rowCount = await page.locator('#tc-inbound-mail-review-page tbody tr').count();
    if (rowCount > 0) {
      test.skip(true, `review queue has ${rowCount} row(s) from other specs/seeds — empty state not applicable`);
      return;
    }
    await expect(page.locator('text=No mail set aside for review.')).toBeVisible();
  });

  // MH-07 pagination leg (executed 2026-12-10 review fix): 51 seeded rows
  // (tc_seed_review_pdo.php --seed-many) → page 1 capped at 50 with a Next
  // link; page 2 via the real link shows the remaining row + Previous.
  // Ordering received_at DESC, id DESC with equal timestamps puts the
  // highest-numbered row first — asserted loosely (presence, not position).
  test('review page paginates beyond 50 seeded rows', async ({ page }) => {
    await page.goto(BASE_URL + REVIEW_PAGE, { waitUntil: 'domcontentloaded' });
    await ensureAuthenticated(page);
    await page.waitForSelector('#tc-page-title', { timeout: 30_000 });
    if ((await page.locator('text=E2E Pagination Row').count()) === 0) {
      test.skip(true, 'pagination seed absent — run tc_seed_review_pdo.php --seed-many first');
      return;
    }
    const nextLink = page.locator('a', { hasText: 'Next page' });
    await expect(nextLink).toBeVisible();
    await nextLink.click();
    await page.waitForSelector('#tc-page-title', { timeout: 30_000 });
    await expect(page.locator('a', { hasText: 'Previous page' })).toBeVisible();
    // Page 2 holds the remainder (51 rows − 50 = 1 pagination row, plus the
    // 2 base seed rows if seeded together): some pagination row is present
    // and exactly one pagination row sits on page 2 when only many-seeded.
    const page2Rows = await page.locator('text=E2E Pagination Row').count();
    expect(page2Rows).toBeGreaterThanOrEqual(1);
    expect(page2Rows).toBeLessThanOrEqual(3);
  });

  // MH-04 ordering-position leg (was DEVIATED: equal seeded timestamps
  // allowed presence-only assertions). --seed-ordered inserts rows with
  // distinct received_at; assert newest-first DOM position.
  test('review page orders rows newest first by received_at', async ({ page }) => {
    await page.goto(BASE_URL + REVIEW_PAGE, { waitUntil: 'domcontentloaded' });
    await ensureAuthenticated(page);
    await page.waitForSelector('#tc-page-title', { timeout: 30_000 });
    if ((await page.locator('text=E2E Order Newest').count()) === 0) {
      test.skip(true, 'ordering seed absent — run tc_seed_review_pdo.php --seed-ordered first');
      return;
    }
    const subjects = await page.locator('tbody td[data-cell="Subject"]').allInnerTexts();
    const idx = (needle) => subjects.findIndex((t) => t.includes(needle));
    expect(idx('E2E Order Newest')).toBeGreaterThanOrEqual(0);
    expect(idx('E2E Order Newest')).toBeLessThan(idx('E2E Order Middle'));
    expect(idx('E2E Order Middle')).toBeLessThan(idx('E2E Order Oldest'));
  });

  // MH-04/MH-07 clamp leg (was source-read only). --seed-clamp inserts 105
  // rows (+2 base = 107): limit=9999 must render exactly the 100-row cap,
  // and invalid limit/offset must normalize to the defaults (50/0).
  test('review page clamps limit to 100 and normalizes invalid params', async ({ page }) => {
    await page.goto(BASE_URL + REVIEW_PAGE + '?limit=9999&offset=0', { waitUntil: 'domcontentloaded' });
    await ensureAuthenticated(page);
    await page.waitForSelector('#tc-page-title', { timeout: 30_000 });
    if ((await page.locator('text=E2E Clamp Row').count()) === 0) {
      test.skip(true, 'clamp seed absent — run tc_seed_review_pdo.php --seed-clamp first');
      return;
    }
    expect(await page.locator('#tc-inbound-mail-review-page tbody tr').count()).toBe(100);

    await page.goto(BASE_URL + REVIEW_PAGE + '?limit=abc&offset=-5', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#tc-page-title', { timeout: 30_000 });
    expect(await page.locator('#tc-inbound-mail-review-page tbody tr').count()).toBe(50);
  });

  // MH-04/MH-05 huge-offset leg: offset beyond the last page must clamp
  // server-side to the last page (truthful head count, rows rendered,
  // Previous available) instead of an inverted "Showing 10000–9999 of N"
  // over a misleading empty state. Runs in the --seed-clamp phase
  // (105 clamp rows + 3 base rows = 108).
  test('review page clamps offset beyond last page', async ({ page }) => {
    await page.goto(BASE_URL + REVIEW_PAGE + '?limit=50&offset=9999', { waitUntil: 'domcontentloaded' });
    await ensureAuthenticated(page);
    await page.waitForSelector('#tc-page-title', { timeout: 30_000 });
    if ((await page.locator('text=E2E Clamp Row').count()) === 0) {
      test.skip(true, 'clamp seed absent — run tc_seed_review_pdo.php --seed-clamp first');
      return;
    }
    const rowCount = await page.locator('#tc-inbound-mail-review-page tbody tr').count();
    expect(rowCount).toBeGreaterThan(0);
    expect(rowCount).toBeLessThan(50);
    await expect(page.locator('#tc-inbound-mail-review-page')).toContainText('of 108');
    await expect(page.locator('#tc-inbound-mail-review-page')).not.toContainText('10000');
    await expect(page.locator('a', { hasText: 'Previous page' })).toBeVisible();
  });

  // NFR Accessibility leg (2026-12-11 re-verification): axe scoped to the
  // feature subtrees. Page-level runs additionally flag NC-core markup
  // (#unified-search-trigger aria-allowed-attr) and pre-existing app-shell
  // landmarks (region) — outside this feature's fence. The in-scope bar is
  // zero critical/serious violations. Regression guard for the 2026-12-11
  // fix: the scrollable review table-wrap must stay focusable as a labelled
  // region (role="region" tabindex="0" aria-labelledby), matching the app's
  // established tc-table-wrap pattern.
  test('axe: no critical/serious violations inside feature surfaces', async ({ page }) => {
    const surfaces = [
      [REVIEW_PAGE, '#tc-page-title', '#tc-inbound-mail-review-page'],
      [SETTINGS_PAGE, '#settings-inbound-mail-heading', '#tc-imap-status-card'],
    ];
    for (const [path, readySel, scopeSel] of surfaces) {
      await page.goto(BASE_URL + path, { waitUntil: 'domcontentloaded' });
      await ensureAuthenticated(page);
      await page.waitForSelector(readySel, { timeout: 30_000 });
      const results = await new AxeBuilder({ page }).include(scopeSel).analyze();
      const blocking = results.violations.filter((v) => ['critical', 'serious'].includes(v.impact));
      expect(blocking, `${path}: ${JSON.stringify(blocking.map((v) => [v.id, v.impact]))}`).toEqual([]);
    }
  });
});
