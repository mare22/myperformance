import { randomBytes } from 'node:crypto'
import { existsSync, readFileSync, statSync } from 'node:fs'
import { extname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { expect, test, type BrowserContext, type Page } from '@playwright/test'

/**
 * The first run, end to end, on a phone viewport against a real deployment: an account that has
 * not been through the first-run setup signs in with its temporary password and replaces it; the
 * app then opens on /onboarding whatever screen was asked for; a step is in the address, so a
 * reload stays on it; "Preskoči sve" marks the setup done and opens Danas; a reload stays there;
 * and the setup is from then on only a screen that opens by its address.
 *
 * Needs a throwaway account WITHOUT two-factor, with a temporary password, that has not been
 * through the setup, as `mp:e2e-user create --setup --first-run` makes one (`./mp e2e` does it
 * all):
 *   E2E_FIRST_RUN_EMAIL         its email
 *   E2E_FIRST_RUN_PASSWORD_FILE a file holding its temporary password (read here, never printed)
 * The spec changes the account's password and finishes its setup, so it runs once per account.
 * Delete the account afterwards.
 */

const email = process.env.E2E_FIRST_RUN_EMAIL ?? ''
const passwordFile = process.env.E2E_FIRST_RUN_PASSWORD_FILE ?? ''

type Messages = Record<string, Record<string, unknown>>
const sr: Messages = JSON.parse(readFileSync(fileURLToPath(new URL('../src/i18n/sr.json', import.meta.url)), 'utf8'))
const str = (path: string): string => {
  const value = path.split('.').reduce<unknown>((node, key) => (node as Record<string, unknown>)?.[key], sr)
  if (typeof value !== 'string') throw new Error(`no message ${path}`)
  return value
}

/**
 * E2E_APP_DIR=<a build> runs the spec against that build instead of the deployed one: every request
 * that is not the API is answered from the folder (the page keeps the real origin, cookies, CSP and
 * API), so a change can be checked before `./mp web-build` deploys it.
 */
const APP_DIR = process.env.E2E_APP_DIR ? resolve(process.env.E2E_APP_DIR) : ''
const TYPES: Record<string, string> = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2', '.svg': 'image/svg+xml', '.png': 'image/png' }

async function useLocalBuild(context: BrowserContext): Promise<void> {
  // Za upis opens by itself when something waits (a new account's morning check-in, 04-14 h) and
  // would cover Danas when the setup lets go: off on this browser (web/src/lib/inbox.ts AUTO_KEY)
  await context.addInitScript(() => {
    try {
      localStorage.setItem('mp.inbox.auto', 'off')
    } catch {
      /* blocked */
    }
  })
  if (!APP_DIR) return
  await context.route('**/*', async (route) => {
    const url = new URL(route.request().url())
    if (/^\/(api|sanctum|up)(\/|$)/.test(url.pathname)) return route.continue()
    const file = join(APP_DIR, decodeURIComponent(url.pathname))
    const isFile = file.startsWith(APP_DIR) && existsSync(file) && statSync(file).isFile()
    if (!isFile) {
      // the SPA's document: the real response's headers (CSP, HSTS...) with the local index.html
      const response = await route.fetch()
      return route.fulfill({ response, body: readFileSync(join(APP_DIR, 'index.html'), 'utf8'), headers: { ...response.headers(), 'content-type': TYPES['.html']! } })
    }
    return route.fulfill({ status: 200, body: readFileSync(file), contentType: TYPES[extname(file)] ?? 'application/octet-stream' })
  })
}

/** GET /api/v1/user from inside the page (same origin, so Sanctum sees the SPA's Referer). */
async function apiUser(page: Page): Promise<{ status: number; body: { data?: Record<string, unknown> } | null }> {
  return page.evaluate(async () => {
    const res = await fetch('/api/v1/user', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    })
    return { status: res.status, body: res.headers.get('content-type')?.includes('json') ? await res.json() : null }
  })
}

test('a new account opens on the first-run setup, "Preskoči sve" opens Danas, and a reload stays there', async ({ page }) => {
  test.skip(!email || !passwordFile, 'set E2E_FIRST_RUN_EMAIL and E2E_FIRST_RUN_PASSWORD_FILE (./mp e2e does it all)')
  await useLocalBuild(page.context())
  const temporaryPassword = readFileSync(passwordFile, 'utf8').trim()
  expect(temporaryPassword.length, 'password file is empty').toBeGreaterThan(0)
  // the account's own password from step 2 on; made here, never printed
  const password = `e2e ${randomBytes(18).toString('base64url')}`

  // Content-Security-Policy violations and uncaught errors fail the run.
  const cspViolations: string[] = []
  const pageErrors: string[] = []
  page.on('console', (msg) => {
    const text = msg.text()
    if (/Content Security Policy|Refused to/i.test(text)) cspViolations.push(text)
  })
  page.on('pageerror', (error) => pageErrors.push(error.message))

  const welcome = page.getByRole('heading', { level: 1, name: str('onboarding.welcome.title') })
  const nav = page.getByRole('navigation', { name: str('nav.main') })

  // 1. Sign in with the temporary password: it has to go before anything else, the setup included.
  await page.goto('/')
  await expect(page).toHaveURL(/^[^?]*\/login$/)
  await page.locator('#login-email').fill(email)
  await page.locator('#login-password').fill(temporaryPassword)
  await page.getByRole('button', { name: str('auth.login.submit'), exact: true }).click()
  await expect(page).toHaveURL(/\/setup-password$/)
  const before = await apiUser(page)
  expect(before.status).toBe(200)
  expect(before.body?.data?.email).toBe(email)
  expect(before.body?.data?.password_change_required).toBe(true)
  expect(before.body?.data?.onboarded).toBe(false)
  await page.goto('/onboarding')
  await expect(page).toHaveURL(/\/setup-password\?redirect=(%2F|\/)onboarding$/)
  await page.goto('/')
  await expect(page).toHaveURL(/\/setup-password$/)

  // 2. The new password. The app does not open: the setup does, on its own screen (no tab bar).
  await page.locator('#new-password-current').fill(temporaryPassword)
  await page.locator('#new-password-new').fill(password)
  await page.locator('#new-password-again').fill(password)
  await page.getByRole('button', { name: str('auth.newPassword.submit'), exact: true }).click()
  await expect(page).toHaveURL(/^[^?]*\/onboarding$/)
  await expect(welcome).toBeVisible()
  await expect(nav).toHaveCount(0)
  for (const step of ['profile', 'zones', 'goal', 'source', 'coach', 'about']) {
    await expect(page.getByText(str(`onboarding.steps.${step}.name`), { exact: true })).toBeVisible()
  }

  // 3. Every other screen leads back to it, by its address too.
  await page.goto('/settings')
  await expect(page).toHaveURL(/^[^?]*\/onboarding$/)
  await expect(welcome).toBeVisible()

  // 4. "Počni" opens step 1; the step is in the address, so a reload stays on it. "Preskoči" moves
  // on and saves nothing; the arrow goes back.
  await page.getByRole('link', { name: str('onboarding.welcome.start') }).click()
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/profile$/)
  const stepOne = page.getByRole('heading', { level: 1, name: str('onboarding.steps.profile.title'), exact: true })
  await expect(stepOne).toBeVisible()
  await page.reload()
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/profile$/)
  await expect(stepOne).toBeVisible()
  await page.getByRole('button', { name: str('onboarding.skip'), exact: true }).click()
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/zones$/)
  await expect(page.getByRole('heading', { level: 1, name: str('onboarding.steps.zones.title'), exact: true })).toBeVisible()
  expect((await apiUser(page)).body?.data?.onboarded, 'walking the steps does not finish the setup').toBe(false)
  await page.getByRole('link', { name: str('ui.back'), exact: true }).click()
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/profile$/)
  await page.getByRole('link', { name: str('ui.back'), exact: true }).click()
  await expect(page).toHaveURL(/^[^?]*\/onboarding$/)

  // 5. "Preskoči sve": the setup is marked done on the account and Danas opens.
  await page.getByRole('button', { name: str('onboarding.skipAll'), exact: true }).click()
  await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/)
  await expect(nav).toBeVisible()
  expect((await apiUser(page)).body?.data?.onboarded).toBe(true)

  // 6. A reload stays there, and so does every other screen now.
  await page.reload()
  await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/)
  await expect(nav).toBeVisible()
  await page.goto('/settings')
  await expect(page).toHaveURL(/^[^?]*\/settings$/)
  await expect(page.getByRole('heading', { level: 1, name: str('settings.title') })).toBeVisible()

  // 7. The setup is still a screen: it opens by its address, and holds nobody.
  await page.goto('/onboarding')
  await expect(page).toHaveURL(/^[^?]*\/onboarding$/)
  await expect(welcome).toBeVisible()
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow, 'horizontal overflow at 390 px').toBeLessThanOrEqual(0)
  await page.goto('/')
  await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/)
  await expect(nav).toBeVisible()

  // 8. Nothing on the way broke the page or the CSP.
  expect(cspViolations, 'CSP violations').toEqual([])
  expect(pageErrors, 'uncaught page errors').toEqual([])
})
