// Tests of the app's addresses against the router's own records (src/router/routes.ts), node's own
// test runner:
//   node --test scripts/test-addresses.mjs      (from web/; Node 22.18+ strips the types itself)
// Nearly every mistake here is silent on screen: an old address without a redirect shows Today, a
// tab the router does not have draws nothing, a back arrow that does not know its list loses the
// filters. So: every old address opens its new one with its query and hash, Back passes over an
// old address, the words an address may hold have their labels, the screens read a query under the
// keys the redirects give it, the paths written by hand (back arrows, the pages the To log sheet
// stays away from, the coach's prompts) are the router's.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { existsSync, readFileSync, readdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { createMemoryHistory } from 'vue-router'
import { quietRoute } from '../src/lib/inbox.ts'
import { ENTRY_KINDS, MEAL_PLAN_VIEWS, STATS_TABS } from '../src/router/links.ts'
import { oldAddresses } from '../src/router/oldAddresses.ts'
import { beforeActivity, beforeBodyEntry, beforeFood, beforeRecipe, strengthBeforeActivity } from '../src/router/previous.ts'
import { routerOver } from '../src/router/routes.ts'

const read = (path) => readFileSync(fileURLToPath(new URL(path, import.meta.url)), 'utf8')

/** The app's source files outside the router's own folder whose text matches. */
const sourcesWith = (pattern) =>
  readdirSync(fileURLToPath(new URL('../src/', import.meta.url)), { recursive: true })
    .filter((file) => /\.(vue|ts)$/.test(file) && !/^router[\\/]/.test(file))
    .filter((file) => pattern.test(read(`../src/${file}`)))

/** The app's router in memory. The screens are .vue files, which node cannot read: nothing is drawn. */
function open() {
  const history = createMemoryHistory()
  const router = routerOver(history)
  for (const record of router.getRoutes()) if (record.components) record.components = { default: { render: () => null } }
  return { router, history }
}

/** Where an address ends, and on which screen. */
async function landing(address) {
  const { router } = open()
  await router.push(address)
  const { name, fullPath } = router.currentRoute.value
  return { name, at: fullPath }
}

const OLD = [
  ['/trening', 'feed', '/training'],
  ['/trening/12', 'activity', '/training/12'],
  ['/statistika', 'stats', '/stats/running'],
  ['/statistika/trcanje', 'stats', '/stats/running'],
  ['/statistika/opterecenje', 'stats', '/stats/load'],
  ['/statistika/zone', 'stats', '/stats/zones'],
  ['/statistika/efikasnost', 'stats', '/stats/efficiency'],
  ['/statistika/snaga', 'stats', '/stats/strength'],
  ['/statistika/ishrana', 'stats', '/stats/nutrition'],
  ['/statistika/nesto/drugo', 'stats', '/stats/running'],
  ['/statistika/constructor', 'stats', '/stats/running'],
  ['/snaga/vezba/7', 'strength-exercise', '/strength/exercises/7'],
  ['/rekordi', 'records', '/records'],
  ['/ishrana', 'nutrition', '/nutrition'],
  ['/ishrana/2026-12-25', 'nutrition-day', '/nutrition/2026-12-25'],
  ['/ishrana/plan', 'nutrition-plan', '/nutrition/plan'],
  ['/ishrana/kupovina', 'nutrition-shopping', '/nutrition/shopping'],
  ['/ishrana/namirnice', 'nutrition-foods', '/nutrition/foods'],
  ['/ishrana/namirnice/nova', 'nutrition-food-new', '/nutrition/foods/new'],
  ['/ishrana/namirnice/31', 'nutrition-food', '/nutrition/foods/31'],
  ['/ishrana/recepti', 'nutrition-recipes', '/nutrition/recipes'],
  ['/ishrana/recepti/novi', 'nutrition-recipe-new', '/nutrition/recipes/new'],
  ['/ishrana/recepti/8', 'nutrition-recipe', '/nutrition/recipes/8'],
  ['/trener', 'coach', '/coach'],
  ['/trener/55', 'coach-thread', '/coach/55'],
  ['/plan/sezona', 'plan-season', '/plan/season'],
  ['/plan/nedelja/3', 'plan-week', '/plan/week/3'],
  ['/telo', 'body', '/body'],
  ['/telo/4', 'body-entry', '/body/4'],
  ['/telo/proslo', 'body-closed', '/body/closed'],
  ['/telo/novo', 'body-new', '/body/new'],
  ['/telo/novo/povreda', 'body-new-entry', '/body/new/injury'],
  ['/telo/novo/bolest', 'body-new-entry', '/body/new/illness'],
  ['/telo/novo/beleska', 'body-new-entry', '/body/new/note'],
  ['/telo/4/zapis', 'body-log', '/body/4/log'],
  ['/telo/4/izmena', 'body-entry-edit', '/body/4/edit'],
  ['/telo/jutro', 'body-morning', '/body/morning'],
]

test('every old address opens the same screen at its new address, with its query and hash', async () => {
  for (const [old, name, now] of OLD) {
    assert.deepEqual(await landing(old), { name, at: now }, old)
    assert.deepEqual(await landing(`${old}?x=1&range=4w#h`), { name, at: `${now}?x=1&range=4w#h` }, old)
    // the new address is one of the app's own, not a second redirect
    assert.deepEqual(await landing(now), { name, at: now }, now)
  }
})

test('every old record is in the list above', () => {
  const { router } = open()
  const listed = new Set(OLD.map(([old]) => router.resolve(old).matched.at(-1)?.path))
  assert.deepEqual(oldAddresses.map((r) => r.path).filter((path) => !listed.has(path)), [])
})

test('the old keys and words of a query are said in the new ones, the rest of it stays', async () => {
  for (const [old, now] of [
    ['/ishrana/plan?view=kuvanje&week=2026-12-21&meal=vecera', '/nutrition/plan?view=cooking&week=2026-12-21&meal=dinner'],
    ['/ishrana/plan?view=nedelja&day=2026-12-23', '/nutrition/plan?view=week&day=2026-12-23'],
    ['/ishrana/plan?view=dan&meal=dorucak', '/nutrition/plan?view=day&meal=breakfast'],
    ['/ishrana/plan?meal=rucak#a', '/nutrition/plan?meal=lunch#a'],
    ['/ishrana/plan?meal=uzina', '/nutrition/plan?meal=snack'],
    ['/ishrana/plan?meal=none', '/nutrition/plan?meal=none'],
    ['/ishrana/plan?view=constructor&meal=', '/nutrition/plan?view=constructor&meal='],
    ['/telo?prikaz=mornings&inbox=open', '/body?filter=mornings&inbox=open'],
    ['/plan?dan=2026-12-25&plan=2#a', '/plan?day=2026-12-25&plan=2#a'],
    ['/plan/nedelja/3?dan=2026-12-25', '/plan/week/3?day=2026-12-25'],
    ['/plan/week/3?dan=2026-12-25', '/plan/week/3?day=2026-12-25'],
    ['/trener?thread=55', '/coach/55'],
    ['/trening?view=stats&sport=Run', '/training?view=stats&sport=Run'],
    // written another way
    ['/trening/', '/training'],
    ['/Telo/Novo/Povreda', '/body/new/injury'],
    ['/statistika/Snaga', '/stats/strength'],
  ])
    assert.equal((await landing(old)).at, now, old)
})

test('an old day on the plan is understood while the plan is already open, and Back passes over it', async () => {
  const { router, history } = open()
  // the browser's history.state names the address of the entry it stands on, as vue-router writes it
  globalThis.window = { history: { get state() { return { current: history.location } } } }
  try {
    const at = () => router.currentRoute.value.fullPath
    const settled = () => new Promise((done) => setTimeout(done, 20))
    await router.push('/coach')
    await router.push('/plan')
    await router.push('/plan?dan=2026-12-25')
    assert.equal(at(), '/plan?day=2026-12-25')
    // followed as a link: the page it was followed from is still behind it
    router.back()
    await settled()
    assert.equal(at(), '/plan')
    // an entry an old tab left in the history: Back opens it at its new address, and Back again leaves it
    history.push('/plan?dan=2026-12-24')
    history.push('/records')
    await router.replace('/records')
    router.back()
    await settled()
    assert.equal(at(), '/plan?day=2026-12-24')
    router.back()
    await settled()
    assert.equal(at(), '/plan')
  } finally {
    delete globalThis.window
  }
})

test('the words an address may hold have their labels in both languages', () => {
  for (const language of ['sr', 'en']) {
    const words = JSON.parse(read(`../src/i18n/${language}.json`))
    for (const tab of STATS_TABS) assert.equal(typeof words.screens.stats[tab], 'string', `${language} ${tab}`)
    for (const kind of ENTRY_KINDS) assert.equal(typeof words.wellness.type[kind], 'string', `${language} ${kind}`)
    for (const view of MEAL_PLAN_VIEWS) assert.equal(typeof words.nutrition.plan.view[view], 'string', `${language} ${view}`)
  }
})

test('the screens read a query under the keys and words the redirects give it', async () => {
  const key = async (old) => new URL((await landing(old)).at, 'http://app').search.match(/\w+/)[0]
  // node cannot open a screen, so its source is asked: a key it does not read opens the page without its day or its filter
  assert.match(read('../src/screens/plan/PlanScreen.vue'), new RegExp(`qs\\('${await key('/plan?dan=2026-12-25')}'\\)`))
  assert.match(read('../src/screens/wellness/BodyScreen.vue'), new RegExp(`route\\.query\\.${await key('/telo?prikaz=notes')}\\b`))
  // and no screen reads or writes an old one: only oldAddresses.ts knows them
  assert.deepEqual(sourcesWith(/'(dan|prikaz|nedelja|kuvanje)'|\.(dan|prikaz)\b|\b(dan|prikaz):/), [])
})

test('a new record opens the form of a kind there is, and of no other', () => {
  const { router } = open()
  const kind = (address) => {
    const to = router.resolve(address)
    assert.equal(to.name, 'body-new-entry', address)
    return to.matched.at(-1).props.default(to).kind
  }
  for (const word of ENTRY_KINDS) assert.equal(kind(`/body/new/${word}`), word)
  // the record matches a capital letter too; the form then says there is no such record
  assert.equal(kind('/body/new/Injury'), undefined)
})

test('a link that holds such a word is made in src/router/links.ts, where the word has a type', () => {
  assert.deepEqual(sourcesWith(/name: '(stats|body-new-entry)'/), [])
})

test('the back arrow of a detail knows the lists it is opened from', () => {
  const { router } = open()
  const at = (name, params = {}, query = {}) => router.resolve({ name, params, query }).fullPath
  const filtered = { q: 'a', range: '4w' }

  for (const address of [at('feed'), at('feed', {}, filtered)]) assert.equal(beforeActivity(address), true, address)
  for (const address of [at('activity', { id: 3 }), at('today'), at('body')]) assert.equal(beforeActivity(address), false, address)

  for (const address of [at('stats', { tab: 'strength' }), at('strength-exercise', { id: 3 }), at('strength-exercise', { id: 3 }, { muscle: 'chest' })]) assert.equal(strengthBeforeActivity(address), true, address)
  for (const address of [at('stats', { tab: 'load' }), at('feed'), at('activity', { id: 3 }), at('records'), at('today')]) assert.equal(strengthBeforeActivity(address), false, address)

  for (const address of [at('nutrition-foods'), at('nutrition-foods', {}, filtered), at('nutrition-recipes', {}, filtered), at('nutrition-recipe', { id: 3 })]) assert.equal(beforeFood(address), true, address)
  for (const address of [at('nutrition-food', { id: 3 }), at('nutrition-food-new'), at('nutrition'), at('nutrition-plan')]) assert.equal(beforeFood(address), false, address)

  for (const address of [at('nutrition-recipes'), at('nutrition-recipes', {}, filtered), at('nutrition-foods', {}, filtered), at('nutrition-food', { id: 3 })]) assert.equal(beforeRecipe(address), true, address)
  for (const address of [at('nutrition-recipe', { id: 3 }), at('nutrition-recipe-new'), at('nutrition'), at('nutrition-plan')]) assert.equal(beforeRecipe(address), false, address)

  for (const address of [at('body'), at('body', {}, { filter: 'notes' }), at('body-closed'), at('activity', { id: 3 })]) assert.equal(beforeBodyEntry(address), true, address)
  for (const address of [at('body-entry', { id: 3 }), at('body-log', { id: 3 }), at('body-new'), at('body-morning'), at('feed'), at('today')]) assert.equal(beforeBodyEntry(address), false, address)
})

test('the To log sheet stays away from every form of the Body page and from the check-in, and from nothing else', () => {
  const { router } = open()
  const params = { id: 3, kind: 'injury', tab: 'load', date: '2026-12-25', n: 3 }
  const forms = []
  for (const { name, path, meta } of router.getRoutes()) {
    if (!name || (meta.access ?? 'user') !== 'user' || name === 'onboarding') continue
    const mine = Object.fromEntries(Object.entries(params).filter(([key]) => path.includes(`:${key}`)))
    const address = router.resolve({ name, params: mine }).path
    assert.equal(quietRoute(address), meta.layout === 'bare', address)
    if (meta.layout === 'bare') forms.push(name)
  }
  assert.deepEqual(forms.sort(), ['body-entry-edit', 'body-log', 'body-morning', 'body-new', 'body-new-entry', 'checkin'])
})

// the stack's node container (compose.yaml) has web/ without api/; CI and a checkout have both
const noApi = !existsSync(fileURLToPath(new URL('../../api', import.meta.url))) && 'api/ is not here'

test("every address of the app in the coach's prompts opens a screen of its own", { skip: noApi }, () => {
  const folder = '../../api/resources/ai/'
  const named = []
  for (const file of readdirSync(fileURLToPath(new URL(folder, import.meta.url))).filter((f) => f.endsWith('.md')))
    for (const [, code, link] of read(folder + file).matchAll(/`(\/[^`\s]*)`|\]\((\/[^)\s]*)\)/g)) named.push([file, code ?? link])
  // the prompt names some: a pattern that finds none would prove nothing
  assert.ok(named.length >= 3, String(named))
  const { router } = open()
  for (const [file, address] of named) {
    const record = router.resolve(address).matched.at(-1)
    assert.ok(record?.name, `${file}: ${address} is ${record?.path ?? 'nothing'}`)
  }
})
