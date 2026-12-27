const fs = require('fs');
const path = require('path');
const { defineConfig, devices } = require('@playwright/test');

function resolveStorageState() {
  if (process.env.E2E_STORAGE_STATE) {
    const resolved = path.resolve(process.env.E2E_STORAGE_STATE);
    return fs.existsSync(resolved) ? resolved : undefined;
  }
  const autoPath = path.join(__dirname, '.auth', 'storage-state.json');
  if ((process.env.E2E_USER && (process.env.E2E_PASSWORD || process.env.E2E_PASS)) && fs.existsSync(autoPath)) {
    return autoPath;
  }
  return undefined;
}


// Specs that mutate shared instance/account state must never interleave with
// the parallel viewport pool. They run once, serialized after both viewport
// projects, using the family STATEFUL_SPECS project-chain recipe. Targeted
// local runs can use `--no-deps` when the parallel pool is irrelevant.
const STATEFUL_SPECS = [
  // Flips app-access/intake/time-capture config and temporarily rewrites
  // requester group intake links; restores exact pre-test values in finally.
  /atlas-fm-mail-access\.contract\.spec\.js/,
  // Changes and restores the shared unaliased NC-guest fixture password.
  /api-mutations-ncguest-password\.spec\.js/,
];
const COMMON_TEST_IGNORE = [/capture-screenshot-matrix\.spec\.js/];

const chromiumExecutablePath = process.env.E2E_CHROMIUM_EXECUTABLE || undefined;
const baseURL = (process.env.E2E_BASE || process.env.BASE_URL || process.env.NC_BASE_URL || 'http://127.0.0.1:8081').replace(/\/$/, '');

module.exports = defineConfig({
  globalSetup: require.resolve('./e2e/global-setup.js'),
  testDir: './e2e',
  globalTeardown: './e2e/global-teardown.mjs',

  timeout: 60_000,
  expect: {
    timeout: 10_000,
    toHaveScreenshot: {
      animations: 'disabled',
      caret: 'hide',
      maxDiffPixelRatio: 0.04,
    },
  },
  use: {
    baseURL,
    headless: true,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
    launchOptions: chromiumExecutablePath ? { executablePath: chromiumExecutablePath } : {},
    // Default = agent/staff. Guest specs override via test.use({ storageState }).
    storageState: resolveStorageState(),
  },
  projects: [
    {
      name: 'chromium-1280',
      testIgnore: [...COMMON_TEST_IGNORE, ...STATEFUL_SPECS],
      use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 } },
    },
    {
      name: 'chromium-320',
      testIgnore: [...COMMON_TEST_IGNORE, ...STATEFUL_SPECS],
      use: { ...devices['Desktop Chrome'], viewport: { width: 320, height: 640 } },
    },
    ...STATEFUL_SPECS.map((match, i) => ({
      name: `stateful-${i}`,
      testMatch: match,
      dependencies: i === 0 ? ['chromium-1280', 'chromium-320'] : [`stateful-${i - 1}`],
      workers: 1,
      use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 } },
    })),
  ],
  reporter: [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]],
});
