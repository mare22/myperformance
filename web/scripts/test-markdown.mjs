// Unit tests of the coach's Markdown reader (src/lib/markdown.ts), node's own test runner:
//   node --test scripts/test-markdown.mjs      (from web/; Node 22.18+ strips the types itself)
// What an answer needs reads as the right blocks, a half-written answer reads sensibly at every
// cut, and nothing the model writes becomes a live link, an image or markup.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { inline, parseMarkdown, plainLine, plainText, safeHref, withCaret } from '../src/lib/markdown.ts'

const text = (nodes) => nodes.map((n) => (n.t === 'text' ? n.v : n.t === 'code' ? n.v : n.t === 'br' ? '\n' : n.c ? text(n.c) : '')).join('')

test('headings sit under the screen title, paragraphs keep their line breaks', () => {
  const t = parseMarkdown('# Naslov\n## Pregled\n### Detalj\n#### Sitno\nprvi red\ndrugi red\n\nnovi pasus')
  assert.deepEqual(t.map((b) => b.t === 'h' ? `h${b.level}` : b.t), ['h3', 'h3', 'h4', 'h5', 'p', 'p'])
  assert.deepEqual(t[4].c.map((n) => n.t), ['text', 'br', 'text'])
  assert.equal(text(t[5].c), 'novi pasus')
})

test('lists: bullets, numbers, nesting, a blank line between items, a paragraph that only looks like a number', () => {
  const t = parseMarkdown('- jedan\n- dva\n  - dva a\n  - dva b\n\n- tri\n\n3. treći\n4. četvrti\n\nU 2023. godini sam trčao.\n2023. godina')
  assert.equal(t[0].t, 'list')
  assert.equal(t[0].ordered, false)
  assert.equal(t[0].items.length, 3)
  assert.equal(t[0].items[1][1].t, 'list')
  assert.equal(t[0].items[1][1].items.length, 2)
  assert.equal(t[1].t, 'list')
  assert.equal(t[1].ordered, true)
  assert.equal(t[1].start, 3)
  assert.equal(t[2].t, 'p')
  assert.equal(text(t[2].c), 'U 2023. godini sam trčao.\n2023. godina')
})

test('a table with alignment, inline marks in cells, pipes inside code', () => {
  const t = parseMarkdown('| Dan | km | `a|b` |\n|---|---:|:-:|\n| Uto | **8,0** | x |\n| Ned | 18,2 |\n\ndalje')
  const table = t[0]
  assert.equal(table.t, 'table')
  assert.deepEqual(table.align, [null, 'right', 'center'])
  assert.equal(table.head.length, 3)
  assert.equal(table.head[2][0].t, 'code')
  assert.equal(table.rows.length, 2)
  assert.equal(table.rows[0][1][0].t, 'strong')
  // a short row is padded, never ragged
  assert.equal(table.rows[1].length, 3)
  assert.equal(t[1].t, 'p')
})

test('code: fenced (closed or still open), inline, never parsed inside', () => {
  const t = parseMarkdown('```js\nconst a = **1**\n```\nposle\n\n~~~\notvoren')
  assert.equal(t[0].t, 'code')
  assert.equal(t[0].lang, 'js')
  assert.equal(t[0].v, 'const a = **1**')
  assert.equal(t[0].open, false)
  assert.equal(t[1].t, 'p')
  assert.equal(t[2].t, 'code')
  assert.equal(t[2].open, true)
  assert.deepEqual(inline('a `**b**` c').map((n) => n.t), ['text', 'code', 'text'])
})

test('emphasis: strong, em, del; snake_case and a lone star stay text', () => {
  assert.deepEqual(inline('**jako** i *malo* i _malo_ i ~~ne~~').filter((n) => n.t !== 'text').map((n) => n.t), ['strong', 'em', 'em', 'del'])
  assert.deepEqual(inline('training_today i load_planned').map((n) => n.t), ['text'])
  assert.equal(text(inline('5 * 3 = 15')), '5 * 3 = 15')
  assert.equal(text(inline('**nije zatvoreno')), '**nije zatvoreno')
  const nested = inline('**jako *i ovo* jako**')
  assert.equal(nested[0].t, 'strong')
  assert.ok(nested[0].c.some((n) => n.t === 'em'))
})

test('links: http(s) and mailto go out, app paths stay in, anything else is text', () => {
  const a = inline('[plan](/plan) [sajt](https://example.com/a_(b)) [x](javascript:alert(1)) [y](data:text/html,<b>) [z](//evil.example) [api](/api/v1/user) [rel](plan)')
  const links = a.filter((n) => n.t === 'link')
  assert.deepEqual(links.map((l) => [l.href, l.internal]), [['/plan', true], ['https://example.com/a_(b)', false]])
  assert.ok(text(a).includes('x'))
  assert.ok(!JSON.stringify(a).includes('javascript:'))
  assert.equal(safeHref('JAVASCRIPT:alert(1)'), null)
  assert.equal(safeHref('/mcp'), null)
  assert.equal(safeHref('/internal/ai/runs/1/events'), null)
  assert.deepEqual(safeHref('mailto:trener@example.com'), { href: 'mailto:trener@example.com', internal: false, host: 'example.com' })
  const bare = inline('vidi https://example.com/x, pa onda <https://example.org>.')
  assert.deepEqual(bare.filter((n) => n.t === 'link').map((l) => l.href), ['https://example.com/x', 'https://example.org/'])
})

test('no markup survives: tags and images are text', () => {
  const t = parseMarkdown('<script>alert(1)</script>\n<img src=x onerror=alert(1)>\n![slika](https://example.com/x.png)')
  const all = JSON.stringify(t)
  assert.ok(!all.includes('"t":"link"'))
  assert.equal(t[0].t, 'p')
  assert.ok(text(t[0].c).includes('<script>alert(1)</script>'))
  assert.ok(text(t[0].c).endsWith('slika'))
})

test('every cut of a streaming answer reads without throwing, and the caret ends the last text', () => {
  const full = '## Kratak pregled\n\nOve nedelje **42,5 km** u pet treninga.\n\n| Dan | km |\n|---|---|\n| Uto | 8,0 |\n\n- opterećenje raste\n- odmor u petak\n\n```\nprimer\n```\n[plan](/plan)'
  for (let k = 0; k <= full.length; k++) parseMarkdown(full.slice(0, k))
  const list = withCaret(parseMarkdown('- a\n- b'))
  assert.equal(list[0].items[1][0].c.at(-1).t, 'caret')
  const code = withCaret(parseMarkdown('```\nx'))
  assert.equal(code.at(-1).t, 'p')
  assert.deepEqual(withCaret([]), [{ t: 'p', c: [{ t: 'caret' }] }])
})

test('quotes and rules', () => {
  const t = parseMarkdown('> citat\n> drugi\n\n---\n\n***')
  assert.equal(t[0].t, 'quote')
  assert.equal(t[0].c[0].t, 'p')
  assert.deepEqual(t.slice(1).map((b) => b.t), ['hr', 'hr'])
})

test('an outside link loses its query and fragment and names its host; an app link stays whole', () => {
  assert.deepEqual(safeHref('https://Example.com/stranica?ime=Petar&tezina=80#x'), { href: 'https://Example.com/stranica', internal: false, host: 'example.com' })
  assert.deepEqual(safeHref('https://example.com'), { href: 'https://example.com/', internal: false, host: 'example.com' })
  assert.deepEqual(safeHref('http://example.com:8080/a/b#frag'), { href: 'http://example.com:8080/a/b', internal: false, host: 'example.com' })
  assert.deepEqual(safeHref('mailto:a@example.com?subject=x&body=podaci'), { href: 'mailto:a@example.com', internal: false, host: 'example.com' })
  assert.equal(safeHref('https://user:pass@example.com/'), null)
  assert.deepEqual(safeHref('/training?range=4w#top'), { href: '/training?range=4w#top', internal: true })
  const [p] = parseMarkdown('[vodič](https://evil.example/x?d=tajna) i https://example.org/a?b=c i <https://example.net/z#q>')
  const links = p.c.filter((n) => n.t === 'link')
  assert.deepEqual(links.map((l) => [l.href, l.host]), [['https://evil.example/x', 'evil.example'], ['https://example.org/a', 'example.org'], ['https://example.net/z', 'example.net']])
})

test('a snippet as one plain line: marks dropped, a link as its text, line breaks as spaces', () => {
  assert.equal(plainLine('**Tempo: 2 × 12 min na pulsu 158—170**, između 2 min lagano.'), 'Tempo: 2 × 12 min na pulsu 158—170, između 2 min lagano.')
  assert.equal(plainLine('_lagano_ i ~~brzo~~ `Z2`'), 'lagano i brzo Z2')
  assert.equal(plainLine('[plan](https://example.com/x)  \n  drugi red'), 'plan drugi red')
  assert.equal(plainLine('2 \\* 3 km'), '2 * 3 km')
  assert.equal(plainLine(''), '')
})

test('a few sentences as one plain line: block markers dropped too, full stops kept', () => {
  assert.equal(plainText('**Tempo** to Friday. The long run a _little_ shorter.'), 'Tempo to Friday. The long run a little shorter.')
  assert.equal(plainText('## Why\n\nTwo hard days.\n\n- no rest\n- a race on **Sunday**'), 'Why Two hard days. no rest, a race on Sunday')
  assert.equal(plainText('> One easy day.\n\n---\n\n`Z2` only'), 'One easy day. Z2 only')
  assert.equal(plainText('First line\nsecond line.'), 'First line second line.')
  assert.equal(plainText('Otherwise:\n\n1. tempo on Wednesday.\n2. long run'), 'Otherwise: tempo on Wednesday. long run')
  assert.equal(plainText('   '), '')
})
