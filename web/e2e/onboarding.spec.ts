import { randomBytes } from 'node:crypto'
import { existsSync, readFileSync, statSync } from 'node:fs'
import { extname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { expect, test, type BrowserContext, type Page } from '@playwright/test'

/**
 * The first run, end to end, on a phone viewport against a real deployment, as two walks.
 *
 * Out of it: an account that has not been through the first-run setup signs in with its temporary
 * password and replaces it; the app then opens on /onboarding whatever screen was asked for; a
 * step is in the address, so a reload stays on it; "Preskoči sve" marks the setup done and opens
 * Danas; a reload stays there; and the setup is from then on only a screen that opens by its
 * address.
 *
 * Through it: another such account fills step 1, accepts the estimated maximum heart rate with
 * its zones, chooses to lose weight, skips the two steps that would reach a third party (Garmin
 * or Strava, the AI), types into one box of the last step and reads at the end what was saved and
 * what was skipped; "Otvori aplikaciju" opens Danas, and the API then holds what "Dalje" accepted.
 *
 * Each walk finishes the setup of its account, so each needs a throwaway of its own: WITHOUT
 * two-factor, with a temporary password, not yet through the setup, as
 * `mp:e2e-user create --setup --first-run` makes one (`./mp e2e` makes both and deletes them):
 *   E2E_FIRST_RUN_EMAIL, E2E_FIRST_RUN_PASSWORD_FILE             the account that skips out
 *   E2E_FIRST_RUN_SAVE_EMAIL, E2E_FIRST_RUN_SAVE_PASSWORD_FILE   the account that walks it through
 * A password file holds the temporary password (read here, never printed). A walk changes its
 * account's password and runs once per account; without its two variables it is skipped. Delete
 * the accounts afterwards.
 */

const email = process.env.E2E_FIRST_RUN_EMAIL ?? ''
const passwordFile = process.env.E2E_FIRST_RUN_PASSWORD_FILE ?? ''
const saveEmail = process.env.E2E_FIRST_RUN_SAVE_EMAIL ?? ''
const savePasswordFile = process.env.E2E_FIRST_RUN_SAVE_PASSWORD_FILE ?? ''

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

/** GET a path under /api/v1 from inside the page (same origin, so Sanctum sees the SPA's Referer). */
async function apiGet<T>(page: Page, path: string): Promise<{ status: number; body: T | null }> {
  return page.evaluate(async (url) => {
    const res = await fetch(url, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    })
    return { status: res.status, body: res.headers.get('content-type')?.includes('json') ? await res.json() : null }
  }, `/api/v1${path}`)
}
const apiUser = (page: Page) => apiGet<{ data?: Record<string, unknown> }>(page, '/user')

/** What the second walk reads of GET /profile/training and GET /profile/nutrition-goal. */
interface Training {
  today: string
  anchors: Record<string, unknown>
  max_hr_estimate: { bpm: number; age: number } | null
  zones: { hr: { valid_from: string | null; zones: Array<{ lo: number; hi: number | null }>; scheme: { shares: number[] } } }
}
interface Goal {
  goal: { adjustment_kcal: number } | null
  paces: Array<{ key: string; kcal: number }>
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

test('a new account walks the first-run setup to its end, and what "Dalje" accepted is on file', async ({ page }) => {
  test.skip(!saveEmail || !savePasswordFile, 'set E2E_FIRST_RUN_SAVE_EMAIL and E2E_FIRST_RUN_SAVE_PASSWORD_FILE (./mp e2e does it all)')
  await useLocalBuild(page.context())
  const temporaryPassword = readFileSync(savePasswordFile, 'utf8').trim()
  expect(temporaryPassword.length, 'password file is empty').toBeGreaterThan(0)
  // the account's own password from the second screen on; made here, never printed
  const password = `e2e ${randomBytes(18).toString('base64url')}`

  const cspViolations: string[] = []
  const pageErrors: string[] = []
  page.on('console', (msg) => {
    const text = msg.text()
    if (/Content Security Policy|Refused to/i.test(text)) cspViolations.push(text)
  })
  page.on('pageerror', (error) => pageErrors.push(error.message))

  // a synthetic athlete: born on the first of July, so the age is one number for half a year
  const NAME = 'Mila Primer'
  const BORN = '1990-07-01'
  const GOALS = 'Polumaraton ispod 1:35 na proleće.'

  const heading = (key: string) => page.getByRole('heading', { level: 1, name: str(key), exact: true })
  const button = (key: string) => page.getByRole('button', { name: str(key), exact: true })
  const next = button('onboarding.next')
  const skip = button('onboarding.skip')
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)

  // 1. Sign in with the temporary password and replace it: the setup opens.
  await page.goto('/')
  await expect(page).toHaveURL(/^[^?]*\/login$/)
  await page.locator('#login-email').fill(saveEmail)
  await page.locator('#login-password').fill(temporaryPassword)
  await page.getByRole('button', { name: str('auth.login.submit'), exact: true }).click()
  await expect(page).toHaveURL(/\/setup-password$/)
  await page.locator('#new-password-current').fill(temporaryPassword)
  await page.locator('#new-password-new').fill(password)
  await page.locator('#new-password-again').fill(password)
  await page.getByRole('button', { name: str('auth.newPassword.submit'), exact: true }).click()
  await expect(page).toHaveURL(/^[^?]*\/onboarding$/)
  await page.getByRole('link', { name: str('onboarding.welcome.start') }).click()

  // 2. Step 1, "O tebi": the name and the body, saved by "Dalje". The date field is a native
  // one and takes yyyy-mm-dd; the weight is typed with the decimal comma of the screen's language.
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/profile$/)
  await expect(heading('onboarding.steps.profile.title')).toBeVisible()
  await page.getByLabel(str('onboarding.profile.name'), { exact: true }).fill(NAME)
  await page
    .getByRole('group', { name: str('profileSettings.basics.sex'), exact: true })
    .getByRole('button', { name: str('profileSettings.basics.sexOptions.F'), exact: true })
    .click()
  await page.getByLabel(str('profileSettings.basics.birthdate'), { exact: true }).fill(BORN)
  await page.getByLabel(str('profileSettings.basics.height'), { exact: true }).fill('168')
  await page.getByLabel(str('profileSettings.basics.weight'), { exact: true }).fill('61,5')
  await next.click()

  // 3. Step 2, "Zone pulsa": nothing is on file, so the field opens on the estimate from the age
  // (marked as one) with the five zones it gives. The numbers are the API's: its day, its
  // estimate, its shares of the maximum.
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/zones$/)
  await expect(heading('onboarding.steps.zones.title')).toBeVisible()
  const before = (await apiGet<Training>(page, '/profile/training')).body
  expect(before?.anchors.max_hr, 'no maximum is on file before "Dalje"').toBeNull()
  expect(before?.zones.hr.valid_from, 'no zones are on file before "Dalje"').toBeNull()
  const today = before?.today ?? ''
  const age = Number(today.slice(0, 4)) - Number(BORN.slice(0, 4)) - (today.slice(5) < BORN.slice(5) ? 1 : 0)
  expect(before?.max_hr_estimate).toEqual({ bpm: 220 - age, age })
  const bpm = before?.max_hr_estimate?.bpm ?? 0
  const starts = [0, ...(before?.zones.hr.scheme.shares ?? []).map((share) => Math.round(bpm * share))]
  expect(starts).toHaveLength(5)
  await expect(page.getByRole('textbox', { name: str('profileSettings.heart.max'), exact: true })).toHaveValue(String(bpm))
  await expect(page.getByText(str('profileSettings.heart.estimate'), { exact: true })).toBeVisible()
  const ranges = starts.map((lo, i) => {
    const end = starts[i + 1]
    if (end === undefined) return str('profileSettings.heart.from').replace('{n}', String(lo))
    return i === 0 ? str('profileSettings.heart.upTo').replace('{n}', String(end - 1)) : `${lo}–${end - 1}`
  })
  for (const [i, range] of ranges.entries()) {
    await expect(page.getByText(`Z${i + 1} ${str(`profileSettings.heart.labels.z${i + 1}`)}`, { exact: true })).toBeVisible()
    await expect(page.getByText(range, { exact: true })).toBeVisible()
  }
  expect(await overflow(), 'horizontal overflow on the zones step at 390 px').toBeLessThanOrEqual(0)
  await next.click()

  // 4. Step 3, "Cilj ishrane": "Da smršam" starts on the middle pace.
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/goal$/)
  await expect(heading('onboarding.steps.goal.title')).toBeVisible()
  await page.getByRole('radio', { name: str('profileSettings.goal.want.lose'), exact: true }).check()
  await expect(
    page.getByRole('group', { name: str('profileSettings.goal.pace.label'), exact: true }).getByRole('button', { name: str('profileSettings.goal.pace.moderate'), exact: true }),
  ).toHaveAttribute('aria-pressed', 'true')
  expect(await overflow(), 'horizontal overflow on the goal step at 390 px').toBeLessThanOrEqual(0)
  await next.click()

  // 5. Steps 4 and 5 would reach Garmin or Strava and the AI: skipped, nothing is connected.
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/source$/)
  await expect(heading('onboarding.steps.source.title')).toBeVisible()
  await skip.click()
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/coach$/)
  await expect(heading('onboarding.steps.coach.title')).toBeVisible()
  await skip.click()

  // 6. Step 6: one of the three boxes; the last step's button ends the run.
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/about$/)
  await expect(heading('onboarding.steps.about.title')).toBeVisible()
  await page.getByLabel(str('onboarding.about.goals.label'), { exact: true }).fill(GOALS)
  await button('onboarding.finish').click()

  // 7. The end says what the API holds: saved for what "Dalje" wrote, skipped for the two in between.
  await expect(page).toHaveURL(/^[^?]*\/onboarding\/done$/)
  await expect(heading('onboarding.done.title')).toBeVisible()
  const row = (step: string) => page.getByRole('listitem').filter({ hasText: str(`onboarding.steps.${step}.name`) })
  for (const step of ['profile', 'zones', 'goal', 'about']) {
    await expect(row(step).getByText(str('onboarding.done.saved'), { exact: true })).toBeVisible()
  }
  for (const step of ['source', 'coach']) {
    await expect(row(step).getByText(str('onboarding.done.skipped'), { exact: true })).toBeVisible()
  }
  expect((await apiUser(page)).body?.data?.onboarded, 'walking the steps does not finish the setup').toBe(false)

  // 8. "Otvori aplikaciju" marks the setup done and opens Danas.
  await button('onboarding.done.open').click()
  await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/)
  await expect(page.getByRole('navigation', { name: str('nav.main') })).toBeVisible()
  const me = (await apiUser(page)).body?.data
  expect(me?.onboarded).toBe(true)
  expect(me?.name).toBe(NAME)

  // 9. What "Dalje" accepted is on file: the body, the estimate as the maximum with its five
  // zones, the goal at the middle pace, and the typed box as a section of "O meni".
  const training = (await apiGet<Training>(page, '/profile/training')).body
  expect(training?.anchors).toMatchObject({ sex: 'F', birthdate: BORN, height_cm: 168, weight_kg: 61.5, max_hr: bpm, hr_basis: 'max_hr' })
  expect(training?.zones.hr.valid_from).not.toBeNull()
  expect(training?.zones.hr.zones.map((zone) => [zone.lo, zone.hi])).toEqual(starts.map((lo, i) => [lo, starts[i + 1] ?? null]))
  const goal = (await apiGet<Goal>(page, '/profile/nutrition-goal')).body
  const moderate = goal?.paces.find((pace) => pace.key === 'moderate')?.kcal
  expect(moderate, 'the API offers a middle pace').toBeGreaterThan(0)
  expect(goal?.goal?.adjustment_kcal).toBe(-(moderate ?? 0))
  const about = (await apiGet<{ text: string }>(page, '/profile/about')).body
  expect(about?.text).toBe(`## ${str('onboarding.about.goals.label')}\n\n${GOALS}`)

  // 10. Nothing on the way broke the page or the CSP.
  expect(cspViolations, 'CSP violations').toEqual([])
  expect(pageErrors, 'uncaught page errors').toEqual([])
})
