import { randomBytes } from 'node:crypto'
import { existsSync, readFileSync, statSync } from 'node:fs'
import { extname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { expect, test, type BrowserContext, type Page } from '@playwright/test'
import { generate } from 'otplib'

/**
 * Signing in, end to end, on a phone viewport against a real deployment: sign in with a temporary
 * password, which must be replaced first (the new one is made here, never printed); the app is
 * then open without two-factor; two-factor turned on from Podešavanja (the password again, a
 * TOTP computed here, the recovery codes); sign out, sign in again with the new password and a
 * TOTP; the session surviving a reload and a browser restart ("remember me"); the language saved
 * to the account (en and back to sr); the time zone changed by searching for a city and put back
 * by taking this device's zone; a used code refused; and two-factor turned off again with the
 * password and a code, after which the password alone signs in.
 *
 * Needs a throwaway account WITHOUT two-factor and with a temporary password, as
 * `mp:e2e-user create --setup` makes one (`./mp e2e` does it all):
 *   E2E_EMAIL         its email
 *   E2E_PASSWORD_FILE a file holding its temporary password (read here, never printed)
 * The spec changes the account's password, so it runs once per account. Delete the account
 * afterwards.
 */

const email = process.env.E2E_EMAIL ?? ''
const passwordFile = process.env.E2E_PASSWORD_FILE ?? ''

type Messages = Record<string, Record<string, unknown>>
const messages = (locale: 'sr' | 'en'): Messages =>
  JSON.parse(readFileSync(fileURLToPath(new URL(`../src/i18n/${locale}.json`, import.meta.url)), 'utf8'))
const sr = messages('sr')
const en = messages('en')
const str = (m: Messages, path: string): string => {
  const value = path.split('.').reduce<unknown>((node, key) => (node as Record<string, unknown>)?.[key], m)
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
  // would cover the screens this spec taps through: off on this browser (web/src/lib/inbox.ts AUTO_KEY)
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

/**
 * The cookies as the API names them for the scheme the app is served on (api/config/session.php):
 * the __Host- names with Secure over https, plain names without Secure over http.
 */
function cookieRules(page: Page): { secure: boolean; session: string; xsrf: string; recaller: string; other: string[] } {
  const secure = new URL(page.url()).protocol === 'https:'
  const names = (prefix: string) => [`${prefix}mp_session`, `${prefix}XSRF-TOKEN`, `${prefix}mp_remember_web`] as const
  const [session, xsrf, recaller] = names(secure ? '__Host-' : '')
  return { secure, session, xsrf, recaller, other: [...names(secure ? '' : '__Host-')] }
}
const DAY = 24 * 60 * 60
const PERIOD = 30

/** The TOTP time step a code was made in; Fortify refuses a second code from the same step. */
let lastStep = -1

async function totp(secret: string): Promise<string> {
  // A new step after the last code used, and not in the last 3 s of one (it could expire in flight).
  for (;;) {
    const now = Date.now() / 1000
    const step = Math.floor(now / PERIOD)
    const left = PERIOD - (now % PERIOD)
    if (step > lastStep && left > 3) {
      lastStep = step
      return generate({ secret, epoch: Math.floor(now) })
    }
    await new Promise((resolve) => setTimeout(resolve, 500))
  }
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

/** The CSRF token cookie, as axios would send it back. */
async function xsrfToken(page: Page): Promise<string> {
  const rules = cookieRules(page)
  const cookie = (await page.context().cookies()).find((c) => c.name === rules.xsrf)
  expect(cookie, `${rules.xsrf} cookie`).toBeDefined()
  expect(cookie!.secure === rules.secure && cookie!.path === '/').toBe(true)
  return decodeURIComponent(cookie!.value)
}

/** PATCH /api/v1/user from inside the page, as the SPA would. */
async function patchUser(page: Page, body: Record<string, unknown>): Promise<{ status: number; text: string }> {
  return page.evaluate(
    async ([xsrf, payload]) => {
      const res = await fetch('/api/v1/user', {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'X-XSRF-TOKEN': xsrf as string,
        },
        body: JSON.stringify(payload),
      })
      return { status: res.status, text: await res.text() }
    },
    [await xsrfToken(page), body] as const,
  )
}

async function signIn(page: Page, password: string): Promise<void> {
  await page.goto('/')
  await expect(page).toHaveURL(/^[^?]*\/login$/)
  await expect(page.getByRole('heading', { level: 1, name: str(sr, 'auth.login.title') })).toBeVisible()
  await page.locator('#login-email').fill(email)
  await page.locator('#login-password').fill(password)
  await expect(page.locator('input[name=remember]')).toBeChecked()
  await page.getByRole('button', { name: str(sr, 'auth.login.submit'), exact: true }).click()
}

test.describe.configure({ mode: 'serial' })

test('sign in, replace the temporary password, two-factor on and off, session persists, language en <-> sr', async ({
  page,
  browser,
}) => {
  test.skip(!email || !passwordFile, 'set E2E_EMAIL and E2E_PASSWORD_FILE (./mp e2e does it all)')
  // four codes are needed and each waits for a time step of its own (30 s): room for that
  test.setTimeout(240_000)
  await useLocalBuild(page.context())
  const temporaryPassword = readFileSync(passwordFile, 'utf8').trim()
  expect(temporaryPassword.length, 'password file is empty').toBeGreaterThan(0)
  // the account's own password from step 3 on; made here, never printed
  const password = `e2e ${randomBytes(18).toString('base64url')}`

  // Content-Security-Policy violations and uncaught errors fail the run.
  const cspViolations: string[] = []
  const pageErrors: string[] = []
  page.on('console', (msg) => {
    const text = msg.text()
    if (/Content Security Policy|Refused to/i.test(text)) cspViolations.push(text)
  })
  page.on('pageerror', (error) => pageErrors.push(error.message))

  // 1. Signed out: any screen goes to the login.
  await page.goto('/settings')
  await expect(page).toHaveURL(/\/login\?redirect=(%2F|\/)settings$/)

  // 2. Sign in with the temporary password: it has to go before anything else opens.
  await signIn(page, temporaryPassword)
  await expect(page).toHaveURL(/\/setup-password$/)
  await expect(page.getByRole('heading', { level: 1, name: str(sr, 'auth.newPassword.title') })).toBeVisible()

  // The API agrees: signed in, two-factor off, and everything else refused until the password changes.
  const before = await apiUser(page)
  expect(before.status).toBe(200)
  expect(before.body?.data?.email).toBe(email)
  expect(before.body?.data?.two_factor_enabled).toBe(false)
  expect(before.body?.data?.password_change_required).toBe(true)
  const blocked = await patchUser(page, { locale: 'en' })
  expect(blocked.status).toBe(403)
  expect(blocked.text).toContain('password_change_required')

  // A user screen cannot be opened before that; the password step goes there afterwards.
  await page.goto('/settings')
  await expect(page).toHaveURL(/\/setup-password\?redirect=(%2F|\/)settings$/)

  // 3. The new password. Nobody is sent to a two-factor setup: Podešavanja opens.
  await page.locator('#new-password-current').fill(temporaryPassword)
  await page.locator('#new-password-new').fill(password)
  await page.locator('#new-password-again').fill(password)
  await page.getByRole('button', { name: str(sr, 'auth.newPassword.submit'), exact: true }).click()

  await expect(page).toHaveURL(/^[^?]*\/settings$/)
  const nav = page.getByRole('navigation', { name: str(sr, 'nav.main') })
  await expect(nav).toBeVisible()
  await expect(page.getByRole('heading', { level: 1, name: str(sr, 'settings.title') })).toBeVisible()
  const open = await apiUser(page)
  expect(open.body?.data?.two_factor_enabled).toBe(false)
  expect(open.body?.data?.password_change_required).toBe(false)
  expect((await patchUser(page, { locale: 'sr' })).status).toBe(200)
  await expect(page.getByText(str(sr, 'settings.twoFactorOffSub'), { exact: true })).toBeVisible()

  // 4. Two-factor is turned on from Podešavanja, and asks for the password first: signing in is
  // not a confirmation.
  await page.getByRole('link', { name: str(sr, 'settings.twoFactorTurnOn'), exact: true }).click()
  await expect(page).toHaveURL(/\/setup-2fa\?redirect=(%2F|\/)settings$/)
  await expect(page.getByRole('heading', { level: 1, name: str(sr, 'auth.setup.passwordTitle') })).toBeVisible()
  await page.locator('#setup-password').fill(password)
  await page.getByRole('button', { name: str(sr, 'auth.setup.passwordSubmit'), exact: true }).click()

  // Read the secret the way a person would type it in, and check the QR code and the link.
  const key = page.locator('code.mp-auth__key')
  await expect(key).toBeVisible()
  const secret = (await key.innerText()).replace(/\s+/g, '')
  expect(secret).toMatch(/^[A-Z2-7]{32}$/) // 160 bits, base32
  await expect(page.locator('.mp-auth__qr svg')).toBeVisible()
  const otpauth = await page.getByRole('link', { name: str(sr, 'auth.setup.openApp') }).getAttribute('href')
  expect(otpauth).toMatch(/^otpauth:\/\/totp\//)
  expect(otpauth).toContain(`secret=${secret}`)

  // Confirm with a code computed here.
  await page.locator('#setup-code').fill(await totp(secret))
  await page.getByRole('button', { name: str(sr, 'auth.setup.confirm'), exact: true }).click()

  // 5. Recovery codes, shown once; "Gotovo" only after "I saved them". Then back to Podešavanja.
  await expect(page.getByText(str(sr, 'auth.setup.enabled'))).toBeVisible()
  const codes = page.getByRole('list', { name: str(sr, 'auth.setup.codesList') }).getByRole('listitem')
  await expect(codes).toHaveCount(8)
  for (const code of await codes.allInnerTexts()) expect(code.trim()).toMatch(/^[A-Za-z0-9]{10}-[A-Za-z0-9]{10}$/)
  const done = page.getByRole('button', { name: str(sr, 'auth.setup.done'), exact: true })
  await expect(done).toBeDisabled()
  await page.getByLabel(str(sr, 'auth.setup.saved')).check()
  await done.click()

  await expect(page).toHaveURL(/^[^?]*\/settings$/)
  await expect(page.getByText(str(sr, 'settings.twoFactorOnSub'), { exact: true })).toBeVisible()
  const after = await apiUser(page)
  expect(after.body?.data?.two_factor_enabled).toBe(true)
  expect(after.body?.data?.password_change_required).toBe(false)

  // 6. Sign out from Settings.
  await expect(page.getByRole('heading', { level: 1, name: str(sr, 'settings.title') })).toBeVisible()
  await page.getByRole('button', { name: str(sr, 'settings.logout'), exact: true }).click()
  await expect(page).toHaveURL(/^[^?]*\/login$/)
  expect((await apiUser(page)).status).toBe(401)

  // 7. The temporary password is gone for good.
  await signIn(page, temporaryPassword)
  await expect(page.getByText(str(sr, 'auth.login.failed'))).toBeVisible()
  await expect(page).toHaveURL(/^[^?]*\/login$/)

  // Sign in again: the new password, then a fresh TOTP (it submits itself at six digits).
  await signIn(page, password)
  await expect(page).toHaveURL(/\/two-factor/)
  await expect(page.getByRole('heading', { level: 1, name: str(sr, 'auth.challenge.title') })).toBeVisible()
  // A wrong code is refused and the screen stays.
  const good = await totp(secret)
  const challengeCode = page.locator('#challenge-code')
  await challengeCode.fill(good === '000000' ? '000001' : '000000')
  await expect(page.getByText(str(sr, 'auth.challenge.invalidCode'))).toBeVisible()
  await expect(page).toHaveURL(/\/two-factor/)
  await expect(challengeCode).toHaveValue('')
  // The right one signs in.
  await challengeCode.fill(good)
  await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/)
  await expect(nav).toBeVisible()
  const usedCode = { code: good, step: lastStep }

  // 8. "Remember me" (on by default): both cookies outlive the browser, for about 90 days.
  const cookies = await page.context().cookies()
  const now = Date.now() / 1000
  const rules = cookieRules(page)
  const session = cookies.find((c) => c.name === rules.session)
  const recaller = cookies.find((c) => c.name === rules.recaller)
  expect(session, 'session cookie').toBeDefined()
  expect(session!.secure === rules.secure && session!.httpOnly).toBe(true)
  expect(session!.sameSite).toBe('Lax')
  expect(session!.path).toBe('/')
  expect(cookies.some((c) => rules.other.includes(c.name) || c.name === 'myperformance-session' || c.name.startsWith('remember_web_')), 'cookie names of the other scheme, or the framework\'s').toBe(false)
  expect(session!.expires, 'session cookie is persistent (remember me)').toBeGreaterThan(now + 85 * DAY)
  expect(recaller, 'remember-me cookie').toBeDefined()
  expect(recaller!.expires).toBeGreaterThan(now + 85 * DAY)
  expect(recaller!.secure === rules.secure && recaller!.httpOnly).toBe(true)
  expect(recaller!.path).toBe('/')

  // 9. A reload keeps the session.
  await page.reload()
  await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/)
  await expect(nav).toBeVisible()
  expect((await apiUser(page)).status).toBe(200)

  // ...and so does a browser restart: a new context with only the persistent cookies.
  const restarted = await browser.newContext({
    baseURL: test.info().project.use.baseURL,
    viewport: { width: 390, height: 844 },
    isMobile: true,
    hasTouch: true,
  })
  await useLocalBuild(restarted)
  await restarted.addCookies(cookies.filter((c) => c.expires > 0))
  const again = await restarted.newPage()
  await again.goto('/settings')
  await expect(again).toHaveURL(/^[^?]*\/settings$/)
  await expect(again.getByRole('heading', { level: 1, name: str(sr, 'settings.title') })).toBeVisible()
  await restarted.close()

  // 10. Language: English, saved to the account, survives a reload; then back to Serbian.
  // On a phone the tab bar holds the five modules; Settings is behind the account avatar on Danas
  // (and in the sidebar's footer on desktop), so it is opened by its address here.
  await page.goto('/settings')
  await expect(page).toHaveURL(/^[^?]*\/settings$/)
  await page.locator('input[name=locale][value=en]').check()
  await expect(page.getByText(str(en, 'settings.languageSaved'))).toBeVisible()
  await expect(page.getByRole('heading', { level: 1, name: str(en, 'settings.title') })).toBeVisible()
  await expect(page.locator('html')).toHaveAttribute('lang', 'en')
  expect((await apiUser(page)).body?.data?.locale).toBe('en')

  await page.reload()
  await expect(page.getByRole('heading', { level: 1, name: str(en, 'settings.title') })).toBeVisible()
  await expect(page.locator('input[name=locale][value=en]')).toBeChecked()

  await page.locator('input[name=locale][value=sr]').check()
  await expect(page.getByText(str(sr, 'settings.languageSaved'))).toBeVisible()
  await expect(page.getByRole('heading', { level: 1, name: str(sr, 'settings.title') })).toBeVisible()
  await expect(page.locator('html')).toHaveAttribute('lang', 'sr-Latn')
  expect((await apiUser(page)).body?.data?.locale).toBe('sr')

  // 10b. Time zone: found by typing a city, saved to the account; the browser is somewhere else
  // then, so the card offers this device's zone, and taking the offer puts the account back.
  const home = (await apiUser(page)).body?.data?.timezone
  expect(home, 'the account starts in the zone this browser runs in').toBe('Europe/Belgrade')
  await expect(page.getByRole('button', { name: str(sr, 'settings.timezone.useDevice') })).toHaveCount(0)
  await page.getByRole('button', { name: str(sr, 'settings.timezone.change'), exact: true }).click()
  const zoneSheet = page.locator('.mp-sheet')
  await expect(zoneSheet.getByText(str(sr, 'settings.timezone.effect'))).toBeVisible()
  await zoneSheet.locator('#settings-zone').fill('tok')
  await zoneSheet.getByRole('option').first().click()
  await expect(zoneSheet.getByText('Asia/Tokyo')).toBeVisible()
  await zoneSheet.getByRole('button', { name: str(sr, 'settings.timezone.save'), exact: true }).click()
  await expect(page.getByText(str(sr, 'settings.timezone.saved'))).toBeVisible()
  expect((await apiUser(page)).body?.data?.timezone).toBe('Asia/Tokyo')

  await page.getByRole('button', { name: str(sr, 'settings.timezone.useDevice') }).click()
  await expect(page.getByRole('button', { name: str(sr, 'settings.timezone.useDevice') })).toHaveCount(0)
  expect((await apiUser(page)).body?.data?.timezone).toBe(home)

  // 11. Nothing on the way broke the page or the CSP; the page never scrolls sideways at 390 px.
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow, 'horizontal overflow at 390 px').toBeLessThanOrEqual(0)
  expect(cspViolations, 'CSP violations').toEqual([])
  expect(pageErrors, 'uncaught page errors').toEqual([])

  // 12. Sign out, and a code that already signed in once is refused (replay), while it would still
  // be inside the time window the server accepts.
  await page.getByRole('button', { name: str(sr, 'settings.logout'), exact: true }).click()
  await expect(page).toHaveURL(/^[^?]*\/login$/)
  await signIn(page, password)
  await expect(page).toHaveURL(/\/two-factor/)
  const stepNow = Math.floor(Date.now() / 1000 / PERIOD)
  console.log(`replay check: code reused ${stepNow - usedCode.step} step(s) after it was made`)
  await page.locator('#challenge-code').fill(usedCode.code)
  await expect(page.getByText(str(sr, 'auth.challenge.invalidCode'))).toBeVisible()
  await expect(page).toHaveURL(/\/two-factor/)
  expect((await apiUser(page)).status).toBe(401)

  // 13. Two-factor is turned off in Podešavanja with the password and a code, every time: a wrong
  // password changes nothing, the right proof does, and then the password alone signs in.
  await page.locator('#challenge-code').fill(await totp(secret))
  await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/)
  await page.goto('/settings')
  await page.getByRole('button', { name: str(sr, 'settings.twoFactorTurnOff'), exact: true }).click()
  const sheet = page.getByRole('dialog', { name: str(sr, 'settings.disableTwoFactor.title') })
  await expect(sheet).toBeVisible()
  const turnOff = sheet.getByRole('button', { name: str(sr, 'settings.disableTwoFactor.submit'), exact: true })
  await sheet.locator('#disable-2fa-password').fill(`${password} wrong`)
  await sheet.locator('#disable-2fa-code').fill('000000') // the password is refused first; the code is not looked at
  await turnOff.click()
  await expect(sheet.getByText(str(sr, 'settings.disableTwoFactor.wrongPassword'))).toBeVisible()
  expect((await apiUser(page)).body?.data?.two_factor_enabled).toBe(true)

  await sheet.locator('#disable-2fa-password').fill(password)
  await sheet.locator('#disable-2fa-code').fill(await totp(secret))
  await turnOff.click()
  await expect(sheet).toBeHidden()
  await expect(page.getByText(str(sr, 'settings.twoFactorOffDone'))).toBeVisible()
  expect((await apiUser(page)).body?.data?.two_factor_enabled).toBe(false)

  await page.getByRole('button', { name: str(sr, 'settings.logout'), exact: true }).click()
  await expect(page).toHaveURL(/^[^?]*\/login$/)
  await signIn(page, password)
  await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/)
  expect((await apiUser(page)).body?.data?.two_factor_enabled).toBe(false)
})
