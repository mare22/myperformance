// ./mp shots inbox-auto --act web/scripts/acts/inbox-auto.mjs /
// The To log sheet opening by itself: turned back on for this browser, a reload opens it; closed, a reload
// within the cooldown does not; the check-in form never gets it on top.
export default async function act(page, { shot, api }) {
  const sheet = page.locator('.mp-sheet')
  const inbox = await api('GET', '/api/v1/wellness/inbox')
  console.log('inbox-auto: waiting =', JSON.stringify(inbox.json.items.map((i) => i.key)), 'checkin due =', inbox.json.checkin.due)
  await page.evaluate(() => localStorage.setItem('mp.inbox.auto', 'on'))
  await page.reload()
  await sheet.waitFor({ state: 'visible', timeout: 15000 })
  await page.waitForTimeout(600)
  await shot('opened', false)
  const keys = await page.evaluate(() => Object.keys(JSON.parse(localStorage.getItem('mp.inbox.v1') || '{}').seen || {}))
  console.log('inbox-auto: opened by itself, seen =', JSON.stringify(keys))
  await page.keyboard.press('Escape')
  await sheet.waitFor({ state: 'hidden', timeout: 5000 })
  await page.reload()
  await page.waitForTimeout(3000)
  console.log('inbox-auto: after close + reload, open =', await sheet.isVisible())
  await page.evaluate(() => localStorage.removeItem('mp.inbox.v1'))
  await page.goto(page.url().replace(/\/[^/]*$/, '/checkin'))
  await page.waitForTimeout(3000)
  console.log('inbox-auto: on /checkin with nothing seen, open =', await sheet.isVisible())
  await page.evaluate(() => localStorage.setItem('mp.inbox.auto', 'off'))
}
