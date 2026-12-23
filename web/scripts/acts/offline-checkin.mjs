// A browser check of the offline outbox through the real app (vue-query included), run as a shots act:
//
//   ./mp shots outbox --widths 390 --act web/scripts/acts/offline-checkin.mjs /checkin
//
// On an unlogged past day of the seeded throwaway it answers the five scales, goes OFFLINE, taps
// Save and asserts that: the write lands in IndexedDB (mp-outbox / writes) as exactly one entry,
// the form says "kept on this device" (the mutation resolved { status: 'queued' }) and the Save
// button is not left spinning. Then it leaves the app while still offline (the tab is gone, only
// IndexedDB remains), comes back online, opens the app again and asserts that the launch round
// sent the entry: the store is empty and GET /wellness/checkin/<day> answers logged with the five
// answers. Any failed assertion is thrown, so shots reports it as `act: ...` and exits 1.
//
// The trap it pins: TanStack Query pauses a mutation while navigator.onLine is false unless
// `mutations.networkMode` is 'always' (api/queryClient.ts), and a paused mutation never calls the
// outbox, so the write lived only in the tab's memory.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const messages = (l) => JSON.parse(readFileSync(fileURLToPath(new URL(`../../src/i18n/${l}.json`, import.meta.url)), 'utf8'));

/** The outbox's entries as IndexedDB holds them (lib/outbox.ts idbStore()). */
function stored(page) {
  return page.evaluate(() => new Promise((resolve, reject) => {
    const req = indexedDB.open('mp-outbox', 1);
    req.onerror = () => reject(new Error('cannot open mp-outbox'));
    req.onupgradeneeded = () => { /* not made yet: nothing stored */ };
    req.onsuccess = () => {
      const db = req.result;
      if (!db.objectStoreNames.contains('writes')) { db.close(); resolve([]); return; }
      const all = db.transaction('writes', 'readonly').objectStore('writes').getAll();
      all.onsuccess = () => { db.close(); resolve(all.result.map((e) => ({ method: e.method, url: e.url, state: e.state, scope: e.scope }))); };
      all.onerror = () => { db.close(); reject(new Error('cannot read mp-outbox')); };
    };
  }));
}

async function until(what, fn, ms = 10_000) {
  const end = Date.now() + ms;
  let last;
  for (;;) {
    last = await fn();
    if (last.ok) return last;
    if (Date.now() > end) throw new Error(`${what}: ${JSON.stringify(last.seen)}`);
    await new Promise((r) => setTimeout(r, 250));
  }
}

export default async function act(page, { route, shot, offline, api }) {
  if (!route.startsWith('/checkin')) return;
  const lang = (await page.evaluate(() => document.documentElement.lang || 'sr')).startsWith('en') ? 'en' : 'sr';
  const t = messages(lang).wellness.checkin;
  const origin = new URL(page.url()).origin;

  // an unlogged past day of the throwaway's six seeded weeks
  const list = await api('GET', '/api/v1/wellness/checkins');
  if (list.status !== 200) throw new Error(`GET checkins answered ${list.status}`);
  const day = list.json.days.find((d) => !d.logged && !d.is_future && d.date !== list.json.today)?.date;
  if (!day) throw new Error('no unlogged past day in the seeded window');
  const url = `/wellness/checkin/${day}`;

  await page.goto(`${origin}/checkin?date=${day}`, { waitUntil: 'networkidle' });
  const rows = page.locator('.mp-scale[data-count="5"] .mp-scale__row');
  const n = await rows.count();
  if (n < 5) throw new Error(`expected the five scales, found ${n}`);
  for (let i = 0; i < n; i++) await rows.nth(i).locator('.mp-scale__btn').nth(3).click(); // 4 everywhere
  if ((await stored(page)).length !== 0) throw new Error('the outbox was not empty before the save');

  await offline(true);
  await page.getByRole('button', { name: t.save, exact: true }).click();
  const kept = await until('the write never reached IndexedDB as one entry', async () => {
    const seen = await stored(page);
    return { ok: seen.length === 1 && seen[0].method === 'PUT' && seen[0].url === url && seen[0].state === 'pending', seen };
  });
  await until('the form never said "kept on this device"', async () => {
    const seen = await page.locator('.mp-actionbar__status').innerText().catch(() => '');
    return { ok: seen.includes(t.status.queued), seen };
  });
  const busy = await page.locator('.mp-actionbar [aria-busy="true"]').count();
  if (busy) throw new Error('Save is still spinning after the write was queued');
  await shot('offline-queued', false);

  // the tab goes away while offline: only IndexedDB keeps the write
  await page.goto('about:blank');
  await offline(false);
  await page.goto(`${origin}/checkin?date=${day}`, { waitUntil: 'networkidle' });
  await until('the launch round never sent the kept write', async () => {
    const seen = await stored(page);
    return { ok: seen.length === 0, seen };
  });
  const after = await until('the server never got the check-in', async () => {
    const r = await api('GET', `/api/v1${url}`);
    return { ok: r.status === 200 && r.json?.logged === true, seen: { status: r.status, logged: r.json?.logged } };
  });
  const rec = (await api('GET', `/api/v1${url}`)).json.record;
  if (rec.answered !== 5 || rec.composite !== 20) throw new Error(`the day landed as answered ${rec.answered}, composite ${rec.composite}`);
  void kept; void after;
  await page.waitForTimeout(400);
  await shot('online-sent', false);
}
