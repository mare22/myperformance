// The states of the Telo screens that a route alone does not show, for the mocked preview:
//   node scripts/preview.mjs shoot --dir <build> --mocks scripts/preview-mocks/telo.mjs --tall \
//     --act scripts/acts/telo-preview.mjs --routes "/telo,/telo/1,/telo/1?scena=offline,/telo/1/zapis?log=1008"
// It acts by the route it is given and by what the page offers (the same route under another mock
// is another state): the diary's filter and "Starije"; a card that asks, its closing sheet and
// its snooze; a record's closing sheet, menu and delete dialog; a row that went stale (409: the
// mock answers it to a note containing "409"); a new injury started; on "/telo/5?scena=brisanje"
// a record without rows deleted and put back from the toast; on "/telo/1?scena=offline" a
// row written from the record's page without a connection (queued); on "/telo?scena=jutro" the
// way from the diary's morning row through the check-in to the step after it and back; and, on
// "/telo?inbox=open&scena=kartica" (mock telo-inbox.mjs), the same step reached from the inbox card.
const settle = (page, ms = 500) => page.waitForTimeout(ms)
const button = (page, name) => page.getByRole('button', { name, exact: true })

async function sheetShot(page, shot, name) {
  await page.locator('.mp-sheet, .mp-modal').first().waitFor({ state: 'visible', timeout: 5000 })
  await settle(page)
  await shot(name, false)
}

async function home(page, { shot }) {
  const over = button(page, 'Prošlo je')
  if (await over.first().isVisible().catch(() => false)) {
    await over.first().click()
    await sheetShot(page, shot, 'close')
    await page.keyboard.press('Escape')
    await settle(page)
    const keep = button(page, 'Pratim još')
    if (await keep.first().isVisible().catch(() => false)) {
      await keep.first().click()
      await settle(page, 700)
      await shot('snoozed', false)
    }
    return
  }
  const filter = page.getByRole('button', { name: /^Dnevnik prikazuje/ })
  if (!(await filter.isVisible().catch(() => false))) return
  await filter.click()
  await sheetShot(page, shot, 'filter')
  await page.getByRole('menuitemradio', { name: 'Beleške' }).or(page.getByRole('button', { name: 'Beleške' })).first().click()
  await settle(page)
  await shot('notes')
  await page.getByRole('button', { name: /^Dnevnik prikazuje/ }).click()
  await page.getByRole('menuitemradio', { name: 'Sve' }).or(page.getByRole('button', { name: 'Sve', exact: true })).first().click()
  await settle(page)
  const older = button(page, 'Starije')
  if (await older.isVisible().catch(() => false)) {
    await older.click()
    await settle(page, 900)
    await shot('older')
  }
}

async function record(page, { shot }) {
  const over = button(page, 'Prošlo je')
  if (await over.isVisible().catch(() => false)) {
    await over.click()
    await sheetShot(page, shot, 'close')
    await page.keyboard.press('Escape')
    await settle(page)
  }
  const menu = button(page, 'Još opcija')
  if (!(await menu.isVisible().catch(() => false))) return
  await menu.click()
  await sheetShot(page, shot, 'menu')
  // a record without rows is deleted at once (the toast undoes it): that is its own scene
  if ((await page.locator('.mp-thread__row:not([data-variant])').count()) === 0) return page.keyboard.press('Escape')
  await page.locator('.mp-sheet').getByText('Obriši', { exact: true }).click()
  await page.locator('.mp-modal').waitFor({ state: 'visible', timeout: 5000 })
  await settle(page)
  await shot('confirm', false)
  await page.locator('.mp-modal').getByRole('button', { name: 'Otkaži' }).click()
  await settle(page)
}

async function deleteBare(page, { shot }) {
  await button(page, 'Još opcija').click()
  await page.locator('.mp-sheet').waitFor({ state: 'visible', timeout: 5000 })
  await page.locator('.mp-sheet').getByText('Obriši', { exact: true }).click()
  await page.waitForURL(/\/telo$/, { timeout: 8000 })
  await settle(page, 700)
  await shot('deleted', false)
  await button(page, 'Vrati').click()
  await settle(page, 900)
  await shot('restored')
}

async function staleRow(page, { shot, expect }) {
  expect(409)
  await page.locator('textarea').first().fill('Ipak je bolelo malo više. 409')
  await page.getByRole('button', { name: 'Sačuvaj', exact: true }).first().click()
  await settle(page, 900)
  await shot('stale')
}

async function queuedRow(page, { shot, offline }) {
  // from the record's page, as the athlete gets there: its code is then on the device
  await page.getByRole('link', { name: 'Upiši', exact: true }).first().click()
  await page.waitForURL(/\/zapis/, { timeout: 8000 })
  await settle(page, 700)
  await page.getByRole('radiogroup').first().getByRole('button', { name: '3', exact: true }).click()
  await page.locator('textarea').first().fill('Osetio sam ga na usponu.')
  await offline(true)
  await page.getByRole('button', { name: 'Sačuvaj', exact: true }).first().click()
  await page.waitForURL(/\/telo\/\d+(\?|$)/, { timeout: 8000 })
  await settle(page, 700)
  await shot('queued', false)
  await offline(false)
}

async function newInjury(page, { shot }) {
  const start = button(page, 'Počni da pratiš')
  if (!(await start.isVisible().catch(() => false))) return
  await page.getByPlaceholder('npr. Koleno, spolja').fill('Zadnja loža')
  await page.getByRole('radiogroup').first().getByRole('button', { name: '3', exact: true }).click()
  await start.click()
  await page.waitForURL(/\/telo(\?|$)/, { timeout: 8000 })
  await settle(page, 700)
  await shot('started', false)
}

async function morning(page, { shot }) {
  await page.locator('a[href="/checkin"]').first().click()
  await page.waitForURL(/\/checkin/, { timeout: 8000 })
  await settle(page, 900)
  const edit = button(page, 'Izmeni')
  if (await edit.isVisible().catch(() => false)) await edit.click()
  await page.locator('input[inputmode="decimal"]').last().fill('72,9')
  await shot('checkin')
  await page.locator('.mp-actionbar').getByRole('button').last().click()
  await page.waitForURL(/\/telo\/jutro/, { timeout: 8000 })
  await settle(page, 900)
  await shot('step')
  const cards = page.locator('.mp-card')
  await cards.nth(0).getByText('4', { exact: true }).first().click()
  await cards.nth(0).locator('input').last().fill('Nos još curi, bez temperature.')
  await cards.nth(1).getByText('2', { exact: true }).first().click()
  await settle(page)
  await shot('step-filled')
  await page.getByRole('button', { name: 'Sačuvaj', exact: true }).click()
  await page.waitForURL(/\/telo(\?|$)/, { timeout: 8000 })
  await settle(page, 900)
  await shot('step-saved', false)
}

async function inboxCard(page, { shot }) {
  const sheet = page.locator('.mp-sheet')
  await sheet.waitFor({ state: 'visible', timeout: 8000 })
  await settle(page, 700)
  for (const group of await sheet.getByRole('radiogroup').all()) await group.locator('button').nth(3).click()
  await shot('card', false)
  await sheet.getByRole('button', { name: 'Sačuvaj', exact: true }).click()
  await page.waitForURL(/\/telo\/jutro/, { timeout: 8000 })
  await settle(page, 900)
  await shot('step')
  await page.getByRole('button', { name: 'Preskoči', exact: true }).click()
  await page.waitForURL(/\/telo\?/, { timeout: 8000 })
  await settle(page, 900)
  await shot('back', false)
}

export default async function act(page, ctx) {
  const { route } = ctx
  const path = route.split('?')[0]
  if (route.includes('scena=jutro')) return morning(page, ctx)
  if (route.includes('scena=offline')) return queuedRow(page, ctx)
  if (route.includes('scena=kartica')) return inboxCard(page, ctx)
  if (route.includes('scena=brisanje')) return deleteBare(page, ctx)
  if (path === '/telo') return home(page, ctx)
  if (/^\/telo\/\d+$/.test(path)) return record(page, ctx)
  if (/^\/telo\/\d+\/zapis$/.test(path) && route.includes('log=')) return staleRow(page, ctx)
  if (path === '/telo/novo/povreda') return newInjury(page, ctx)
}
