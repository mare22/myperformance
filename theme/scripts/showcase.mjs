// Build the single-file showcase: node scripts/showcase.mjs  ->  dist/showcase.html
//
// The output is a FRAGMENT for a host page (a private claude.ai artifact), not a
// full document: it starts with <title> and the viewport meta, carries its own
// <style> (the compiled Tailwind theme with the three fonts inlined as data:
// URIs) and <script>s, and never emits <!doctype>, <html>, <head> or <body>.
// Everything is inline except ECharts, which comes pinned from jsdelivr (the
// one external request the page makes). Sections come from showcase/manifest.json
// (groups -> sections); a missing partial is skipped with a warning. Scripts
// (ECharts, src/charts/*.js) are placed BEFORE the sections, so a partial's own
// <script> may call MP.charts directly whether the host parses the fragment
// synchronously or inserts it later.
import { readFileSync, writeFileSync, mkdirSync, existsSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { ROOT, buildCss, tempDir, inlineFontUrls, buildSprite, brandSprite, chartScripts, fillMuscleArt } from './lib.mjs';

const ECHARTS_CDN = 'https://cdn.jsdelivr.net/npm/echarts@6.1.0/dist/echarts.min.js';

const manifest = JSON.parse(readFileSync(join(ROOT, 'showcase/manifest.json'), 'utf8'));
const byFile = Object.fromEntries(manifest.sections.map(s => [s.file, s]));
const run = tempDir('showcase-');
const css = inlineFontUrls(buildCss(join(run, 'theme.css'), { minify: true }));

const sections = [];
const navGroups = [];
for (const g of manifest.groups) {
  const links = [];
  for (const file of g.sections) {
    const meta = byFile[file] || { file, title: file };
    const path = join(ROOT, 'showcase/sections', `${file}.html`);
    if (!existsSync(path)) { console.warn(`[showcase] missing section ${file}.html - skipped`); continue; }
    let html = readFileSync(path, 'utf8');
    // a partial's own brand sprite is dropped (brandSprite() is inlined once)
    html = html.replace(/<!-- brand-sprite -->[\s\S]*?<!-- \/brand-sprite -->\n?/g, '');
    sections.push(`<section id="sec-${file}" class="sc-section" data-group="${g.id}">\n${fillMuscleArt(html)}\n</section>`);
    links.push(`<a href="#sec-${file}">${meta.title}</a>`);
  }
  if (links.length) navGroups.push(`<span class="sc-nav__group"><span class="sc-nav__group-name">${g.title}</span>${links.join('')}</span>`);
}

const nav = `<nav class="sc-nav" aria-label="Sections">
  <a class="sc-nav__brand mp-logo" data-variant="mark" data-size="sm" href="#sec-hero" aria-label="MyPerformance - to the top"><svg class="mp-logo__mark" aria-hidden="true"><use href="#mp-mark"/></svg></a>
  <div class="sc-nav__list">${navGroups.join('')}</div>
</nav>`;

const navScript = `<script>
(function () {
  var links = Array.prototype.slice.call(document.querySelectorAll('.sc-nav a[href^="#sec-"]'));
  if (!links.length || !('IntersectionObserver' in window)) return;
  var byId = {}; links.forEach(function (a) { byId[a.getAttribute('href').slice(1)] = a; });
  var current = null;
  function set(id) {
    if (current === id) return; current = id;
    links.forEach(function (a) { a.removeAttribute('aria-current'); });
    var a = byId[id]; if (!a) return;
    a.setAttribute('aria-current', 'true');
    var list = a.closest('.sc-nav__list'); if (list) { var r = a.getBoundingClientRect(), lr = list.getBoundingClientRect(); if (r.left < lr.left || r.right > lr.right) list.scrollTo({ left: a.offsetLeft - lr.width / 2 + r.width / 2, behavior: 'smooth' }); }
  }
  var io = new IntersectionObserver(function (es) {
    es.forEach(function (e) { if (e.isIntersecting) set(e.target.id); });
  }, { rootMargin: '-40% 0px -55% 0px', threshold: 0 });
  document.querySelectorAll('.sc-section[id]').forEach(function (s) { io.observe(s); });
  // a desktop frame whose content is centred (login) opens scrolled to its middle on a narrow viewport
  document.querySelectorAll('.sc-desktop[data-center]').forEach(function (el) { el.scrollLeft = Math.max(0, (el.scrollWidth - el.clientWidth) / 2); });
})();
</script>`;

const head = `<title>${manifest.title || 'MyPerformance Theme'}</title>
<meta name="claude:viewport-fit-sides" content="cover">
<style>${css}</style>`;
const body = [
  brandSprite(),
  buildSprite(sections),
  `<script src="${ECHARTS_CDN}"></script>`,
  `<script>${chartScripts()}</script>`,
  `<div class="sc-page">`,
  nav,
  `<main>${sections.join('\n')}</main>`,
  `</div>`,
  navScript,
].join('\n');
const html = `${head}\n${body}\n`;
mkdirSync(join(ROOT, 'dist'), { recursive: true });
writeFileSync(join(ROOT, 'dist/showcase.html'), html);
rmSync(run, { recursive: true, force: true });
console.log(`dist/showcase.html ${(html.length / 1024 / 1024).toFixed(2)} MB, ${sections.length} sections`);
