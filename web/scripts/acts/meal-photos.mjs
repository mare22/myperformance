// Meal photos through the real app and API, run as a shots act:
//
//   ./mp shots meal-photos --act web/scripts/acts/meal-photos.mjs /nutrition
//
// On today's diary of the seeded throwaway: opens "Add food" for Dinner (the phone's sheet at
// 390, the side column at 1440), goes to Sentence and adds pictures the three ways the screen
// takes them - the file input (Playwright's setInputFiles: what the iPhone's picker hands over),
// a paste into the textarea (a ClipboardEvent carrying an image file) and, on desktop, a drop on
// the panel - marks one as a nutrition label, types "pola ovoga" (half of this) and saves. Then
// it asserts the meal came back with its photos (GET diary: kinds in order, the picture served to its
// owner as an image), and shoots: the panel with its squares, the day with the meal's strip, the viewer, and
// the meal's edit sheet (a kind switched there and saved through PATCH /photos/{id}).
// The pictures are drawn in the page on a canvas: no picture file is in the repo. Any failed
// assertion is thrown, so shots reports it as `act: ...` and exits 1.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { smallTargets } from '../targets.mjs';

const messages = (l) => JSON.parse(readFileSync(fileURLToPath(new URL(`../../src/i18n/${l}.json`, import.meta.url)), 'utf8'));

async function until(what, fn, ms = 20_000) {
  const end = Date.now() + ms;
  let last;
  for (;;) {
    last = await fn();
    if (last.ok) return last;
    if (Date.now() > end) throw new Error(`${what}: ${JSON.stringify(last.seen)}`);
    await new Promise((r) => setTimeout(r, 250));
  }
}

/** Synthetic pictures as base64 JPEG/PNG, drawn by the page's canvas in the theme's tokens (a plate, a label). */
function draw(page) {
  return page.evaluate(async () => {
    const css = getComputedStyle(document.documentElement);
    const tok = (name) => css.getPropertyValue(name).trim();
    const blob = (c, type, q) => new Promise((r) => c.toBlob(r, type, q));
    const b64 = async (b) => {
      const bytes = new Uint8Array(await b.arrayBuffer());
      let s = '';
      for (let i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
      return btoa(s);
    };
    const plate = (w, h, food) => {
      const c = document.createElement('canvas'); c.width = w; c.height = h; const g = c.getContext('2d');
      g.fillStyle = tok('--surface-3'); g.fillRect(0, 0, w, h);
      g.fillStyle = tok('--text-1'); g.beginPath(); g.arc(w / 2, h / 2, Math.min(w, h) * 0.42, 0, Math.PI * 2); g.fill();
      g.fillStyle = tok(food); g.beginPath(); g.ellipse(w * 0.42, h * 0.45, w * 0.16, h * 0.11, 0.4, 0, Math.PI * 2); g.fill();
      g.fillStyle = tok('--status-ok'); for (let i = 0; i < 9; i++) { g.beginPath(); g.arc(w * (0.4 + 0.03 * i), h * (0.66 - 0.02 * (i % 3)), w * 0.03, 0, Math.PI * 2); g.fill(); }
      return c;
    };
    const label = (w, h) => {
      const c = document.createElement('canvas'); c.width = w; c.height = h; const g = c.getContext('2d');
      g.fillStyle = tok('--text-1'); g.fillRect(0, 0, w, h); g.fillStyle = tok('--surface-0');
      g.font = `bold ${Math.round(h / 18)}px sans-serif`; g.fillText('Hranljiva vrednost', w * 0.07, h * 0.1);
      g.font = `${Math.round(h / 26)}px sans-serif`;
      [['Energija', '368 kcal'], ['Masti', '6,9 g'], ['Ugljeni hidrati', '58,7 g'], ['Proteini', '13,5 g'], ['So', '0,02 g']].forEach(([a, b], i) => {
        const y = h * (0.22 + i * 0.12); g.fillText(a, w * 0.07, y); g.fillText(b, w * 0.6, y); g.fillRect(w * 0.07, y + h * 0.02, w * 0.86, 2);
      });
      return c;
    };
    return {
      dish: await b64(await blob(plate(2400, 1800, '--metric-kcal'), 'image/jpeg', 0.9)),
      label: await b64(await blob(label(1200, 1600), 'image/png')),
      pasted: await b64(await blob(plate(900, 900, '--zone-2'), 'image/jpeg', 0.9)),
      dropped: await b64(await blob(plate(1600, 1200, '--macro-fat'), 'image/jpeg', 0.9)),
    };
  });
}

/** Paste (or drop) a picture on an element the way a browser delivers it. */
function deliver(page, selector, base64, how) {
  return page.evaluate(([sel, data, kind]) => {
    const el = document.querySelector(sel);
    if (!el) throw new Error(`no ${sel}`);
    const bytes = Uint8Array.from(atob(data), (c) => c.charCodeAt(0));
    const file = new File([bytes], kind === 'paste' ? 'image.png' : 'tanjir.jpg', { type: 'image/jpeg' });
    const dt = new DataTransfer();
    dt.items.add(file);
    if (kind === 'paste') {
      el.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
    } else {
      for (const type of ['dragenter', 'dragover', 'drop']) el.dispatchEvent(new DragEvent(type, { dataTransfer: dt, bubbles: true, cancelable: true }));
    }
  }, [selector, base64, how]);
}

export default async function act(page, { route, width, shot, api }) {
  if (!route.startsWith('/nutrition')) return;
  const phone = width < 1024;
  const lang = (await page.evaluate(() => document.documentElement.lang || 'sr')).startsWith('en') ? 'en' : 'sr';
  const m = messages(lang);
  const t = m.nutrition;
  const pics = await draw(page);

  // ---- the add panel, Sentence ----------------------------------------------------------------
  let panel;
  if (phone) {
    const dinner = page.locator('.mp-meal', { has: page.locator('.mp-meal__title', { hasText: t.diary.slot.dinner }) });
    await dinner.locator('.mp-meal__add').first().click();
    panel = page.locator('.mp-sheet');
    await panel.waitFor();
  } else {
    panel = page.locator('.mp-card', { has: page.getByRole('tab', { name: t.diary.add.modeSentence }) }).first();
    await panel.getByRole('button', { name: t.diary.slot.dinner, exact: true }).click();
  }
  await panel.getByRole('tab', { name: t.diary.add.modeSentence }).click();
  const zone = phone ? '.mp-sheet .mp-dropzone' : '.mp-shell .mp-dropzone';

  // 1) the photo button's input (what the iPhone's camera or library hands over), two at once
  await panel.locator('input[type=file]').setInputFiles([
    { name: 'IMG_0001.jpg', mimeType: 'image/jpeg', buffer: Buffer.from(pics.dish, 'base64') },
    { name: 'IMG_0002.png', mimeType: 'image/png', buffer: Buffer.from(pics.label, 'base64') },
  ]);
  // 2) a paste into the textarea; 3) on desktop, a drop on the panel
  await deliver(page, `${zone} textarea`, pics.pasted, 'paste');
  if (!phone) await deliver(page, zone, pics.dropped, 'drop');
  const want = phone ? 3 : 4;
  await until('the photos went up', async () => {
    const seen = await panel.locator('.mp-photos__item').evaluateAll((els) => els.map((e) => e.getAttribute('data-state') || 'done'));
    return { ok: seen.length === want && seen.every((s) => s === 'done'), seen };
  });
  // the second is a nutrition label
  await panel.locator('.mp-photos__kind').nth(1).click();
  await panel.locator('textarea').fill('pola ovoga');
  // the squares' controls are fingers' size on a phone (remove, kind, the add tile's input)
  if (phone) {
    const small = (await page.evaluate(smallTargets)).filter((x) => /mp-photos/.test(x));
    if (small.length) throw new Error(`photo controls under 44 px: ${small.join(', ')}`);
  }
  await shot('panel', false);
  if (!phone) {
    // the drop state, as a file is held over the panel
    await page.evaluate((sel) => {
      const dt = new DataTransfer();
      dt.items.add(new File([new Uint8Array([1])], 'x.jpg', { type: 'image/jpeg' }));
      document.querySelector(sel).dispatchEvent(new DragEvent('dragenter', { dataTransfer: dt, bubbles: true, cancelable: true }));
    }, zone);
    await shot('drop', false);
    await page.evaluate((sel) => document.querySelector(sel).dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true })), zone);
  }
  // the viewer over the panel's squares
  await panel.locator('.mp-photos__open').nth(1).click();
  await page.locator('.mp-viewer').waitFor();
  await shot('panel-viewer', false);
  await page.keyboard.press('Escape');
  await page.locator('.mp-viewer').waitFor({ state: 'detached' });

  // ---- save: the meal and its photos on the server --------------------------------------------
  const saveName = t.diary.sentence.save.replace('{slot}', t.diary.slotInto.dinner);
  await panel.getByRole('button', { name: saveName }).click();
  const meal = (
    await until('the meal came back with its photos', async () => {
      const day = await api('GET', '/api/v1/nutrition/diary');
      const meals = (day.json?.slots ?? []).flatMap((s) => s.meals).filter((x) => x.sentence === 'pola ovoga');
      const last = meals[meals.length - 1];
      return { ok: !!last && (last.photos ?? []).length === want, seen: { status: day.status, photos: last?.photos?.map((p) => p.kind) }, meal: last };
    })
  ).meal;
  if (meal.photos[1].kind !== 'food_label' || meal.photos[0].kind !== 'meal') throw new Error(`kinds ${meal.photos.map((p) => p.kind)}`);
  const served = await page.evaluate(async (url) => {
    const r = await fetch(url, { credentials: 'same-origin' });
    return { status: r.status, type: r.headers.get('content-type'), cache: r.headers.get('cache-control'), bytes: (await r.arrayBuffer()).byteLength };
  }, meal.photos[0].url);
  if (served.status !== 200 || !/^image\/(jpeg|png|webp)/.test(served.type || '') || served.bytes < 1000) throw new Error(`photo served ${JSON.stringify(served)}`);
  // the picture went up made small on the device: an upright JPEG of at most 2048 px
  if (Math.max(meal.photos[0].width ?? 9999, meal.photos[0].height ?? 9999) > 2048 || meal.photos[0].mime !== 'image/jpeg') {
    throw new Error(`not downscaled on the device: ${JSON.stringify(meal.photos[0])}`);
  }
  if (phone) {
    const done = page.locator('.mp-sheet__footer .mp-btn');
    if (await done.count()) await done.first().click();
    await page.locator('.mp-sheet').waitFor({ state: 'detached' });
  }

  // ---- the day: the meal's strip, the viewer ---------------------------------------------------
  const strip = page.locator('.mp-meal .mp-photos[data-size="sm"]').last();
  await strip.waitFor();
  await strip.scrollIntoViewIfNeeded();
  await shot('day');
  await strip.locator('.mp-photos__open').nth(1).click();
  await page.locator('.mp-viewer').waitFor();
  await page.waitForTimeout(300);
  await shot('viewer', false);
  await page.keyboard.press('ArrowRight');
  await page.keyboard.press('Escape');
  await page.locator('.mp-viewer').waitFor({ state: 'detached' });

  // ---- the edit sheet: the meal's photos, a kind switched (PATCH /photos/{id}) -----------------
  const row = page.locator('.mp-meal__item', { hasText: 'pola ovoga' }).last();
  await (await row.locator('.mp-meal__hit').count() ? row.locator('.mp-meal__hit') : row).click();
  const sheet = page.locator('.mp-sheet');
  await sheet.waitFor();
  await sheet.locator('.mp-photos__kind').first().click();
  await until('the kind was saved', async () => {
    const day = await api('GET', '/api/v1/nutrition/diary');
    const got = (day.json?.slots ?? []).flatMap((s) => s.meals).find((x) => x.id === meal.id);
    return { ok: got?.photos?.[0]?.kind === 'food_label', seen: got?.photos?.map((p) => p.kind) };
  });
  await page.waitForTimeout(300);
  await shot('edit', false);
  await page.keyboard.press('Escape');
}
