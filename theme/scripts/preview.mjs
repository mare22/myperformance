// Preview one showcase partial:
//   node scripts/preview.mjs <name> [--out DIR] [--widths 390,1440] [--clip 0-1600] [--keep]
// Wraps showcase/sections/<name>.html in the shell with freshly compiled CSS,
// the Phosphor sprite and the chart scripts, renders it headless at 390 and
// 1440 px (full page, 2x) and writes .shots/<name>/390.png and 1440.png.
// Every run compiles into its own temp dir, so parallel runs never collide.
// --clip y0-y1 also writes <w>-clip.png of that vertical slice (full width), to
// inspect a tall phone page at readable size. It also prints elements wider
// than the viewport (horizontal overflow). --keep leaves the temp page on disk.
import { readFileSync, writeFileSync, mkdirSync, copyFileSync, rmSync } from 'node:fs';
import { join, basename } from 'node:path';
import { createRequire } from 'node:module';
import { ROOT, PLAYWRIGHT, ECHARTS, buildCss, tempDir, absoluteFontUrls, buildSprite, brandSprite, chartScripts, fillMuscleArt, shell } from './lib.mjs';

process.env.PLAYWRIGHT_BROWSERS_PATH = '0';
const args = process.argv.slice(2);
const name = basename(args.find(a => !a.startsWith('--')) || '', '.html');
if (!name) { console.error('usage: node scripts/preview.mjs <section-name> [--out DIR] [--widths 390,1440]'); process.exit(2); }
const opt = (k, d) => { const i = args.indexOf(k); return i >= 0 ? args[i + 1] : d; };
const outDir = opt('--out', join(ROOT, '.shots', name));
const widths = opt('--widths', '390,1440').split(',').map(Number);
const clip = opt('--clip', null)?.split('-').map(Number);

const partial = fillMuscleArt(readFileSync(join(ROOT, 'showcase/sections', `${name}.html`), 'utf8'));
const run = tempDir(`preview-${name}-`);
const css = absoluteFontUrls(buildCss(join(run, 'theme.css')));
writeFileSync(join(run, 'theme.css'), css);
copyFileSync(ECHARTS, join(run, 'echarts.min.js'));
writeFileSync(join(run, 'charts.js'), chartScripts());
const page = shell({
  title: `Preview - ${name}`,
  head: `<link rel="stylesheet" href="theme.css">`,
  // scripts go before the partial (as in the showcase), so a partial's own <script> may call MP.charts at once
  body: brandSprite() + buildSprite([partial]) + `\n<script src="echarts.min.js"></script>\n<script src="charts.js"></script>\n<main class="sc-page"><section class="sc-section" id="sec-${name}">\n${partial}\n</section></main>`,
  scripts: '',
});
const html = join(run, 'index.html');
writeFileSync(html, page);
mkdirSync(outDir, { recursive: true });

const { chromium } = createRequire(import.meta.url)(PLAYWRIGHT);
const browser = await chromium.launch();
try {
  for (const w of widths) {
    const ctx = await browser.newContext({ viewport: { width: w, height: w < 600 ? 844 : 900 }, deviceScaleFactor: 2,
      hasTouch: w < 600, isMobile: w < 600, reducedMotion: 'reduce', colorScheme: 'dark' });
    const pg = await ctx.newPage();
    const errors = [];
    pg.on('pageerror', e => errors.push(String(e)));
    pg.on('console', m => { if (m.type() === 'error') errors.push(m.text()); });
    await pg.goto(`file://${html}`);
    await pg.evaluate(() => document.fonts.ready);
    await pg.waitForTimeout(400);
    const overflow = await pg.evaluate((vw) => {
      const out = [];
      for (const el of document.querySelectorAll('body *')) {
        const r = el.getBoundingClientRect();
        if (r.width > 0 && (r.right > vw + 1 || r.left < -1)) {
          const id = el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '');
          out.push(`${id} (${Math.round(r.left)}..${Math.round(r.right)})`);
        }
        if (out.length >= 8) break;
      }
      return { items: out, scrollW: document.documentElement.scrollWidth, h: document.documentElement.scrollHeight };
    }, w);
    const file = join(outDir, `${w}.png`);
    await pg.screenshot({ path: file, fullPage: true });
    console.log(`${file}  (${w}x${overflow.h})`);
    if (clip) { const cf = join(outDir, `${w}-clip.png`); await pg.screenshot({ path: cf, fullPage: true, clip: { x: 0, y: clip[0], width: w, height: Math.min(clip[1], overflow.h) - clip[0] } }); console.log(`${cf}  (clip ${clip[0]}-${clip[1]})`); }
    if (overflow.scrollW > w) console.warn(`  OVERFLOW: page scrolls to ${overflow.scrollW}px; first offenders: ${overflow.items.join(' | ')}`);
    for (const e of errors) console.warn(`  JS: ${e}`);
    await ctx.close();
  }
} finally {
  await browser.close();
  if (!args.includes('--keep')) rmSync(run, { recursive: true, force: true });
  else console.log(`kept ${html}`);
}
