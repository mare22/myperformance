// Contrast report for the dark tokens: node scripts/contrast.mjs
// Text tiers and every metric/zone/macro colour against the three surfaces.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { ROOT } from './lib.mjs';

const css = readFileSync(join(ROOT, 'src/tokens.css'), 'utf8').split(':root[data-mp-theme="light"]')[0];
const vars = {};
for (const m of css.matchAll(/--([a-z0-9-]+):\s*(#[0-9a-fA-F]{6})\s*;/g)) vars[m[1]] ??= m[2];
const alias = {};
for (const m of css.matchAll(/--([a-z0-9-]+):\s*var\(--([a-z0-9-]+)\)\s*;/g)) alias[m[1]] ??= m[2];
const hex = (n) => vars[n] ?? (alias[n] ? hex(alias[n]) : undefined);

const lum = (h) => { const c = [1, 3, 5].map(i => parseInt(h.slice(i, i + 2), 16) / 255).map(v => v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

const surfaces = ['surface-0', 'surface-1', 'surface-2'];
const rows = ['text-1', 'text-2', 'text-3', 'text-disabled', 'accent', 'better', 'worse', 'status-watch', 'coach',
  ...Object.keys(vars).filter(k => /^(metric|macro|zone|sport)-/.test(k))];
const pad = (s, n) => String(s).padEnd(n);
console.log(pad('token', 20) + surfaces.map(s => pad(s, 12)).join('') + 'on-colour text');
for (const r of rows) {
  const h = hex(r); if (!h) continue;
  const cells = surfaces.map(s => { const v = ratio(h, hex(s)); return pad(v.toFixed(1) + (v >= 4.5 ? ' AA' : v >= 3 ? ' ui' : ' --'), 12); });
  console.log(pad(r, 20) + cells.join('') + ratio(h, hex('surface-0')).toFixed(1));
}
console.log('\nAA = 4.5:1 body text; ui = 3:1 large text, icons, chart marks; -- = decorative only');
