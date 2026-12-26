// The names the app uses and nothing else checks, node's own test runner:
//   node --test scripts/test-names.mjs      (from web/)
// `t()` takes any string and a class is only text, so a message or a class that was renamed in one
// place only passes the typecheck, both linters and the build: the screen prints the key, `te()`
// quietly takes its fallback, and the markup stands there without a look.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync, readdirSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const WEB = resolve(fileURLToPath(new URL('..', import.meta.url)))
const read = (dir, ending) =>
  readdirSync(resolve(WEB, dir), { recursive: true })
    .filter((name) => ending.test(name))
    .map((name) => ({ name: `${dir}/${name}`, text: readFileSync(resolve(WEB, dir, name), 'utf8') }))
const code = read('src', /\.(ts|vue)$/)
const styles = read('../theme/src', /\.css$/).map((f) => ({ ...f, text: f.text.replace(/\/\*[\s\S]*?\*\//g, '') }))
const messages = JSON.parse(readFileSync(resolve(WEB, 'src/i18n/en.json'), 'utf8')) // sr.json has the same keys (lint:i18n)
const at = (key) => key.split('.').reduce((node, part) => node?.[part], messages)

/** Every match of `pattern` in `files` that `wrong` refuses, as "file: match", and how many there were. */
function look(files, pattern, wrong) {
  let seen = 0
  const problems = new Set()
  for (const { name, text } of files) {
    for (const [, found] of text.matchAll(pattern)) {
      seen++
      if (wrong(found)) problems.add(`${name}: ${found}`)
    }
  }
  return { seen, problems: [...problems] }
}

test('every message a screen asks for is in the catalogues', () => {
  // t('a.b.c'), te('a.b.c'), keypath="a.b.c"; a name that ends in a dot is the first half of one put together with +
  const { seen, problems } = look(code, /(?:(?<![\w.])\$?te?\(\s*'|\skeypath=")([^'"]+)['"]/g, (key) => typeof at(key.replace(/\.$/, '')) !== (key.endsWith('.') ? 'object' : 'string'))
  assert.deepEqual(problems, [])
  assert.ok(seen > 3000, `only ${seen} found: has the way they are written changed?`)
})

test('every message put together at run time starts in a block the catalogues have', () => {
  // t(`a.b.${x}`): the part before the first ${, up to its last dot. What x can be is not read here:
  // a word renamed inside the block, or the value that picks it, needs a check like the next one.
  const { seen, problems } = look(code, /(?:(?<![\w.])\$?te?\(\s*|\s:keypath=")`([^`]+)`/g, (key) => {
    const block = key.split('${')[0].replace(/\.?[^.]*$/, '')
    return block !== '' && typeof at(block) !== 'object'
  })
  assert.deepEqual(problems, [])
  assert.ok(seen > 300, `only ${seen} found: has the way they are written changed?`)
})

test('every message picked by what is processed is there for each kind of item', () => {
  const type = code.find((f) => f.name === 'src/screens/ai/useProcessing.ts').text.match(/type ProcessingKind = (.+)/)[1]
  const kinds = [...type.matchAll(/'(\w+)'/g)].map((m) => m[1])
  assert.ok(kinds.length > 1, type)
  // t(`processing.a.${kind}`), t(`processing.a.${one(runs)}`)
  const { seen, problems } = look(code, /`(processing\.[\w.]+)\.\$\{(?:kind|one\(\w+\))\}`/g, (block) => kinds.some((kind) => typeof at(`${block}.${kind}`) !== 'string'))
  assert.deepEqual(problems, [])
  assert.ok(seen >= 8, `only ${seen} found: has the way they are written changed?`)
})

test('every mp- class in a component and in the showcase has a rule in the theme', () => {
  const rules = new Set(styles.flatMap((f) => [...f.text.matchAll(/\.(mp-[a-z0-9_-]+)/g)].map((m) => m[1])))
  const markup = [...code.filter((f) => f.name.endsWith('.vue')), ...read('../theme/showcase/sections', /\.html$/)].map((f) => ({ ...f, text: f.text.replace(/\/\*[\s\S]*?\*\/|<!--[\s\S]*?-->/g, '') }))
  const { seen, problems } = look(markup, /(?<![\w/#-])(mp-[a-z0-9_-]+)/g, (name) => !rules.has(name))
  assert.deepEqual(problems, [])
  assert.ok(seen > 800, `only ${seen} found: has the way they are written changed?`)
})

test('every animation the theme plays is defined', () => {
  const frames = new Set(styles.flatMap((f) => [...f.text.matchAll(/@keyframes\s+([\w-]+)/g)].map((m) => m[1])))
  const { seen, problems } = look(styles, /animation(?:-name)?:[^;}]*?\b(mp-[\w-]+)/g, (name) => !frames.has(name))
  assert.deepEqual(problems, [])
  assert.ok(seen > 0)
})
