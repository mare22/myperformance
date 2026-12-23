#!/usr/bin/env node
// Screenshots of a preview (./mp web-preview <name>) as a signed-in user, against the REAL API.
// Run through `./mp shots <name> <routes...>`, which makes the throwaway account (two-factor on),
// fills it with a synthetic season (mp:demo-seed), calls this, and always deletes the account.
//
//   node scripts/shots.mjs --base http://<name>.localhost:8096 --email e2e-...@example.com \
//        --secrets <700 dir with password.txt and totp.txt> --out <dir> \
//        [--widths 390,1440] [--locale sr|en] [--wait <css selector>] [--timeout ms] -- /route /other?x=1
//
// A route may name a seeded activity it cannot know the id of: `{activity:<feed query>}` is the
// id of the first row of GET /api/v1/training/activities?<feed query>&limit=1 for the signed-in
// throwaway, e.g. '/trening/{activity:sport=TrailRun}' or '/trening/{activity:has_gps=0&sport=Run}'.
// `{api:<path>|<dot path>}` is any value of a GET /api/v1<path> answer, e.g.
// '/snaga/{api:/strength/sessions?status=parsed&limit=1|sessions.0.id}' or
// '/snaga/vezba/{api:/strength/maxes|cards.0.user_exercise_id}'.
// The PNG is named after the route as written (the placeholder, not the id).
//
// `--act <module.mjs>`: after each route has loaded and been shot, the module's default export
// runs as `await act(page, { route, width, shot, offline, api })` to tap, open sheets or hover a chart;
// `await offline(true|false)` takes the context off the network (its failed requests are not
// flagged) and `await api(method, path, body)` calls the API from the page ({status, json});
// `await shot('name')` saves <route-slug>-<name>-<width>.png (full page; `shot('name', false)`
// for the viewport only). The same problem checks apply to whatever it does. The module may also
// export `before(page, { route, width })`, run before the route loads: a `page.route()` there
// answers with synthetic data from the first paint (a state the throwaway cannot reach).
//
// Signs in once through the API (CSRF cookie, login, TOTP challenge: the browser keeps the
// cookies), then opens every route at every width in a fresh context with those cookies
// and saves a full-page PNG <out>/<route-slug>-<width>.png. A shot is flagged (exit code 1) on:
// horizontal overflow, uncaught errors, console errors (CSP violations included: the preview
// sends the live CSP), failed requests, requests to any other origin, API answers >= 400, a
// route that ended on /login, and (phone widths, touch on) a control whose hit area is under
// 44 x 44 px. Nothing secret is printed or written: no trace, no HAR, no video.
// The browser itself runs in the screen's language too (sr: sr_RS, en: en_GB), so a native date
// or time field reads 07. 02. 2027. or 07/02/2027 and 24 hours, as it does for a user there.
//
// A trap when reading the PNGs: Playwright's full-page capture drops the touch emulation while it
// grabs the page, so a phone-width PNG draws the fine-pointer sizes (36 px controls, 28 px sm
// chips). The page itself, and the target probe (it runs before the capture), are touch; for a
// true phone picture take `shot('name', false)` (the viewport) from an --act module.
import { mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { generate } from 'otplib';
import { smallTargets } from './targets.mjs';

const WEB = resolve(fileURLToPath(new URL('..', import.meta.url)));
process.env.PLAYWRIGHT_BROWSERS_PATH = '0';

const argv = process.argv.slice(2);
const dashdash = argv.indexOf('--');
const flags = dashdash >= 0 ? argv.slice(0, dashdash) : argv;
const routes = (dashdash >= 0 ? argv.slice(dashdash + 1) : []).filter(Boolean);
const opt = (k, d) => { const i = flags.indexOf(k); return i >= 0 && flags[i + 1] !== undefined ? flags[i + 1] : d; };

const base = opt('--base');
const email = opt('--email');
const secrets = opt('--secrets');
const outDir = resolve(opt('--out', join(WEB, '..', '.preview', 'shots', 'default')));
const widths = opt('--widths', '390,1440').split(',').map(Number).filter((n) => n > 0);
const locale = opt('--locale', 'sr');
const waitFor = opt('--wait');
const timeout = Number(opt('--timeout', '30000'));
const actPath = opt('--act');
const actModule = actPath ? await import(resolve(actPath)) : null;
const act = actModule?.default ?? null;
const before = actModule?.before ?? null; // optional: runs before each route loads (page.route mocks)
if (!base || !email || !secrets) {
  console.error('usage: shots.mjs --base URL --email E --secrets DIR --out DIR -- /route ...  (./mp shots does this)');
  process.exit(2);
}
if (routes.length === 0) routes.push('/');
const origin = new URL(base).origin;
const password = readFileSync(join(secrets, 'password.txt'), 'utf8').trim();
const totpSecret = readFileSync(join(secrets, 'totp.txt'), 'utf8').trim();

const { chromium } = createRequire(import.meta.url)(join(WEB, 'node_modules/playwright'));

/** fetch() from inside the page: same origin, cookies, the XSRF header axios would send. */
async function api(page, method, path, body) {
  return page.evaluate(async ([m, p, b]) => {
    // __Host-XSRF-TOKEN from an https install, XSRF-TOKEN from a plain-http one (web/src/api/http.ts)
    const jar = document.cookie.split('; ');
    const cookie = jar.find((c) => c.startsWith('__Host-XSRF-TOKEN=')) ?? jar.find((c) => c.startsWith('XSRF-TOKEN='));
    const xsrf = cookie ? decodeURIComponent(cookie.slice(cookie.indexOf('=') + 1)) : '';
    const res = await fetch(p, {
      method: m,
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
      },
      body: b === null ? undefined : JSON.stringify(b),
    });
    let json = null;
    try { json = await res.json(); } catch { /* 204 */ }
    return { status: res.status, json };
  }, [method, path, body ?? null]);
}

async function signIn(browser) {
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  await page.goto(origin + '/login', { waitUntil: 'domcontentloaded' });
  const csrf = await api(page, 'GET', '/sanctum/csrf-cookie');
  if (csrf.status !== 204) throw new Error(`csrf-cookie answered ${csrf.status}`);
  const login = await api(page, 'POST', '/api/v1/login', { email, password, remember: true });
  if (login.status !== 200 || login.json?.two_factor !== true) throw new Error(`login answered ${login.status}`);
  // a code from a fresh 30 s step, not in its last 3 s
  let now = Date.now() / 1000;
  if (30 - (now % 30) < 3) { await new Promise((r) => setTimeout(r, 3500)); now = Date.now() / 1000; }
  const code = await generate({ secret: totpSecret, epoch: Math.floor(now) });
  const challenge = await api(page, 'POST', '/api/v1/two-factor-challenge', { code });
  if (challenge.status !== 204 && challenge.status !== 200) throw new Error(`two-factor challenge answered ${challenge.status}`);
  if (locale !== 'sr') {
    const patch = await api(page, 'PATCH', '/api/v1/user', { locale });
    if (patch.status !== 200) throw new Error(`setting the locale answered ${patch.status}`);
  }
  const me = await api(page, 'GET', '/api/v1/user');
  if (me.status !== 200) throw new Error(`GET /api/v1/user answered ${me.status} after signing in`);
  for (const route of routes) {
    let r = resolved.get(route) ?? route;
    const m = /\{activity:([^}]*)\}/.exec(r);
    if (m) {
      const found = await api(page, 'GET', `/api/v1/training/activities?${m[1]}&limit=1&shapes=0`);
      const id = found.json?.activities?.[0]?.id;
      if (found.status !== 200 || !id) throw new Error(`no activity for ${route} (${found.status})`);
      r = r.replace(m[0], String(id));
    }
    // `{api:<path under /api/v1>|<dot path>}`: any seeded id, e.g. '/snaga/{api:/strength/sessions?status=parsed&limit=1|sessions.0.id}'
    const a = /\{api:([^|}]*)\|([^}]*)\}/.exec(r);
    if (a) {
      const found = await api(page, 'GET', `/api/v1${a[1]}`);
      const id = a[2].split('.').reduce((v, k) => (v == null ? v : v[k]), found.json);
      if (found.status !== 200 || id == null) throw new Error(`no ${a[2]} for ${route} (${found.status})`);
      r = r.replace(a[0], String(id));
    }
    if (r !== route) resolved.set(route, r);
  }
  const state = await ctx.storageState();
  await ctx.close();
  return state;
}

const resolved = new Map();
const slug = (route) => route.replace(/^\//, '').replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'root';

mkdirSync(outDir, { recursive: true });
for (const f of readdirSync(outDir)) if (f.endsWith('.png') || f === 'report.json') rmSync(join(outDir, f));

// A native date or time field is drawn in the browser's own language, which headless Chromium
// reads from the environment and not from the context's locale: without this every such field
// reads mm/dd/yyyy and 09:00 AM whatever the screen's language is.
const browser = await chromium.launch({ env: { ...process.env, LANGUAGE: locale === 'en' ? 'en_GB' : 'sr_RS' } });
let bad = 0;
const report = [];
try {
  const state = await signIn(browser);
  for (const route of routes) {
    for (const w of widths) {
      const phone = w < 1024;
      const ctx = await browser.newContext({
        storageState: state,
        viewport: { width: w, height: phone ? 844 : 900 },
        deviceScaleFactor: 2,
        isMobile: phone,
        hasTouch: phone,
        locale: locale === 'en' ? 'en-GB' : 'sr-Latn-RS',
        timezoneId: 'Europe/Belgrade',
        reducedMotion: 'reduce',
        colorScheme: 'light', // the app stays dark on a light OS
      });
      ctx.setDefaultTimeout(timeout);
      await ctx.addInitScript((l) => { try { localStorage.setItem('mp.locale', l); } catch { /* blocked */ } }, locale);
      // Za upis would open by itself over every route (a seeded season always has something waiting);
      // an --act module that wants it opens it (`?inbox=open`), or sets 'on' and reloads (this runs
      // on every load, so it only fills an empty key)
      await ctx.addInitScript(() => { try { if (localStorage.getItem('mp.inbox.auto') === null) localStorage.setItem('mp.inbox.auto', 'off'); } catch { /* blocked */ } });
      const page = await ctx.newPage();
      const problems = [];
      // an act may take the page offline (`await offline(true)`): requests it then makes fail by design
      let isOffline = false;
      const offline = async (on) => { isOffline = !!on; await ctx.setOffline(!!on); };
      page.on('pageerror', (e) => problems.push(`page error: ${e.message}`));
      page.on('console', (m) => {
        if (m.type() === 'error' && !m.text().startsWith('Failed to load resource')) problems.push(`console: ${m.text()}`);
      });
      page.on('response', (r) => {
        const u = new URL(r.url());
        if (u.origin === origin && (u.pathname.startsWith('/api/') || u.pathname.startsWith('/sanctum/')) && r.status() >= 400) {
          problems.push(`API ${r.status()}: ${r.request().method()} ${u.pathname}${u.search}`);
        }
      });
      page.on('requestfailed', (r) => {
        const why = r.failure()?.errorText ?? '';
        if (why !== 'net::ERR_ABORTED' && !(isOffline && why === 'net::ERR_INTERNET_DISCONNECTED')) problems.push(`request failed: ${r.url()} ${why}`);
      });
      page.on('request', (r) => {
        const u = r.url();
        if (!u.startsWith(origin) && !u.startsWith('data:') && !u.startsWith('blob:')) problems.push(`external request: ${u}`);
      });

      const target = resolved.get(route) ?? route;
      if (before) await before(page, { route, width: w }).catch((e) => problems.push(`before: ${e.message.split('\n')[0]}`));
      await page.goto(origin + target, { waitUntil: 'networkidle' }).catch((e) => problems.push(`navigation: ${e.message.split('\n')[0]}`));
      await page.evaluate(() => document.fonts.ready).catch(() => {});
      if (waitFor) await page.waitForSelector(waitFor).catch(() => problems.push(`never appeared: ${waitFor}`));
      await page.waitForTimeout(800); // lazy chunks, the first chart and map frames
      const info = await page.evaluate((vw) => {
        const wide = [];
        for (const el of document.querySelectorAll('body *')) {
          const r = el.getBoundingClientRect();
          if (r.width > 0 && r.right > vw + 1 && getComputedStyle(el).position !== 'fixed'
            && !el.closest('.mp-subbar, .mp-chip-row, .mp-tabs, .mp-daystrip, .mp-suggest, .mp-rangepicker__presets, .mp-table')) {
            wide.push(`${el.tagName.toLowerCase()}.${String(el.className).trim().split(/\s+/).slice(0, 2).join('.')} (${Math.round(r.left)}..${Math.round(r.right)})`);
            if (wide.length >= 8) break;
          }
        }
        return { scrollW: document.documentElement.scrollWidth, clientW: document.documentElement.clientWidth, url: location.pathname + location.search, wide };
      }, w);
      if (info.scrollW > info.clientW) problems.push(`OVERFLOW: page is ${info.scrollW}px wide at ${w}px: ${info.wide.join(', ')}`);
      if (info.url.startsWith('/login')) problems.push('landed on /login: not signed in');
      if (phone) {
        const small = await page.evaluate(smallTargets);
        if (small.length) problems.push(`TARGETS under 44 px on touch: ${small.join(', ')}`);
      }
      const file = join(outDir, `${slug(route)}-${w}.png`);
      await page.screenshot({ path: file, fullPage: true });
      if (act) {
        const shot = async (name, full = true) => page.screenshot({ path: join(outDir, `${slug(route)}-${name}-${w}.png`), fullPage: full });
        await act(page, { route, width: w, shot, offline, api: (m, p, b) => api(page, m, p, b) }).catch((e) => problems.push(`act: ${e.message.split('\n')[0]}`));
        const after = await page.evaluate(() => ({ scrollW: document.documentElement.scrollWidth, clientW: document.documentElement.clientWidth }));
        if (after.scrollW > after.clientW) problems.push(`OVERFLOW after act: page is ${after.scrollW}px wide at ${w}px`);
      }
      console.log(`${(problems.length ? 'PROBLEMS' : 'ok').padEnd(8)} ${route} @ ${w}px -> ${file}${info.url !== target ? `  (landed on ${info.url})` : ''}`);
      for (const p of problems) console.log(`         ${p}`);
      if (problems.length) bad++;
      report.push({ route, width: w, file, landed: info.url, problems });
      await ctx.close();
    }
  }
} catch (e) {
  console.error(`shots: ${e.message}`);
  bad++;
} finally {
  await browser.close();
  writeFileSync(join(outDir, 'report.json'), JSON.stringify(report, null, 2));
}
process.exit(bad ? 1 : 0);
