#!/usr/bin/env node
// Fails when the two catalogues drift apart or the chart presets have a word no catalogue holds:
//  - src/i18n/sr.json and en.json must have the same keys (UI strings in both languages);
//  - every built-in word of the theme's chart presets (MP.charts.labelKeys(), theme/src/charts/
//    theme.js) must be a `charts.<key>` message in both, or an English chart would print Serbian.
//   node scripts/check-i18n.mjs        (npm run lint:i18n; part of npm run build)
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const WEB = resolve(fileURLToPath(new URL('..', import.meta.url)));
const read = (name) => JSON.parse(readFileSync(resolve(WEB, 'src/i18n', `${name}.json`), 'utf8'));
const flat = (node, prefix = '', out = new Set()) => {
  for (const [k, v] of Object.entries(node)) {
    const key = prefix ? `${prefix}.${k}` : k;
    if (v && typeof v === 'object') flat(v, key, out);
    else out.add(key);
  }
  return out;
};
const sr = flat(read('sr'));
const en = flat(read('en'));

// the theme's chart words: run theme.js in a sandbox with just enough of a window to define them
const window = { matchMedia: () => ({ matches: false }) };
vm.runInNewContext(readFileSync(resolve(WEB, '../theme/src/charts/theme.js'), 'utf8'), { window, document: {} });
const words = window.MP.charts.labelKeys().map((k) => `charts.${k}`);

const problems = [
  ...[...sr].filter((k) => !en.has(k)).map((k) => `${k}: in sr.json, missing in en.json`),
  ...[...en].filter((k) => !sr.has(k)).map((k) => `${k}: in en.json, missing in sr.json`),
  ...words.filter((k) => !sr.has(k) || !en.has(k)).map((k) => `${k}: a chart preset word with no message (theme/src/charts/theme.js WORDS)`),
];
if (problems.length) {
  console.error(`i18n catalogues:\n  ${problems.join('\n  ')}`);
  process.exit(1);
}
console.log(`i18n: ok (${sr.size} keys in sr and en, ${words.length} chart words)`);
