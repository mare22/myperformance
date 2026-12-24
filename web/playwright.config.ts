import { defineConfig } from '@playwright/test'

/**
 * End-to-end checks against a running stack: E2E_BASE_URL is its address (`./mp e2e` passes the
 * stack's own; by hand it defaults to a local stack on the default port).
 *
 *   E2E_EMAIL=... E2E_PASSWORD_FILE=/path/600-file npm run e2e
 *
 * The browser is installed into node_modules (PLAYWRIGHT_BROWSERS_PATH=0, see package.json
 * "e2e:install"), never into the shared $HOME cache. Each walk needs a throwaway account of its
 * own (auth.spec.ts the one above; onboarding.spec.ts two that are new to the first-run setup, in
 * E2E_FIRST_RUN_EMAIL and E2E_FIRST_RUN_PASSWORD_FILE for the walk out of it and
 * E2E_FIRST_RUN_SAVE_EMAIL and E2E_FIRST_RUN_SAVE_PASSWORD_FILE for the walk through it) and is
 * skipped without it: `./mp e2e` makes all three, runs the specs and deletes the accounts.
 * Nothing here holds a secret.
 */
export default defineConfig({
  testDir: './e2e',
  timeout: 120_000,
  expect: { timeout: 15_000 },
  fullyParallel: false,
  workers: 1,
  retries: 0,
  reporter: [['list']],
  // Failure artifacts (screenshots, the page snapshot in error-context.md) can hold what was typed
  // into the form, passwords included. `./mp e2e` points this at its temp folder and deletes it.
  outputDir: process.env.E2E_OUTPUT_DIR ?? './test-results',
  use: {
    baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:8095',
    // a phone: the size the app is designed for first
    viewport: { width: 390, height: 844 },
    deviceScaleFactor: 3,
    isMobile: true,
    hasTouch: true,
    locale: 'sr-Latn-RS',
    timezoneId: 'Europe/Belgrade',
    // no trace: it would store the typed password and the session cookies on disk
    trace: 'off',
    screenshot: 'only-on-failure',
  },
  projects: [{ name: 'phone-chromium', use: { browserName: 'chromium' } }],
})
