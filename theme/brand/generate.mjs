// MyPerformance brand generator.
//
//   cd theme && node brand/generate.mjs [--no-png]
//
// Everything in brand/ except this file and geometry.mjs is generated:
// the mark comes from parametric geometry (geometry.mjs), the wordmark from the
// real Space Grotesk variable font (fonts/, instance wght 700) outlined with
// fontkit, and the PNGs are rendered with the project's headless Chromium.
// Colour literals live only here and in the SVG files it writes: the accent
// scale (#C8F135 / #DBFF6B / #9BC21A), the canvas (#0A0C10) and text-1 (#F3F5F8).
import { writeFileSync, mkdirSync, readFileSync, existsSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';
import * as fontkit from 'fontkit';
import { polylineStroke, r1 } from './geometry.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = join(HERE, '..');
const PLAYWRIGHT = join(ROOT, '../web/node_modules/playwright');
process.env.PLAYWRIGHT_BROWSERS_PATH = '0';
const NO_PNG = process.argv.includes('--no-png');

/* ---- palette (the only literals; they mirror tokens.css) ---------------- */
const LIME = '#C8F135', LIME_BRIGHT = '#DBFF6B', LIME_DEEP = '#9BC21A';
const CANVAS = '#0A0C10', TEXT = '#F3F5F8';

/* ======================================================================
   1. THE MARK - "the stride": one stroke, two strides, the second higher.
   A polyline M whose stroke grows from a hairline at the tail (what is
   behind you) to full width at the head (now), with sharp mitred peaks.
   It reads as a path, an elevation profile, a pulse and the M of "My…".
   ====================================================================== */
const STRIDE = {
  points: [[-96, 76], [-48, -56], [0, 38], [50, -86], [100, 64]],
  widths: [12, 20, 29, 39, 48],
};

/** Mark path data fitted into a 256 box with the given padding (centred on its bbox). */
function markPath(box = 256, pad = 24) {
  const raw = polylineStroke(STRIDE.points, STRIDE.widths);
  // bounding box: the outline's M/L vertices + the cap radii
  const xs = [], ys = [];
  // tokens: M x y, L x y ..., A r r 0 0 1 x y - walk the string
  const re = /([MLA])([^MLAZ]+)/g; let m;
  while ((m = re.exec(raw))) {
    const v = m[2].trim().split(/\s+/).map(Number);
    if (m[1] === 'A') { xs.push(v[5] - v[0], v[5] + v[0]); ys.push(v[6] - v[0], v[6] + v[0]); }
    else { xs.push(v[0]); ys.push(v[1]); }
  }
  const minX = Math.min(...xs), maxX = Math.max(...xs), minY = Math.min(...ys), maxY = Math.max(...ys);
  const w = maxX - minX, h = maxY - minY;
  const s = (box - 2 * pad) / Math.max(w, h);
  const ox = (box - w * s) / 2 - minX * s, oy = (box - h * s) / 2 - minY * s;
  const points = STRIDE.points.map(([x, y]) => [x * s + ox, y * s + oy]);
  const widths = STRIDE.widths.map(v => v * s);
  return { d: polylineStroke(points, widths), points, widths, scale: s };
}

/* ======================================================================
   2. THE WORDMARK - Space Grotesk 700 outlines, tight tracking.
   ====================================================================== */
function wordmark(text = 'MyPerformance', tracking = -0.028) {
  const font = fontkit.openSync(join(ROOT, 'fonts/space-grotesk-latin-wght-normal.woff2')).getVariation({ wght: 700 });
  const upm = font.unitsPerEm;                      // 1000
  const run = font.layout(text);                    // kerning applied
  const track = tracking * upm;
  const capHeight = font.capHeight || 700;          // 700 for Space Grotesk
  const ascent = Math.max(...run.glyphs.map(g => g.bbox.maxY));
  const descent = Math.min(...run.glyphs.map(g => g.bbox.minY));
  // The viewBox starts at 0 0 (10 units of padding), so a <use> of the symbol
  // - whose viewport sits at the origin - shows the whole word. The baseline
  // is therefore at y = ascent + 10 in path coordinates, not at 0.
  const pad = 10, baseline = ascent + pad;
  let x = 0; const glyphs = [];
  run.glyphs.forEach((g, i) => {
    const pos = run.positions[i];
    const gx = x + pos.xOffset, gy = pos.yOffset;
    glyphs.push({ char: text[i], d: g.path.translate(gx, gy).scale(1, -1).translate(pad, baseline).toSVG(), adv: pos.xAdvance });
    x += pos.xAdvance + track;
  });
  const width = x - track;
  const vb = { x: 0, y: 0, w: width + 2 * pad, h: baseline - descent + pad };
  // round path numbers to 1 decimal to keep the file small
  const clean = (d) => d.replace(/-?\d+\.\d+/g, (n) => String(r1(Number(n))));
  const my = glyphs.slice(0, 2).map(g => clean(g.d)).join('');
  const rest = glyphs.slice(2).map(g => clean(g.d)).join('');
  return { vb, my, rest, capHeight, baseline, width, upm };
}

/* ======================================================================
   3. FILES
   ====================================================================== */
const GRAD_ID = 'mp-mark-glow';
const gradient = (id = GRAD_ID) =>
  `<linearGradient id="${id}" x1="0" y1="1" x2="1" y2="0"><stop offset="0" stop-color="${LIME_DEEP}"/><stop offset=".55" stop-color="${LIME}"/><stop offset="1" stop-color="${LIME_BRIGHT}"/></linearGradient>`;
const svgOpen = (vb, extra = '') => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${vb}"${extra}>`;
const write = (name, content) => { writeFileSync(join(HERE, name), content.trim() + '\n'); console.log(`brand/${name}`); };

const mark = markPath(256, 22);
const word = wordmark();
const wvb = `${r1(word.vb.x)} ${r1(word.vb.y)} ${r1(word.vb.w)} ${r1(word.vb.h)}`;

// -- mark, colour (one gradient) and mono (currentColor)
write('logo.svg', `${svgOpen('0 0 256 256', ' role="img" aria-label="MyPerformance"')}<title>MyPerformance</title><defs>${gradient()}</defs><path fill="url(#${GRAD_ID})" d="${mark.d}"/></svg>`);
write('logo-mono.svg', `${svgOpen('0 0 256 256', ' role="img" aria-label="MyPerformance"')}<title>MyPerformance</title><path fill="currentColor" d="${mark.d}"/></svg>`);

// -- wordmark, currentColor (both halves) - colour the "My" half through the lockups or CSS
write('wordmark.svg', `${svgOpen(wvb, ' role="img" aria-label="MyPerformance"')}<title>MyPerformance</title><g fill="currentColor"><path d="${word.my}"/><path d="${word.rest}"/></g></svg>`);

// -- lockups: mark + wordmark. Cap height of the word = 0.56 of the mark box.
function lockup({ stacked = false, mono = false }) {
  const markBox = 256;
  const capPx = markBox * 0.56;                           // cap height in mark units
  const ws = capPx / word.capHeight;                      // word scale (font units -> mark units)
  const wW = word.vb.w * ws, wH = word.vb.h * ws;
  const gap = stacked ? markBox * 0.18 : markBox * 0.22;
  let W, H, markX, markY, wordX, wordY;             // wordX/Y: top-left of the word box
  if (stacked) {
    W = Math.max(markBox, wW); H = markBox + gap + wH;
    markX = (W - markBox) / 2; markY = 0; wordX = (W - wW) / 2; wordY = markBox + gap;
  } else {
    W = markBox + gap + wW; H = markBox;
    markX = 0; markY = 0; wordX = markBox + gap;
    // centre the cap height on the mark's centre, nudged down 2 % so the caps
    // sit on the mark's optical centre (its mass is in the lower half)
    const baselineY = markBox / 2 + capPx / 2 + markBox * 0.02;
    wordY = baselineY - word.baseline * ws;
  }
  const markFill = mono ? 'currentColor' : `url(#${GRAD_ID})`;
  const myFill = mono ? 'currentColor' : LIME, restFill = mono ? 'currentColor' : TEXT;
  const wordG = `<g transform="translate(${r1(wordX)} ${r1(wordY)}) scale(${r1(ws * 1000) / 1000})"><path fill="${myFill}" d="${word.my}"/><path fill="${restFill}" d="${word.rest}"/></g>`;
  const markG = `<g transform="translate(${r1(markX)} ${r1(markY)})"><path fill="${markFill}" d="${mark.d}"/></g>`;
  return `${svgOpen(`0 0 ${r1(W)} ${r1(H)}`, ' role="img" aria-label="MyPerformance"')}<title>MyPerformance</title>${mono ? '' : `<defs>${gradient()}</defs>`}${markG}${wordG}</svg>`;
}
write('lockup-horizontal.svg', lockup({}));
write('lockup-horizontal-mono.svg', lockup({ mono: true }));
write('lockup-stacked.svg', lockup({ stacked: true }));
write('lockup-stacked-mono.svg', lockup({ stacked: true, mono: true }));

// -- app icon (1024): canvas, soft accent glow behind the head, mark at 60 %
function appIcon({ size = 1024, markShare = 0.6, rounded = 0, glow = true, maskable = false }) {
  const m = size * markShare, off = (size - m) / 2;
  const bg = rounded
    ? `<rect width="${size}" height="${size}" rx="${rounded}" fill="${CANVAS}"/>`
    : `<rect width="${size}" height="${size}" fill="${CANVAS}"/>`;
  const glowG = glow
    ? `<radialGradient id="mp-icon-glow" cx="0.68" cy="0.42" r="0.5"><stop offset="0" stop-color="${LIME}" stop-opacity=".32"/><stop offset=".55" stop-color="${LIME}" stop-opacity=".08"/><stop offset="1" stop-color="${LIME}" stop-opacity="0"/></radialGradient>`
    : '';
  const glowRect = glow ? `<rect width="${size}" height="${size}" ${rounded ? `rx="${rounded}" ` : ''}fill="url(#mp-icon-glow)"/>` : '';
  const safe = maskable ? `<!-- maskable: the mark stays inside the central 80 % safe zone -->` : '';
  return `${svgOpen(`0 0 ${size} ${size}`)}<defs>${gradient()}${glowG}</defs>${bg}${glowRect}${safe}<g transform="translate(${r1(off)} ${r1(off)}) scale(${r1(m / 256 * 1000) / 1000})"><path fill="url(#${GRAD_ID})" d="${mark.d}"/></g></svg>`;
}
write('app-icon.svg', appIcon({}));
write('app-icon-maskable.svg', appIcon({ markShare: 0.5, maskable: true }));
write('favicon.svg', appIcon({ size: 64, markShare: 0.78, rounded: 14, glow: false }));

// -- sprite: symbols for inline use (.mp-logo). Paths carry no fill: the
//    <use> element's CSS fill / color inherit into them.
// The sprite is 0 x 0 and absolutely positioned, never display:none: Safari and
// Firefox do not resolve a gradient defined inside a display:none SVG.
const sprite = `<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" style="position:absolute;overflow:hidden" aria-hidden="true" focusable="false"><defs>${gradient()}</defs>` +
  `<symbol id="mp-mark" viewBox="0 0 256 256"><path d="${mark.d}"/></symbol>` +
  `<symbol id="mp-word-my" viewBox="${wvb}"><path d="${word.my}"/></symbol>` +
  `<symbol id="mp-word-rest" viewBox="${wvb}"><path d="${word.rest}"/></symbol>` +
  `</svg>`;
write('sprite.svg', sprite);
// geometry the CSS needs
const meta = { wordViewBox: wvb, wordAspect: r1(word.vb.w / word.vb.h * 1000) / 1000, capRatio: r1(word.capHeight / word.vb.h * 1000) / 1000, capOffset: r1(word.baseline / word.vb.h * 1000) / 1000, markViewBox: '0 0 256 256' };
write('meta.json', JSON.stringify(meta, null, 2));

// -- inject the sprite into the showcase partials between the markers
for (const part of ['hero', 'brand']) {
  const file = join(ROOT, 'showcase/sections', `${part}.html`);
  if (!existsSync(file)) continue;
  const html = readFileSync(file, 'utf8');
  const re = /<!-- brand-sprite -->[\s\S]*?<!-- \/brand-sprite -->/;
  if (re.test(html)) { writeFileSync(file, html.replace(re, `<!-- brand-sprite -->\n${sprite}\n<!-- /brand-sprite -->`)); console.log(`showcase/sections/${part}.html: sprite updated`); }
}

/* ======================================================================
   4. PNG renders (Playwright): app icons, favicons, and the eye test.
   ====================================================================== */
if (!NO_PNG) {
  const { chromium } = createRequire(import.meta.url)(PLAYWRIGHT);
  const browser = await chromium.launch();
  const page = await browser.newPage({ deviceScaleFactor: 1 });
  const renders = join(HERE, 'renders'); mkdirSync(renders, { recursive: true });
  const shoot = async (svgFile, size, out, { transparent = false } = {}) => {
    const svg = readFileSync(join(HERE, svgFile), 'utf8');
    await page.setViewportSize({ width: size, height: size });
    await page.setContent(`<!doctype html><html><body style="margin:0;background:${transparent ? 'transparent' : CANVAS}"><div style="width:${size}px;height:${size}px">${svg.replace('<svg ', `<svg width="${size}" height="${size}" `)}</div></body></html>`);
    await page.screenshot({ path: out, omitBackground: transparent, clip: { x: 0, y: 0, width: size, height: size } });
    console.log(out.replace(ROOT + '/', ''));
  };
  await shoot('app-icon.svg', 512, join(HERE, 'app-icon-512.png'));
  await shoot('app-icon.svg', 192, join(HERE, 'app-icon-192.png'));
  await shoot('app-icon.svg', 180, join(HERE, 'app-icon-180.png'));
  await shoot('app-icon-maskable.svg', 512, join(HERE, 'app-icon-maskable-512.png'));
  await shoot('favicon.svg', 32, join(HERE, 'favicon-32.png'), { transparent: true });
  await shoot('favicon.svg', 16, join(HERE, 'favicon-16.png'), { transparent: true });
  for (const s of [16, 32, 180, 512]) await shoot('logo.svg', s, join(renders, `mark-${s}.png`));
  // contact sheet for the eye: mark at every size, lockups, icons, mono on lime
  const sheet = (n) => readFileSync(join(HERE, n), 'utf8');
  const row = (label, inner) => `<div style="display:flex;align-items:center;gap:28px;margin:22px 0"><span style="width:150px;font:12px monospace;color:#7E8796">${label}</span>${inner}</div>`;
  const sized = (svg, w, h = w, extra = '') => `<div style="width:${w}px;height:${h}px;${extra}">${svg.replace('<svg ', `<svg width="${w}" height="${h}" `)}</div>`;
  const html = `<!doctype html><body style="margin:0;background:${CANVAS};padding:28px;font-family:system-ui">` +
    row('mark 16 24 32 48 64 128 256', [16, 24, 32, 48, 64, 128, 256].map(s => sized(sheet('logo.svg'), s)).join('')) +
    row('mono white / mono lime / on lime', sized(sheet('logo-mono.svg'), 96, 96, `color:${TEXT}`) + sized(sheet('logo-mono.svg'), 96, 96, `color:${LIME}`) + sized(sheet('logo-mono.svg'), 96, 96, `color:${CANVAS};background:${LIME};border-radius:22px;padding:8px;box-sizing:border-box`)) +
    row('horizontal 32 / 48 / 96', sized(sheet('lockup-horizontal.svg'), 32 * 4.6, 32) + sized(sheet('lockup-horizontal.svg'), 48 * 4.6, 48) + sized(sheet('lockup-horizontal.svg'), 96 * 4.6, 96)) +
    row('horizontal mono', sized(sheet('lockup-horizontal-mono.svg'), 48 * 4.6, 48, `color:${TEXT}`) + sized(sheet('lockup-horizontal-mono.svg'), 48 * 4.6, 48, `color:${LIME}`)) +
    row('stacked', sized(sheet('lockup-stacked.svg'), 200, 200) + sized(sheet('lockup-stacked-mono.svg'), 160, 160, `color:${TEXT}`)) +
    row('app icon 180 / 64 / maskable / favicon 32 16', sized(sheet('app-icon.svg'), 180, 180, 'border-radius:40px;overflow:hidden') + sized(sheet('app-icon.svg'), 64, 64, 'border-radius:14px;overflow:hidden') + sized(sheet('app-icon-maskable.svg'), 180, 180, 'border-radius:90px;overflow:hidden') + sized(sheet('favicon.svg'), 32) + sized(sheet('favicon.svg'), 16) + `<div style="background:#fff;padding:10px;border-radius:8px;display:flex;gap:10px">${sized(sheet('favicon.svg'), 16)}${sized(sheet('favicon.svg'), 32)}</div>`) +
    `</body>`;
  await page.setViewportSize({ width: 1200, height: 900 });
  await page.setContent(html);
  await page.screenshot({ path: join(renders, 'sheet.png'), fullPage: true });
  console.log('brand/renders/sheet.png');
  await browser.close();
}
