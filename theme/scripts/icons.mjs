// Phosphor sprite tools:
//   node scripts/icons.mjs                 -> dist/icons.svg from every showcase section
//   node scripts/icons.mjs find heart      -> list Phosphor icon names containing "heart"
import { writeFileSync, readFileSync, mkdirSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { ROOT, buildSprite, listSections } from './lib.mjs';

const [cmd, q] = process.argv.slice(2);
if (cmd === 'find') {
  const names = readdirSync(join(ROOT, 'node_modules/@phosphor-icons/core/assets/regular'))
    .map(f => f.replace(/\.svg$/, '')).filter(n => n.includes(q || ''));
  console.log(names.join('\n'));
} else {
  const htmls = listSections().map(n => readFileSync(join(ROOT, 'showcase/sections', `${n}.html`), 'utf8'));
  mkdirSync(join(ROOT, 'dist'), { recursive: true });
  const sprite = buildSprite(htmls);
  writeFileSync(join(ROOT, 'dist/icons.svg'), sprite);
  console.log(`dist/icons.svg: ${(sprite.match(/<symbol/g) || []).length} symbols`);
}
