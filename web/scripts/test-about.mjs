// Unit tests of the "About me" sections (src/lib/about.ts), node's own test runner:
//   node --test scripts/test-about.mjs      (from web/; Node 22.18+ strips the types itself)
// Splitting and joining never change a text, and an edit touches only its own section.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { aboutBytes, aboutPreview, aboutSection, applySection, draftOf, joinAbout, locateSection, readFields, removeSection, splitAbout, writeFields } from '../src/lib/about.ts'

const TEXT = 'Uvodni red bez naslova.\n\n## Ko sam\nSintetički trkač, 38 godina.\n\n\n## Ciljevi\n\n- polumaraton ispod 1:40\n- bez povreda\n### Podnaslov ostaje u odeljku\ntekst\n\n##Nije naslov\n## Kako da mi pišeš\nKratko.'

test('a text splits into the part before the first heading and one section per ## heading', () => {
  const s = splitAbout(TEXT)
  assert.deepEqual(s.map((x) => x.heading), [null, 'Ko sam', 'Ciljevi', 'Kako da mi pišeš'])
  assert.equal(s[0].body, 'Uvodni red bez naslova.')
  assert.equal(s[1].body, 'Sintetički trkač, 38 godina.')
  assert.equal(s[2].body, '- polumaraton ispod 1:40\n- bez povreda\n### Podnaslov ostaje u odeljku\ntekst\n\n##Nije naslov')
  assert.equal(s[3].body, 'Kratko.')
})

test('split and join give the same text back, whatever its spacing', () => {
  for (const text of [TEXT, TEXT + '\n', '\n\n' + TEXT + '\n\n\n', '## Samo naslov', '## A\n## B\n\n## C\n', 'bez naslova', '', '## Kod\n```\n## nije naslov\n```\nposle\n## Dalje\nx']) {
    assert.equal(joinAbout(splitAbout(text)), text)
  }
})

test('a ## line inside a code fence is not a heading', () => {
  const s = splitAbout('## Kod\n```\n## nije naslov\n```\nposle\n## Dalje\nx')
  assert.deepEqual(s.map((x) => x.heading), ['Kod', 'Dalje'])
  assert.equal(s[0].body, '```\n## nije naslov\n```\nposle')
})

test('an empty or blank text has no sections; blank lines before the first heading are not a section', () => {
  assert.deepEqual(splitAbout(''), [])
  assert.deepEqual(splitAbout(' \n\n'), [])
  assert.deepEqual(splitAbout('\n\n## A\nx').map((x) => x.heading), ['A'])
})

test('editing one section leaves the others byte for byte', () => {
  const s = splitAbout(TEXT)
  s[2] = aboutSection(' ## Ciljevi   2027 ', '\n\nMaraton u proleće.\r\nBez žurbe.\n\n')
  const out = joinAbout(s)
  assert.equal(out, 'Uvodni red bez naslova.\n\n## Ko sam\nSintetički trkač, 38 godina.\n\n\n## Ciljevi 2027\n\nMaraton u proleće.\nBez žurbe.\n\n## Kako da mi pišeš\nKratko.')
  assert.deepEqual(splitAbout(out).map((x) => x.heading), [null, 'Ko sam', 'Ciljevi 2027', 'Kako da mi pišeš'])
})

test('a section added after a text without a final line end starts on its own line', () => {
  const s = splitAbout('## A\nx')
  s.push(aboutSection('B', 'y'))
  assert.equal(joinAbout(s), '## A\nx\n\n## B\n\ny\n\n')
  s.splice(0, 1)
  assert.equal(joinAbout(s), '## B\n\ny\n\n')
  assert.equal(aboutSection('Prazan', '').raw, '## Prazan\n\n')
  assert.equal(aboutSection(null, 'uvod').raw, 'uvod\n\n')
})

test('a preview is the first words on one line, without list marks', () => {
  assert.equal(aboutPreview('- polumaraton ispod 1:40\n- bez povreda\n\n### Posle\n1. prvo\nobičan red'), 'polumaraton ispod 1:40 · bez povreda Posle · prvo običan red')
  assert.equal(aboutPreview('Prvi red.\nDrugi red.'), 'Prvi red. Drugi red.')
  assert.equal(aboutPreview('x'.repeat(500)).length, 280)
  assert.equal(aboutPreview(''), '')
})

test('the size is counted in UTF-8 bytes', () => {
  assert.equal(aboutBytes('abc'), 3)
  assert.equal(aboutBytes('šđč'), 6)
})

test('a fence closes only with its own character and length', () => {
  const s = splitAbout('## Kod\n````\n```\n## nije naslov\n~~~\n````\n## Dalje\nx')
  assert.deepEqual(s.map((x) => x.heading), ['Kod', 'Dalje'])
})

test('a preview never cuts an emoji in half', () => {
  assert.equal(aboutPreview('🏃'.repeat(300)), '🏃'.repeat(280))
})

test('a draft applied to the text changes its own section only: edited, added, the introduction emptied', () => {
  const edit = draftOf(TEXT, 2)
  assert.deepEqual({ index: edit.index, intro: edit.intro, was: edit.was, nth: edit.nth, heading: edit.heading }, { index: 2, intro: false, was: 'Ciljevi', nth: 0, heading: 'Ciljevi' })
  const out = applySection(TEXT, { ...edit, body: 'Maraton.' })
  assert.deepEqual(splitAbout(out).map((x) => [x.heading, x.body]), [[null, 'Uvodni red bez naslova.'], ['Ko sam', 'Sintetički trkač, 38 godina.'], ['Ciljevi', 'Maraton.'], ['Kako da mi pišeš', 'Kratko.']])

  const added = applySection(TEXT, { index: null, intro: false, was: null, nth: 0, heading: 'Oprema', body: 'Traka.' })
  assert.ok(added.endsWith('## Kako da mi pišeš\nKratko.\n\n## Oprema\n\nTraka.'))

  const intro = draftOf(TEXT, 0)
  assert.equal(intro.intro, true)
  assert.deepEqual(splitAbout(applySection(TEXT, { ...intro, body: '  ' })).map((x) => x.heading), ['Ko sam', 'Ciljevi', 'Kako da mi pišeš'])
  // an introduction for a text that has none goes first
  assert.ok(applySection('## A\nx', { index: null, intro: true, was: null, nth: 0, heading: '', body: 'uvod' }).startsWith('uvod\n\n## A'))
  assert.equal(draftOf(TEXT, 9), null)
})

test('removing a section leaves the rest', () => {
  assert.deepEqual(splitAbout(removeSection(TEXT, 1)).map((x) => x.heading), [null, 'Ciljevi', 'Kako da mi pišeš'])
  assert.equal(removeSection('## Samo', 0), '')
})

test('a draft finds its section again in a text saved elsewhere: moved, among namesakes, gone', () => {
  const d = draftOf(TEXT, 2)
  assert.equal(locateSection(TEXT.replace('## Ko sam', '## Novi\nx\n\n## Ko sam'), d), 3)
  assert.equal(locateSection('## Ko sam\nx', d), null)
  assert.equal(locateSection(TEXT, { index: null, intro: false, was: null, nth: 0 }), null)

  const twins = '## Beleška\nprva\n\n## Beleška\ndruga\n\n## Kraj\nx'
  const second = draftOf(twins, 1)
  assert.equal(second.nth, 1)
  assert.equal(locateSection('## Uvodna\ny\n\n' + twins, second), 2)
  assert.equal(locateSection('## Beleška\nsamo jedna', second), null)

  const intro = draftOf(TEXT, 0)
  assert.equal(locateSection(TEXT, intro), 0)
  assert.equal(locateSection('## Ko sam\nx', intro), null)
})

// ---- a form of a few fields, each standing for one section ----
const FIELDS = [
  { key: 'goals', headings: ['Ciljevi', 'Goals'] },
  { key: 'limits', headings: ['Povrede i ograničenja', 'Injuries and limits', 'Ograničenja i povrede'] },
  { key: 'other', headings: ['Još nešto', 'Anything else'] },
]

test('fields read the section under any of their headings, in either language, whatever its case', () => {
  assert.deepEqual(readFields(TEXT, FIELDS), { goals: '- polumaraton ispod 1:40\n- bez povreda\n### Podnaslov ostaje u odeljku\ntekst\n\n##Nije naslov', limits: '', other: '' })
  assert.deepEqual(readFields('## goals\nSub 1:35.\n\n## OGRANIČENJA  I povrede\nDesno koleno.', FIELDS), { goals: 'Sub 1:35.', limits: 'Desno koleno.', other: '' })
  assert.deepEqual(readFields('', FIELDS), { goals: '', limits: '', other: '' })
})

test('fields written into an empty text become sections under their first heading, and an empty field adds none', () => {
  assert.equal(writeFields('', FIELDS, { goals: 'Polumaraton ispod 1:35.', limits: '', other: '\nTreniram ujutru. \n' }), '## Ciljevi\n\nPolumaraton ispod 1:35.\n\n## Još nešto\n\nTreniram ujutru.')
  assert.equal(writeFields('', FIELDS, { goals: '', limits: ' \n', other: '' }), '')
})

test('a field keeps the place and the heading of the section it was read from; the other sections stay byte for byte', () => {
  const out = writeFields(TEXT, FIELDS, { goals: 'Maraton u proleće.', limits: 'Desno koleno.', other: '' })
  assert.equal(out, 'Uvodni red bez naslova.\n\n## Ko sam\nSintetički trkač, 38 godina.\n\n\n## Ciljevi\n\nMaraton u proleće.\n\n## Kako da mi pišeš\nKratko.\n\n## Povrede i ograničenja\n\nDesno koleno.')
  // the heading already on file is kept, in the language it was written in
  assert.equal(writeFields('## Goals\nold\n\n## Gear\nShoes.', FIELDS, { goals: 'new', limits: '', other: '' }), '## Goals\n\nnew\n\n## Gear\nShoes.')
})

test('a field that was not changed leaves its section exactly as written; an emptied one removes it', () => {
  const same = readFields(TEXT, FIELDS)
  assert.equal(writeFields(TEXT, FIELDS, same), TEXT)
  assert.equal(writeFields('## Ciljevi\n\n\nx\n\n\n## Ko sam\ny', FIELDS, { goals: '', limits: '', other: '' }), '## Ko sam\ny')
})
