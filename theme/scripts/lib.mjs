// Shared helpers for the theme scripts.
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, existsSync, readdirSync, mkdirSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

export const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
// the browser tooling is installed once, in web/
export const PLAYWRIGHT = resolve(ROOT, '../web/node_modules/playwright');
export const ECHARTS = join(ROOT, 'node_modules/echarts/dist/echarts.min.js');
const PHOSPHOR = join(ROOT, 'node_modules/@phosphor-icons/core/assets');

/** Compile src/theme.css with the Tailwind CLI into `outFile`. Throws on failure. */
export function buildCss(outFile, { minify = false } = {}) {
  mkdirSync(dirname(outFile), { recursive: true });
  const args = [join(ROOT, 'node_modules/@tailwindcss/cli/dist/index.mjs'),
    '-i', join(ROOT, 'src/theme.css'), '-o', outFile];
  if (minify) args.push('--minify');
  const r = spawnSync(process.execPath, args, { cwd: ROOT, stdio: ['ignore', 'pipe', 'pipe'], encoding: 'utf8' });
  if (r.status !== 0) throw new Error(`tailwind failed:\n${r.stderr || r.stdout}`);
  return readFileSync(outFile, 'utf8');
}

/** A fresh private temp dir under theme/.tmp - safe when several agents run at once. */
export function tempDir(prefix = 'run-') {
  mkdirSync(join(ROOT, '.tmp'), { recursive: true });
  return mkdtempSync(join(ROOT, '.tmp', prefix));
}

/** Replace relative font urls in compiled CSS with absolute file:// urls (for previews). */
export function absoluteFontUrls(css) {
  return css.replace(/url\((["']?)\.\.\/fonts\//g, (_, q) => `url(${q}file://${join(ROOT, 'fonts')}/`);
}

/** Inline the woff2 files as data: urls (for the single-file showcase). */
export function inlineFontUrls(css) {
  return css.replace(/url\((["']?)\.\.\/fonts\/([^"')]+)\1\)/g, (_, q, file) => {
    const b64 = readFileSync(join(ROOT, 'fonts', file)).toString('base64');
    return `url(data:font/woff2;base64,${b64})`;
  });
}

/**
 * Build a Phosphor SVG sprite containing every icon the given HTML strings
 * reference as href="#ph-<weight>-<name>" (weights: thin light regular bold fill duotone).
 */
export function buildSprite(htmls, extra = []) {
  const re = /#ph-(thin|light|regular|bold|fill|duotone)-([a-z0-9]+(?:-[a-z0-9]+)*)/g;
  const wanted = new Set(extra);
  for (const h of htmls) for (const m of h.matchAll(re)) wanted.add(`${m[1]}-${m[2]}`);
  const symbols = []; const missing = [];
  for (const key of [...wanted].sort()) {
    const i = key.indexOf('-'); const weight = key.slice(0, i); const name = key.slice(i + 1);
    const file = join(PHOSPHOR, weight, weight === 'regular' ? `${name}.svg` : `${name}-${weight}.svg`);
    if (!existsSync(file)) { missing.push(key); continue; }
    const svg = readFileSync(file, 'utf8');
    const inner = svg.replace(/^[\s\S]*?<svg[^>]*>/, '').replace(/<\/svg>\s*$/, '');
    symbols.push(`<symbol id="ph-${key}" viewBox="0 0 256 256">${inner}</symbol>`);
  }
  if (missing.length) console.warn(`[sprite] unknown Phosphor icons: ${missing.join(', ')}`);
  // 0x0 and absolutely positioned, not display:none: Safari/Firefox do not resolve
  // a gradient or filter defined inside a hidden SVG (duotone symbols may carry one).
  return `<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" style="position:absolute;overflow:hidden" aria-hidden="true" focusable="false">${symbols.join('')}</svg>`;
}

/** The brand sprite (#mp-mark, #mp-word-my, #mp-word-rest + gradient), once per page. */
export function brandSprite() {
  const file = join(ROOT, 'brand/sprite.svg');
  return existsSync(file) ? readFileSync(file, 'utf8').trim() : '';
}

/**
 * Fill every <span class="mp-muscleart" data-muscle="chest"></span> of a partial with its picture
 * from src/muscles.json, the data the app's MpMuscleArt draws ("none" = nothing lit).
 */
export function fillMuscleArt(html) {
  const art = JSON.parse(readFileSync(join(ROOT, 'src/muscles.json'), 'utf8'));
  return html.replace(/<span class="mp-muscleart"([^>]*) data-muscle="([^"]*)"><\/span>/g, (_, attrs, name) => {
    const tile = art[name];
    if (!tile) throw new Error(`[muscles] no picture of "${name}" in src/muscles.json`);
    const paths = ['body', 'hair', 'lit'].filter(k => tile[k]).map(k => `<path class="mp-muscleart__${k}" d="${tile[k]}"/>`).join('');
    return `<span class="mp-muscleart"${attrs} aria-hidden="true"><svg viewBox="${tile.box}" preserveAspectRatio="xMidYMid slice">${paths}</svg></span>`;
  });
}

/** Every file in src/charts/*.js, sorted, concatenated (classic scripts, no modules). */
export function chartScripts() {
  const dir = join(ROOT, 'src/charts');
  if (!existsSync(dir)) return '';
  return readdirSync(dir).filter(f => f.endsWith('.js')).sort()
    .map(f => `/* ${f} */\n${readFileSync(join(dir, f), 'utf8')}`).join('\n');
}

/** Render showcase/shell.html with the given slots. */
export function shell({ title = 'MyPerformance', head = '', body = '', scripts = '' }) {
  const tpl = readFileSync(join(ROOT, 'showcase/shell.html'), 'utf8');
  return tpl.replace('{{TITLE}}', title).replace('{{HEAD}}', head).replace('{{BODY}}', body).replace('{{SCRIPTS}}', scripts);
}

export function listSections() {
  const dir = join(ROOT, 'showcase/sections');
  return readdirSync(dir).filter(f => f.endsWith('.html')).map(f => f.replace(/\.html$/, '')).sort();
}
