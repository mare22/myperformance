// Screenshot the assembled showcase: node scripts/shoot.mjs [--widths 390,1440] [--sections]
// Wraps dist/showcase.html the way the host does (a bare document around the
// fragment), renders it headless at each width (full page, 2x), logs EVERY
// network request the page makes, reports horizontal overflow and JS errors,
// and with --sections also writes one PNG per section (.shots/showcase/<w>-<id>.png).
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { createRequire } from 'node:module';
import { ROOT, PLAYWRIGHT, tempDir } from './lib.mjs';

process.env.PLAYWRIGHT_BROWSERS_PATH = '0';
const args = process.argv.slice(2);
const opt = (k, d) => { const i = args.indexOf(k); return i >= 0 ? args[i + 1] : d; };
const widths = opt('--widths', '390,1440').split(',').map(Number);
const perSection = args.includes('--sections');
const only = opt('--only', null);
const outDir = join(ROOT, '.shots/showcase');
mkdirSync(outDir, { recursive: true });

const fragment = readFileSync(join(ROOT, 'dist/showcase.html'), 'utf8');
const run = tempDir('shoot-');
const doc = `<!doctype html><html lang="sr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"></head><body>${fragment}</body></html>`;
const file = join(run, 'index.html');
writeFileSync(file, doc);

const { chromium } = createRequire(import.meta.url)(PLAYWRIGHT);
const browser = await chromium.launch();
let bad = 0;
try {
  for (const w of widths) {
    const ctx = await browser.newContext({ viewport: { width: w, height: w < 600 ? 844 : 900 }, deviceScaleFactor: 2,
      hasTouch: w < 600, isMobile: w < 600, reducedMotion: 'reduce', colorScheme: 'light' /* the page must stay dark on a light OS */ });
    const pg = await ctx.newPage();
    const errors = [], requests = [];
    pg.on('pageerror', e => errors.push(String(e)));
    pg.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
    pg.on('request', r => { const u = r.url(); if (!u.startsWith('file://') && !u.startsWith('data:')) requests.push(u); });
    await pg.goto(`file://${file}`);
    await pg.evaluate(() => document.fonts.ready);
    await pg.waitForTimeout(1500);
    const info = await pg.evaluate((vw) => {
      const out = [];
      for (const el of document.querySelectorAll('body *')) {
        const r = el.getBoundingClientRect();
        if (r.width > 0 && (r.right > vw + 1 || r.left < -1) && !el.closest('.sc-desktop')) {
          const id = el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '');
          out.push(`${id} (${Math.round(r.left)}..${Math.round(r.right)})`);
        }
        if (out.length >= 10) break;
      }
      const sections = [...document.querySelectorAll('.sc-section[id]')].map(s => { const r = s.getBoundingClientRect(); return { id: s.id.replace(/^sec-/, ''), y: Math.round(r.top + window.scrollY), h: Math.round(r.height) }; });
      const canvases = [...document.querySelectorAll('.mp-chart__canvas')].map(c => ({ id: (c.closest('.mp-chart') || {}).id || '?', drawn: !!c.querySelector('canvas'), empty: !!(c.closest('.mp-chart') || {}).dataset?.state }));
      const bg = getComputedStyle(document.body).backgroundColor;
      return { items: out, scrollW: document.documentElement.scrollWidth, h: document.documentElement.scrollHeight, sections, canvases, bg };
    }, w);
    console.log(`${w}px: page ${w}x${info.h}, body bg ${info.bg}`);
    // the demo opens at the top: nothing may steal focus or scroll the page on load (autofocus, hash, script)
    const landing = await pg.evaluate(() => ({ y: window.scrollY, focus: document.activeElement && document.activeElement !== document.body ? document.activeElement.tagName.toLowerCase() + '.' + (document.activeElement.className || '') : null }));
    if (landing.y !== 0 || landing.focus) { bad++; console.warn(`  LANDING: scrollY ${landing.y}px, focus ${landing.focus || 'none'} - the page must open on the hero with nothing focused`); }
    // the first viewport (sticky nav + hero top) and the nav after a scroll into the templates
    await pg.screenshot({ path: join(outDir, `${w}-top.png`) });
    await pg.evaluate(() => { const s = document.getElementById('sec-tpl-danas'); if (s) window.scrollTo(0, s.getBoundingClientRect().top + window.scrollY + 40); });
    await pg.waitForTimeout(600);
    await pg.screenshot({ path: join(outDir, `${w}-nav.png`), clip: { x: 0, y: 0, width: w, height: 120 } });
    await pg.evaluate(() => window.scrollTo(0, 0));
    // Chromium cannot capture more than ~16k device px in one image: sections are cut into slices
    const MAX = 7000;
    if (perSection) for (const s of info.sections) {
      if (only && s.id !== only) continue;
      // measure again right before the capture (chart resize observers can move things after the first pass)
      const box = await pg.evaluate((id) => { const r = document.getElementById('sec-' + id).getBoundingClientRect(); return { y: Math.round(r.top + window.scrollY), h: Math.round(r.height) }; }, s.id);
      const slices = Math.max(1, Math.ceil(box.h / MAX));
      for (let i = 0; i < slices; i++) {
        const y = box.y + i * MAX, h = Math.min(MAX, box.h - i * MAX);
        const f = join(outDir, `${w}-${s.id}${slices > 1 ? '-' + (i + 1) : ''}.png`);
        await pg.screenshot({ path: f, fullPage: true, clip: { x: 0, y, width: w, height: Math.max(10, h) } });
        console.log(`  ${f} (${h}px)`);
      }
    }
    const blank = info.canvases.filter(c => !c.drawn && !c.empty);
    if (blank.length) { bad++; console.warn(`  BLANK CHARTS (${blank.length}): ${blank.map(c => c.id).join(', ')}`); }
    if (info.scrollW > w) { bad++; console.warn(`  OVERFLOW: page scrolls to ${info.scrollW}px; offenders: ${info.items.join(' | ')}`); }
    for (const e of errors) { bad++; console.warn(`  JS: ${e}`); }
    const hosts = [...new Set(requests)];
    console.log(`  external requests (${hosts.length}): ${hosts.join(', ') || 'none'}`);
    await ctx.close();
  }
} finally { await browser.close(); }
process.exitCode = bad ? 1 : 0;
