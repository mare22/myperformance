// Unit tests of the morning fields' colour rule (src/lib/polarity.ts), node's own test runner:
//   node --test scripts/test-polarity.mjs      (from web/; Node 22.18+ strips the types itself)
// Today and the check-in summary colour a sleep / HRV / resting-HR / 1-5 change by the polarity the
// API ships, through one helper, so the two screens cannot disagree.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { betterOf } from '../src/lib/polarity.ts'

test('both spellings the API ships read the same way', () => {
  // the wellness registry (check-in fields, composite)
  assert.equal(betterOf('higher_is_better'), 'higher')
  assert.equal(betterOf('lower_is_better'), 'lower')
  // the Today recovery block
  assert.equal(betterOf('higherIsBetter'), 'higher')
  assert.equal(betterOf('lowerIsBetter'), 'lower')
})

test('no polarity is never judged: weight, a missing field, a spelling this file does not know', () => {
  assert.equal(betterOf(null), 'none')
  assert.equal(betterOf(undefined), 'none')
  assert.equal(betterOf('sideways'), 'none')
})

test('no screen reads a polarity itself: lib/polarity.ts is the one place', () => {
  const root = new URL('../src/', import.meta.url).pathname
  const spelling = /['"](higher_is_better|lower_is_better|higherIsBetter|lowerIsBetter)['"]/
  const allowed = new Set(['lib/polarity.ts', 'api/wellness/types.ts', 'api/training/types.ts'])
  const offenders = []
  const walk = (dir) => {
    for (const name of readdirSync(dir)) {
      const path = join(dir, name)
      if (statSync(path).isDirectory()) walk(path)
      else if (/\.(ts|vue)$/.test(name) && !allowed.has(relative(root, path)) && spelling.test(readFileSync(path, 'utf8'))) offenders.push(relative(root, path))
    }
  }
  walk(root)
  assert.deepEqual(offenders, [])
})
