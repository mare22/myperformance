#!/usr/bin/env node
// Fails when a colour literal appears outside theme/src/tokens.css (every colour is a token;
// the app and the theme components only say var(--token) or data-tone).
// Scans web/ (src, build, scripts, index.html, vite.config.ts) and theme/src/**/*.css.
// Caught: #rgb #rgba #rrggbb #rrggbbaa, rgb()/rgba()/hsl()/hsla()/hwb()/lab()/lch()/oklab()/oklch()
// with a literal number inside, and named colours in CSS colour properties.
//   node scripts/check-colors.mjs        (npm run lint:colors; part of npm run build)
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { extname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const WEB = resolve(fileURLToPath(new URL('..', import.meta.url)));
const REPO = resolve(WEB, '..');
const ALLOWED = new Set([resolve(REPO, 'theme/src/tokens.css')]);
const EXT = new Set(['.vue', '.ts', '.js', '.mjs', '.css', '.html']);

const HEX = /(?<![\w&#/])#(?:[0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{3,4})(?![\w-])/g;
const FUNC = /\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch)\(\s*[-\d.]/g;
const NAMED = /(?:^|[;{\s])(?:color|background(?:-color)?|border(?:-[a-z]+)?-color|fill|stroke|outline-color|caret-color)\s*:\s*(?:red|green|blue|white|black|gray|grey|orange|yellow|purple|pink|lime|navy|teal)\b/g;

function walk(dir, out = []) {
  for (const name of readdirSync(dir)) {
    if (name === 'node_modules' || name === 'dist' || name.startsWith('.')) continue;
    const path = join(dir, name);
    if (statSync(path).isDirectory()) walk(path, out);
    else if (EXT.has(extname(name))) out.push(path);
  }
  return out;
}

const files = [
  ...walk(join(WEB, 'src')),
  ...walk(join(WEB, 'build')),
  ...walk(join(WEB, 'scripts')),
  join(WEB, 'index.html'),
  join(WEB, 'vite.config.ts'),
  ...walk(join(REPO, 'theme/src')).filter((f) => f.endsWith('.css')),
].filter((f) => !ALLOWED.has(resolve(f)) && !f.endsWith('check-colors.mjs'));

const problems = [];
for (const file of files) {
  const lines = readFileSync(file, 'utf8').split('\n');
  lines.forEach((line, i) => {
    // a Vue slot shorthand (<template #add>) is not a colour
    const code = line.replace(/<template\s+#[\w-]+/g, '').replace(/v-slot:[\w-]+/g, '');
    for (const re of [HEX, FUNC, NAMED]) {
      re.lastIndex = 0;
      for (const m of code.matchAll(re)) problems.push(`${relative(REPO, file)}:${i + 1}: ${m[0].trim()}`);
    }
  });
}

if (problems.length) {
  console.error(`Colour literals outside theme/src/tokens.css (use a token or data-tone):\n  ${problems.join('\n  ')}`);
  process.exit(1);
}
console.log(`colours: ok (${files.length} files, every colour comes from theme/src/tokens.css)`);
