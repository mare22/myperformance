// Build the theme CSS: node scripts/build.mjs [--dev]  ->  dist/theme.css (+ dist/icons.svg)
import { writeFileSync, readFileSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { ROOT, buildCss, buildSprite, listSections } from './lib.mjs';

const minify = !process.argv.includes('--dev');
const out = join(ROOT, 'dist/theme.css');
const css = buildCss(out, { minify });
const htmls = listSections().map(n => readFileSync(join(ROOT, 'showcase/sections', `${n}.html`), 'utf8'));
mkdirSync(join(ROOT, 'dist'), { recursive: true });
writeFileSync(join(ROOT, 'dist/icons.svg'), buildSprite(htmls));
console.log(`dist/theme.css ${(css.length / 1024).toFixed(1)} kB${minify ? ' (minified)' : ''}; dist/icons.svg written`);
