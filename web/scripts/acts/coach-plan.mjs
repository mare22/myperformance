// ./mp ai-smoke up && ./mp shots coach-plan --act web/scripts/acts/coach-plan.mjs /trener; ./mp ai-smoke down
// A plan from the coach, end to end: the real worker and its tools against the scripted model. The
// coach asks with a form, the answers go back, the draft comes printed week by week; the athlete
// writes that the first week should be easier (a new version), accepts, and the plan is on the Plan
// screen.
export default async function act(page, { shot, api, width }) {
  const say = (...x) => console.log(`coach-plan ${width}:`, ...x)
  const button = (name) => page.getByRole('button', { name, exact: true })
  const field = page.locator('.mp-composer__input')
  const ended = () => page.locator('.mp-composer:not([data-state="loading"])').waitFor({ timeout: 60000 })
  const drafts = async () => (await api('GET', '/api/v1/ai/proposals?status=all')).json.proposals.filter((p) => p.payload.draft)

  // a credential of the right shape that no provider knows: a throwaway's runs go to the scripted model
  const set = await api('PUT', '/api/v1/ai/settings', { provider: 'subscription' })
  const secret = await api('PUT', '/api/v1/ai/settings/secret', { secret: `sk-ant-oat01-SYNTHETIC-never-real-${'0'.repeat(24)}` })
  say('settings', set.status, secret.status)
  await page.goto(new URL('/trener', page.url()).href)
  await field.fill('Napravi mi plan. [[scenario:ask]]')
  await page.locator('.mp-composer__send').click()

  const form = page.locator('.mp-question')
  await form.waitFor({ timeout: 60000 })
  await ended()
  await shot('form', false)
  await form.locator('.mp-option').nth(1).click()
  await button('Dalje').click()
  await form.locator('.mp-option').nth(0).click()
  await form.locator('.mp-option').nth(1).click()
  await button('Pošalji odgovore').click()

  // the model is silent while it writes the plan: the typing line stays
  await page.getByText('Radim na tome…').waitFor({ timeout: 30000 })
  await shot('writing', false)
  const card = page.locator('.mp-plandraft')
  await card.first().waitFor({ timeout: 60000 })
  await ended()
  await shot('draft', false)

  // every week and its days are there with nothing opened; the words of the sessions are one press away
  const weeks = page.locator('.mp-planweek')
  say('printed:', await weeks.count(), 'weeks,', await page.locator('.mp-planweek__chip').count(), 'sessions; first', await weeks.first().locator('.mp-planweek__sum').innerText())
  await button('Prikaži opise treninga').click()
  await page.locator('.mp-planweek__session', { hasText: 'Puls do 145' }).first().waitFor()
  await shot('described', false)
  await button('Sakrij opise').click()

  await button('Traži izmene').click()
  await page.waitForFunction(() => document.activeElement?.classList.contains('mp-composer__input'))
  await field.fill('Neka početak bude lakši. [[scenario:draft]]')
  await shot('ask', false)
  await page.locator('.mp-composer__send').click()
  await page.locator('.mp-plandraft', { hasText: 'verzija 2' }).waitFor({ timeout: 60000 })
  await ended()
  const now = await drafts()
  say('versions', now.map((p) => `${p.payload.draft_version} ${p.status}`).join(', '), '| first week', now[0].payload.draft.weeks[0].sessions.length, 'sessions')
  await shot('version-2', false)

  const danas = await page.context().newPage()
  await danas.goto(new URL('/', page.url()).href)
  await danas.getByText('Otvori nacrt u razgovoru').waitFor()
  await danas.goto(new URL('/plan', page.url()).href)
  await danas.getByText('Otvori nacrt u razgovoru').waitFor()
  await danas.close()

  await button('Prihvati plan').first().click()
  await page.locator('.mp-plandraft[data-state="accepted"]').waitFor()
  // the way to the plan is where the buttons were, not at the end of a long card
  say('confirmed in sight:', await page.getByRole('link', { name: 'Otvori plan' }).evaluate((a) => a.getBoundingClientRect().bottom <= window.innerHeight))
  await shot('accepted', false)
  await page.getByRole('link', { name: 'Otvori plan' }).click()
  await page.waitForURL(/\/plan\?plan=\d+/)
  await page.locator('main').getByText('Lagano trčanje').first().waitFor()
  await shot('plan', false)
  say('now:', (await drafts())[0].status)
}
