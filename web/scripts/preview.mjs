#!/usr/bin/env node
// The preview harness: build the SPA somewhere that is NOT web/dist (web/dist is what mp-nginx
// serves - writing it is a deploy), serve it on loopback with a MOCK API, and screenshot routes at
// phone and desktop widths with the checks that block a screen (horizontal overflow, JS errors,
// failed or external requests).
//
//   cd web
//   export npm_config_cache="$PWD/../.cache/npm" PLAYWRIGHT_BROWSERS_PATH=0
//   node scripts/preview.mjs build [--out DIR]                 # vite build -> DIR (default .cache/preview/build-<time>)
//   node scripts/preview.mjs shoot --dir DIR --routes /,/login [--widths 390,1440] [--user user|setup|password|none]
//        [--mocks scripts/preview-mocks/<file>.mjs] [--locale sr|en] [--out DIR] [--full] [--clip 0-1600]
//        [--wait <css selector>] [--name <prefix>] [--session key=value,...] [--slice 1600] [--json]
//        [--tall] [--act <module.mjs>]
//   node scripts/preview.mjs serve --dir DIR [--port 8790] [--user ...] [--mocks ...]   # look by hand
//
// The API is never the real one: GET /api/v1/user answers a synthetic user (--user; `none` = 401,
// signed out), /sanctum/csrf-cookie 204, and every other /api request is looked up in the --mocks
// module (synthetic data only, never a real account's) or answered 404 {"code":"not_mocked"} and
// reported. A mocks module exports `default` as an object { 'GET /api/v1/activities': body | (req) => body
// | { status, body } } or a function (method, url, body) => undefined | { status?, body }.
// The page is checked for: horizontal overflow at each width, uncaught errors, console errors,
// requests that failed, requests to any other host, unmocked API calls, and (phone widths, touch
// on) a control whose hit area is under 44 x 44 px - the same probe as ./mp shots (targets.mjs),
// so the signed-out screens (sign-in, 2FA, password setup) are probed too. Any of them -> exit 1.
//
// `--tall`: the whole page as a phone really draws it. Playwright's full-page capture drops the
// touch emulation while it grabs the page (a phone PNG then shows the fine-pointer sizes), so this
// grows the viewport to the page's height instead and shoots that; what is fixed to the screen
// (the tab bar, a floating button) is then at the foot of the picture.
// `--act <module.mjs>`: after each route has loaded and been shot, the module's default export
// runs as `await act(page, { route, width, shot, offline, expect })` to tap, type or open a sheet;
// `await shot('name')` saves <route-slug>-<name>-<width>.png (the whole page; `shot('name', false)`
// the screen as it stands, for a sheet or a dialog), `await offline(true|false)` takes the page
// off the network (its failed requests are then not flagged) and `expect(409)` says an API answer
// with that status is the state the act is after, not a fault. The same checks apply to what it does.
import { spawnSync } from 'node:child_process';
import { createServer } from 'node:http';
import { createReadStream, existsSync, mkdirSync, readFileSync, statSync } from 'node:fs';
import { createRequire } from 'node:module';
import { extname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { smallTargets } from './targets.mjs';

const WEB = resolve(fileURLToPath(new URL('..', import.meta.url)));
const REPO = resolve(WEB, '..');
process.env.PLAYWRIGHT_BROWSERS_PATH = '0';
process.env.npm_config_cache ??= join(REPO, '.cache/npm');

const [cmd, ...args] = process.argv.slice(2);
const opt = (k, d) => { const i = args.indexOf(k); return i >= 0 && args[i + 1] !== undefined ? args[i + 1] : d; };
const has = (k) => args.includes(k);

/** Synthetic users only (the fictional runner Nikola). */
const USERS = {
  user: { id: 2, name: 'Nikola Primer', email: 'nikola@primer.test', locale: 'sr', timezone: 'Europe/Belgrade', week_start: 'monday', two_factor_enabled: true, password_change_required: false, onboarded: true },
  // two-factor off, an own password: the app is open, and /setup-2fa can be opened from Podešavanja
  setup: { id: 4, name: 'Novi Korisnik', email: 'novi@primer.test', locale: 'sr', timezone: 'Europe/Belgrade', week_start: 'monday', two_factor_enabled: false, password_change_required: false, onboarded: true },
  // a temporary password still to replace: every screen leads to /setup-password
  password: { id: 5, name: 'Novi Korisnik', email: 'novi@primer.test', locale: 'sr', timezone: 'Europe/Belgrade', week_start: 'monday', two_factor_enabled: false, password_change_required: true, onboarded: true },
};

/* ---- build --------------------------------------------------------------------------------- */

function build(out) {
  const dir = resolve(out ?? join(REPO, '.cache/preview', `build-${Date.now()}`));
  if (dir === resolve(WEB, 'dist')) throw new Error('refusing to build into web/dist: that is the deploy (./mp web-build)');
  mkdirSync(dir, { recursive: true });
  const r = spawnSync('npx', ['vite', 'build', '--outDir', dir, '--emptyOutDir', '--logLevel', 'warn'], { cwd: WEB, stdio: 'inherit', env: process.env });
  if (r.status !== 0) process.exit(r.status ?? 1);
  return dir;
}

/* ---- the mock API + static server ------------------------------------------------------------ */

const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2', '.svg': 'image/svg+xml', '.png': 'image/png', '.json': 'application/json', '.webmanifest': 'application/manifest+json', '.pmtiles': 'application/octet-stream' };

async function loadMocks(file) {
  if (!file) return null;
  const mod = await import(pathToFileURL(resolve(WEB, file)).href);
  return mod.default ?? mod;
}

function readBody(req) {
  return new Promise((ok) => { let s = ''; req.on('data', (c) => (s += c)); req.on('end', () => { try { ok(s ? JSON.parse(s) : null); } catch { ok(s); } }); });
}

async function startServer({ dir, port = 0, user = 'user', locale = 'sr', mocks = null, log = [] }) {
  const root = resolve(dir);
  if (!existsSync(join(root, 'index.html'))) throw new Error(`no build in ${root} (run: node scripts/preview.mjs build)`);
  const me = user === 'none' ? null : USERS[user];
  if (user !== 'none' && !me) throw new Error(`--user must be one of ${Object.keys(USERS).join(', ')}, none`);
  // the signed-in user's own language wins in the app, so it follows --locale
  let profile = me ? { ...me, locale } : null;

  const server = createServer(async (req, res) => {
    const url = new URL(req.url, 'http://preview');
    const send = (status, body, type = 'application/json') => {
      res.writeHead(status, { 'Content-Type': type, 'Cache-Control': 'no-store' });
      res.end(type === 'application/json' ? JSON.stringify(body) : body);
    };
    if (url.pathname.startsWith('/api/') || url.pathname.startsWith('/sanctum/') || url.pathname === '/up') {
      const method = req.method ?? 'GET';
      const body = method === 'GET' ? null : await readBody(req);
      const key = `${method} ${url.pathname}`;
      if (key === 'GET /sanctum/csrf-cookie') return send(204, '', 'text/plain');
      if (key === 'GET /api/v1/user') return profile ? send(200, { data: profile }) : send(401, { message: 'Unauthenticated.' });
      if (key === 'PATCH /api/v1/user' && profile) { profile = { ...profile, ...body }; return send(200, { data: profile }); }
      if (key === 'POST /api/v1/logout') { profile = null; return send(204, '', 'text/plain'); }
      let answer;
      if (typeof mocks === 'function') answer = await mocks(method, url.pathname + url.search, body);
      else if (mocks && Object.hasOwn(mocks, key)) answer = mocks[key];
      else if (mocks && Object.hasOwn(mocks, `${method} ${url.pathname}${url.search}`)) answer = mocks[`${method} ${url.pathname}${url.search}`];
      if (typeof answer === 'function') answer = await answer({ method, url, body });
      if (answer === undefined) { log.push(`not mocked: ${key}`); return send(404, { message: 'not mocked', code: 'not_mocked' }); }
      if (answer && typeof answer === 'object' && 'status' in answer && 'body' in answer) return send(answer.status, answer.body);
      return send(200, answer);
    }
    // static files, SPA fallback to index.html
    let file = join(root, decodeURIComponent(url.pathname));
    if (!file.startsWith(root) || !existsSync(file) || statSync(file).isDirectory()) file = join(root, 'index.html');
    res.writeHead(200, { 'Content-Type': TYPES[extname(file)] ?? 'application/octet-stream' });
    createReadStream(file).pipe(res);
  });
  await new Promise((ok) => server.listen(port, '127.0.0.1', ok));
  return { server, origin: `http://127.0.0.1:${server.address().port}` };
}

/* ---- shoot ------------------------------------------------------------------------------------ */

async function shoot() {
  const dir = opt('--dir');
  if (!dir) throw new Error('--dir <build dir> is required (node scripts/preview.mjs build prints it)');
  const routes = opt('--routes', '/').split(',').map((s) => s.trim()).filter(Boolean);
  const widths = opt('--widths', '390,1440').split(',').map(Number);
  const user = opt('--user', 'user');
  const locale = opt('--locale', 'sr');
  const name = opt('--name', '');
  const outDir = resolve(opt('--out', join(REPO, '.cache/preview/shots')));
  const clip = opt('--clip');
  const waitFor = opt('--wait');
  // --session mp.auth.challenge=1 (the pending 2FA login the challenge screen needs)
  const sessionPairs = (opt('--session', '') || '').split(',').filter(Boolean).map((kv) => kv.split('='));
  mkdirSync(outDir, { recursive: true });

  const tall = has('--tall');
  const actPath = opt('--act');
  const act = actPath ? (await import(pathToFileURL(resolve(WEB, actPath)).href)).default : null;

  const log = [];
  const mocks = await loadMocks(opt('--mocks'));
  const { server, origin } = await startServer({ dir, user, locale, mocks, log });
  const { chromium } = createRequire(import.meta.url)(join(WEB, 'node_modules/playwright'));
  const browser = await chromium.launch();
  let bad = 0;
  const shots = [];
  try {
    for (const route of routes) {
      for (const w of widths) {
        const phone = w < 1024;
        const ctx = await browser.newContext({
          viewport: { width: w, height: phone ? 844 : 900 },
          deviceScaleFactor: 2,
          isMobile: phone,
          hasTouch: phone,
          locale: locale === 'sr' ? 'sr-Latn-RS' : 'en-GB',
          timezoneId: 'Europe/Belgrade',
          reducedMotion: 'reduce',
          colorScheme: 'light', // the app must stay dark on a light OS
        });
        await ctx.addInitScript(([l, session]) => {
          try {
            localStorage.setItem('mp.locale', l);
            for (const [k, v] of session) sessionStorage.setItem(k, v);
          } catch { /* blocked storage */ }
        }, [locale, sessionPairs]);
        const page = await ctx.newPage();
        const problems = [];
        const screen = { width: w, height: phone ? 844 : 900 };
        // an act may take the page offline: the requests it then makes fail by design
        let isOffline = false;
        const offline = async (on) => { isOffline = !!on; await ctx.setOffline(!!on); };
        /** The whole page: full-page capture, or with --tall a viewport as high as the page. */
        const capture = async (path, whole) => {
          if (!whole || !tall) {
            if (tall) await page.setViewportSize(screen);
            await page.screenshot({ path, fullPage: whole });
            return;
          }
          await page.setViewportSize(screen);
          const h = await page.evaluate(() => document.documentElement.scrollHeight);
          await page.setViewportSize({ width: w, height: Math.min(Math.max(h, screen.height), 12_000) });
          await page.waitForTimeout(150);
          await page.screenshot({ path });
          await page.setViewportSize(screen);
        };
        const expected = new Set();
        page.on('pageerror', (e) => problems.push(`page error: ${e.message}`));
        // the browser logs every 4xx as "Failed to load resource"; API answers are judged below instead
        page.on('console', (m) => { if (m.type() === 'error' && !m.text().startsWith('Failed to load resource')) problems.push(`console: ${m.text()}`); });
        page.on('response', (r) => {
          const u = new URL(r.url());
          if (!u.pathname.startsWith('/api/') || r.status() < 400) return;
          if (r.status() === 401 && u.pathname === '/api/v1/user' && user === 'none') return; // signed out: expected
          if (r.status() === 404) return; // not mocked: reported from the server log
          if (expected.has(r.status())) return; // the act said this refusal is the state it is after
          problems.push(`API ${r.status()}: ${r.request().method()} ${u.pathname}`);
        });
        page.on('requestfailed', (r) => {
          const why = r.failure()?.errorText ?? '';
          if (!(isOffline && why === 'net::ERR_INTERNET_DISCONNECTED') && !(act && why === 'net::ERR_ABORTED')) problems.push(`request failed: ${r.url()} ${why}`);
        });
        page.on('request', (r) => { if (!r.url().startsWith(origin) && !r.url().startsWith('data:') && !r.url().startsWith('blob:')) problems.push(`external request: ${r.url()}`); });
        const before = log.length;
        await page.goto(origin + route, { waitUntil: 'networkidle' });
        await page.evaluate(() => document.fonts.ready);
        if (waitFor) await page.waitForSelector(waitFor, { timeout: 10_000 }).catch(() => problems.push(`never appeared: ${waitFor}`));
        await page.waitForTimeout(700); // lazy chunks, chart first draw
        const info = await page.evaluate((vw) => {
          const wide = [];
          for (const el of document.querySelectorAll('body *')) {
            const r = el.getBoundingClientRect();
            const style = getComputedStyle(el);
            if (r.width > 0 && r.right > vw + 1 && style.position !== 'fixed' && !el.closest('.mp-subbar, .mp-chip-row, .mp-tabs, .mp-daystrip, .mp-suggest, .mp-rangepicker__presets, .mp-table')) {
              wide.push(`${el.tagName.toLowerCase()}.${String(el.className).trim().split(/\s+/).slice(0, 2).join('.')} (${Math.round(r.left)}..${Math.round(r.right)})`);
              if (wide.length >= 8) break;
            }
          }
          return { scrollW: document.documentElement.scrollWidth, clientW: document.documentElement.clientWidth, h: document.documentElement.scrollHeight, wide, url: location.pathname + location.search };
        }, w);
        if (info.scrollW > info.clientW) problems.push(`OVERFLOW: page is ${info.scrollW}px wide at ${w}px: ${info.wide.join(', ')}`);
        if (phone) {
          const small = await page.evaluate(smallTargets);
          if (small.length) problems.push(`TARGETS under 44 px on touch: ${small.join(', ')}`);
        }
        for (const line of log.slice(before)) problems.push(line);
        const slug = (name ? `${name}-` : '') + (route.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'root');
        const file = join(outDir, `${slug}-${w}.png`);
        const full = has('--full');
        let shotClip;
        if (clip) { const [y0, y1] = clip.split('-').map(Number); shotClip = { x: 0, y: y0, width: w, height: Math.min(y1, info.h) - y0 }; }
        const slice = Number(opt('--slice', '0'))
        if (slice > 0) {
          // a tall page as readable pieces: <slug>-<w>-1.png, -2.png ... (each `slice` CSS px high)
          for (let y = 0, i = 1; y < info.h; y += slice, i++) {
            await page.screenshot({ path: file.replace(/\.png$/, `-${i}.png`), fullPage: true, clip: { x: 0, y, width: w, height: Math.min(slice, info.h - y) } })
          }
        } else if (tall && !clip) {
          await capture(file, true);
        } else {
          await page.screenshot({ path: file, fullPage: full || !!clip, clip: shotClip });
        }
        if (act) {
          const shot = (label, whole = true) => capture(file.replace(/-(\d+)\.png$/, `-${label}-$1.png`), whole);
          const expect = (status) => expected.add(status);
          await act(page, { route, width: w, shot, offline, expect }).catch((e) => problems.push(`act: ${e.message.split('\n')[0]}`));
          const after = await page.evaluate(() => ({ scrollW: document.documentElement.scrollWidth, clientW: document.documentElement.clientWidth }));
          if (after.scrollW > after.clientW) problems.push(`OVERFLOW after act: page is ${after.scrollW}px wide at ${w}px`);
          if (phone) {
            const small = await page.evaluate(smallTargets);
            if (small.length) problems.push(`TARGETS under 44 px on touch after act: ${small.join(', ')}`);
          }
          for (const line of log.slice(before)) if (!problems.includes(line)) problems.push(line);
        }
        const status = problems.length ? 'PROBLEMS' : 'ok';
        console.log(`${status.padEnd(8)} ${route} @ ${w}px -> ${file}${info.url !== route ? `  (landed on ${info.url})` : ''}`);
        for (const p of problems) console.log(`         ${p}`);
        if (problems.length) bad++;
        shots.push({ route, width: w, file, landed: info.url, problems });
        await ctx.close();
      }
    }
  } finally {
    await browser.close();
    server.close();
  }
  if (has('--json')) console.log(JSON.stringify(shots, null, 2));
  process.exit(bad ? 1 : 0);
}

/* ---- main ------------------------------------------------------------------------------------- */

if (cmd === 'build') {
  console.log(build(opt('--out')));
} else if (cmd === 'shoot') {
  await shoot();
} else if (cmd === 'serve') {
  const log = [];
  const { origin } = await startServer({ dir: opt('--dir'), port: Number(opt('--port', '8790')), user: opt('--user', 'user'), locale: opt('--locale', 'sr'), mocks: await loadMocks(opt('--mocks')), log });
  console.log(`serving ${opt('--dir')} on ${origin} (mock API, user ${opt('--user', 'user')}); Ctrl-C stops`);
  setInterval(() => { while (log.length) console.log(log.shift()); }, 1000);
} else {
  console.log(readFileSync(fileURLToPath(import.meta.url), 'utf8').split('\n').slice(1).filter((l, i, all) => all.slice(0, i + 1).every((x) => x.startsWith('//'))).map((l) => l.replace(/^\/\/ ?/, '')).join('\n'));
  process.exit(cmd ? 2 : 0);
}
