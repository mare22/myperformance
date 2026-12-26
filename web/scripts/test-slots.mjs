// Unit tests of the four slots of a day (src/api/nutrition/types.ts), with node's own test runner:
//   node --test scripts/test-slots.mjs        (from web/; Node 22.18+ strips the types itself)
// A screen lists the slots in one order and asks the catalogue for each one's name by the API's
// word: a word that differs on the two sides leaves a meal out of its list or prints a key, and
// neither the typecheck nor the lints see it.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { existsSync, readFileSync } from 'node:fs'
import { MEAL_SLOTS } from '../src/api/nutrition/types.ts'

const text = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')

// the stack's node container (compose.yaml) has web/ without api/; CI and a checkout have both
const noApi = !existsSync(new URL('../../api', import.meta.url)) && 'api/ is not here'

test('the slots are in the day\'s order', () => {
  assert.deepEqual(MEAL_SLOTS, ['breakfast', 'lunch', 'snack', 'dinner'])
})

test('the slots are the API\'s', { skip: noApi }, () => {
  const list = text('../../api/app/Domain/Nutrition/MealShape.php').match(/const SLOTS = \[([^\]]*)\]/)[1]
  assert.deepEqual([...list.matchAll(/'(\w+)'/g)].map((m) => m[1]), MEAL_SLOTS)
})

for (const language of ['sr', 'en']) {
  test(`every slot has its name wherever ${language} names slots`, () => {
    const blocks = {}
    const walk = (node, path) => {
      if (typeof node !== 'object' || node === null) return
      if (/^slot(Into)?$/.test(path.at(-1) ?? '')) blocks[path.join('.')] = Object.keys(node).filter((k) => k !== 'none')
      for (const [key, value] of Object.entries(node)) walk(value, [...path, key])
    }
    walk(JSON.parse(text(`../src/i18n/${language}.json`)), [])
    assert.deepEqual(blocks, Object.fromEntries(['nutrition.diary.slot', 'nutrition.diary.slotInto', 'nutrition.pantry.slot', 'nutrition.plan.slot'].map((b) => [b, [...MEAL_SLOTS]])))
  })
}
