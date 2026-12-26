/**
 * The coach's Markdown, read into a small tree that `MpMarkdown` renders as elements - never as
 * HTML: nothing the model writes reaches `innerHTML`, so a `<script>`, an `onerror=` or a
 * `javascript:` link is only ever text. What it reads (what an answer needs, GitHub-flavoured):
 *
 * - blocks: headings (`#`, `##` -> h3, `###` -> h4, deeper -> h5: a bubble sits under the
 *   screen's own h1), paragraphs (a single newline is a line break - chat text means it), `-`/`*`/
 *   `+` and `1.` lists (nested by indentation), `>` quotes, fenced code (``` or ~~~; an unclosed
 *   fence while the text still streams is code to the end), `---` rules, pipe tables with an
 *   alignment row;
 * - inline: `**strong**`, `*em*` / `_em_`, `~~del~~`, `` `code` ``, `[text](url)`, `<url>`, bare
 *   http(s) URLs, backslash escapes, images as their alt text (no image is ever loaded).
 *
 * Links: http(s) and mailto open outside the app; a path of the app (`/training/12`) stays inside
 * it; anything else (javascript:, data:, a relative path, the API) is text. Pure: no DOM, no Vue.
 * Tests: `node --test scripts/test-markdown.mjs`.
 */

export type Inline =
  | { t: 'text'; v: string }
  | { t: 'strong' | 'em' | 'del'; c: Inline[] }
  | { t: 'code'; v: string }
  | { t: 'link'; href: string; internal: boolean; host?: string; c: Inline[] }
  | { t: 'br' }
  | { t: 'caret' }

export type Align = 'left' | 'right' | 'center' | null

export type Block =
  | { t: 'h'; level: 3 | 4 | 5; c: Inline[] }
  | { t: 'p'; c: Inline[] }
  | { t: 'list'; ordered: boolean; start: number; items: Block[][] }
  | { t: 'code'; lang: string; v: string; open: boolean }
  | { t: 'quote'; c: Block[] }
  | { t: 'hr' }
  | { t: 'table'; align: Align[]; head: Inline[][]; rows: Inline[][][] }

const FENCE = /^ {0,3}(`{3,}|~{3,})\s*([^\s`]*)[^`]*$/
const HEADING = /^ {0,3}(#{1,6})(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$/
const RULE = /^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$/
const QUOTE = /^ {0,3}>[ ]?/
const ITEM = /^( *)([-*+]|\d{1,9}[.)])(?:[ \t]+(.*))?$/
const DELIMITER = /^ *\|? *:?-+:? *(?:\| *:?-+:? *)*\|? *$/
/** paths of the app a link may open; the API and the worker's routes are never links */
const APP_PATH = /^\/(?![/\\])(?!(?:api|sanctum|mcp|internal)(?:[/?#]|$))[^\s\\]*$/i

/** Read a Markdown text into blocks. */
export function parseMarkdown(text: string): Block[] {
  const lines = text.replace(/\r\n?/g, '\n').replace(/\t/g, '    ').split('\n')
  return blocks(lines)
}

/** The same blocks with a caret at the end of the last text (a text still arriving). */
export function withCaret(tree: Block[]): Block[] {
  const out = tree.slice()
  const last = out[out.length - 1]
  if (!last) return [{ t: 'p', c: [{ t: 'caret' }] }]
  if (last.t === 'p' || last.t === 'h') out[out.length - 1] = { ...last, c: [...last.c, { t: 'caret' }] }
  else if (last.t === 'list' && last.items.length) {
    const items = last.items.slice()
    items[items.length - 1] = withCaret(items[items.length - 1] ?? [])
    out[out.length - 1] = { ...last, items }
  } else if (last.t === 'quote') out[out.length - 1] = { ...last, c: withCaret(last.c) }
  else out.push({ t: 'p', c: [{ t: 'caret' }] })
  return out
}

/**
 * A link target the coach may give, or null (then the link is its text). An outside link loses its
 * query and fragment (`?...`, `#...`) and names its host, which the bubble prints beside it: text
 * planted in what the coach reads (a meal sentence, a shared food's name) could make it write a link
 * that carries the athlete's data away in one tap, and the usual carrier is the query.
 */
export function safeHref(raw: string): { href: string; internal: boolean; host?: string } | null {
  const url = raw.trim().replace(/^<(.*)>$/, '$1')
  // the authority is a host (and port) only: never userinfo, which hides the real host
  const web = /^(https?:\/\/)([^\s/?#@]+)([/?#][^\s]*)?$/i.exec(url)
  if (web) {
    const host = (web[2] ?? '').toLowerCase().replace(/:\d+$/, '')
    const path = (web[3] ?? '').replace(/[?#].*$/, '')
    return { href: `${web[1]}${web[2]}${path || '/'}`, internal: false, host }
  }
  const mail = /^mailto:([^\s@?#]+)@([^\s@?#]+)(?:[?#].*)?$/i.exec(url)
  if (mail) return { href: `mailto:${mail[1]}@${mail[2]}`, internal: false, host: (mail[2] ?? '').toLowerCase() }
  if (APP_PATH.test(url)) return { href: url, internal: true }
  return null
}

// ------------------------------------------------------------------------------------------ blocks

const blank = (line: string | undefined) => line === undefined || line.trim() === ''
const indentOf = (line: string) => line.length - line.trimStart().length

function startsBlock(line: string, next: string | undefined): boolean {
  if (FENCE.test(line) || HEADING.test(line) || RULE.test(line) || QUOTE.test(line)) return true
  const item = ITEM.exec(line)
  // a list interrupts a paragraph when it is a bullet or starts at 1 (not "2023. godine", a Serbian year)
  if (item && item[3] !== undefined && (!/\d/.test(item[2] ?? '') || parseInt(item[2] ?? '', 10) === 1)) return true
  return isTableStart(line, next)
}

function isTableStart(line: string, next: string | undefined): boolean {
  if (next === undefined || !line.includes('|') || !DELIMITER.test(next) || !next.includes('-')) return false
  return cells(line).length === cells(next).length || (next.includes('|') && cells(line).length > 1)
}

function blocks(lines: string[]): Block[] {
  const out: Block[] = []
  let i = 0
  while (i < lines.length) {
    const line = lines[i] ?? ''
    if (blank(line)) {
      i++
      continue
    }
    const fence = FENCE.exec(line)
    if (fence) {
      const mark = fence[1] ?? '```'
      const body: string[] = []
      i++
      let open = true
      while (i < lines.length) {
        const l = lines[i] ?? ''
        const close = /^ {0,3}(`{3,}|~{3,})\s*$/.exec(l)
        if (close && (close[1] ?? '')[0] === mark[0] && (close[1] ?? '').length >= mark.length) {
          open = false
          i++
          break
        }
        body.push(l)
        i++
      }
      out.push({ t: 'code', lang: (fence[2] ?? '').slice(0, 20), v: body.join('\n'), open })
      continue
    }
    const heading = HEADING.exec(line)
    if (heading) {
      const n = (heading[1] ?? '#').length
      out.push({ t: 'h', level: n <= 2 ? 3 : n === 3 ? 4 : 5, c: inline((heading[2] ?? '').trim()) })
      i++
      continue
    }
    if (RULE.test(line)) {
      out.push({ t: 'hr' })
      i++
      continue
    }
    if (QUOTE.test(line)) {
      const body: string[] = []
      while (i < lines.length && QUOTE.test(lines[i] ?? '')) {
        body.push((lines[i] ?? '').replace(QUOTE, ''))
        i++
      }
      out.push({ t: 'quote', c: blocks(body) })
      continue
    }
    const item = ITEM.exec(line)
    if (item && item[3] !== undefined) {
      const [list, next] = parseList(lines, i)
      out.push(list)
      i = next
      continue
    }
    if (isTableStart(line, lines[i + 1])) {
      const head = cells(line)
      const align = cells(lines[i + 1] ?? '').map(alignOf)
      const width = head.length
      i += 2
      const rows: Inline[][][] = []
      while (i < lines.length && !blank(lines[i]) && (lines[i] ?? '').includes('|')) {
        const row = cells(lines[i] ?? '')
        rows.push(Array.from({ length: width }, (_, k) => inline(row[k] ?? '')))
        i++
      }
      out.push({ t: 'table', align: Array.from({ length: width }, (_, k) => align[k] ?? null), head: head.map(inline), rows })
      continue
    }
    // a paragraph: until a blank line or the start of another block
    const para: string[] = [line.trim()]
    i++
    while (i < lines.length && !blank(lines[i]) && !startsBlock(lines[i] ?? '', lines[i + 1])) {
      para.push((lines[i] ?? '').trim())
      i++
    }
    out.push({ t: 'p', c: inline(para.join('\n')) })
  }
  return out
}

function parseList(lines: string[], from: number): [Block, number] {
  const first = ITEM.exec(lines[from] ?? '')
  const base = (first?.[1] ?? '').length
  const ordered = /\d/.test(first?.[2] ?? '')
  const start = ordered ? parseInt(first?.[2] ?? '1', 10) : 1
  const items: Block[][] = []
  let i = from
  while (i < lines.length) {
    const m = ITEM.exec(lines[i] ?? '')
    if (!m || m[3] === undefined || (m[1] ?? '').length > base + 1 || /\d/.test(m[2] ?? '') !== ordered) break
    const content = (m[1] ?? '').length + (m[2] ?? '').length + 1
    const body: string[] = [m[3] ?? '']
    i++
    while (i < lines.length) {
      const l = lines[i] ?? ''
      if (blank(l)) {
        let j = i + 1
        while (j < lines.length && blank(lines[j])) j++
        if (j < lines.length && indentOf(lines[j] ?? '') > base + 1) {
          body.push('')
          i++
          continue
        }
        break
      }
      const sub = ITEM.exec(l)
      if (sub && (sub[1] ?? '').length <= base + 1) break
      if (indentOf(l) > base + 1) {
        body.push(l.slice(Math.min(indentOf(l), content)))
        i++
        continue
      }
      if (startsBlock(l, lines[i + 1])) break
      body.push(l.trim())
      i++
    }
    items.push(blocks(body))
    // a blank line between items of the same list does not end it
    let j = i
    while (j < lines.length && blank(lines[j])) j++
    const again = ITEM.exec(lines[j] ?? '')
    if (j > i && again && again[3] !== undefined && (again[1] ?? '').length <= base + 1 && /\d/.test(again[2] ?? '') === ordered) i = j
  }
  return [{ t: 'list', ordered, start, items }, i]
}

function cells(line: string): string[] {
  let s = line.trim()
  if (s.startsWith('|')) s = s.slice(1)
  if (s.endsWith('|') && !s.endsWith('\\|')) s = s.slice(0, -1)
  const out: string[] = []
  let cur = ''
  let code = false
  for (let k = 0; k < s.length; k++) {
    const ch = s[k]
    if (ch === '\\' && s[k + 1] === '|') {
      cur += '|'
      k++
    } else if (ch === '`') {
      code = !code
      cur += ch
    } else if (ch === '|' && !code) {
      out.push(cur.trim())
      cur = ''
    } else cur += ch
  }
  out.push(cur.trim())
  return out
}

function alignOf(cell: string): Align {
  const c = cell.trim()
  const left = c.startsWith(':')
  const right = c.endsWith(':')
  return left && right ? 'center' : right ? 'right' : left ? 'left' : null
}

// ------------------------------------------------------------------------------------------ inline

const ESCAPABLE = /[\\`*_{}[\]()#+\-.!|~<>]/
const BARE_URL = /^https?:\/\/[^\s<>]*[^\s<>.,:;"'!?)\]]/i

/**
 * A Markdown snippet as one line of plain text, for a row with no room for marks (a plan session's
 * title in a proposal's diff): read by `inline`, marks dropped, a link as its text, line breaks as
 * spaces.
 */
export function plainLine(text: string): string {
  return flatInline(inline(text)).replace(/\s+/g, ' ').trim()
}

/**
 * A few sentences of Markdown as one line of plain text (a proposal's summary, its "why"): like
 * `plainLine`, but read as blocks first, so a heading, a list or a quote loses its marker too and
 * blocks follow each other with a space.
 */
export function plainText(text: string): string {
  return parseMarkdown(text).map(flatBlock).join(' ').replace(/\s+/g, ' ').trim()
}

function flatInline(nodes: Inline[]): string {
  return nodes.map((n) => (n.t === 'text' || n.t === 'code' ? n.v : n.t === 'br' ? ' ' : n.t === 'caret' ? '' : flatInline(n.c))).join('')
}

function flatBlock(b: Block): string {
  switch (b.t) {
    case 'h':
    case 'p':
      return flatInline(b.c)
    case 'list':
      // items read as a run of clauses: a comma between them unless one already ends a sentence
      return b.items
        .map((item) => item.map(flatBlock).join(' ').trim())
        .filter(Boolean)
        .map((item, i, all) => (i < all.length - 1 && !/[.!?;:,]$/.test(item) ? `${item},` : item))
        .join(' ')
    case 'quote':
      return b.c.map(flatBlock).join(' ')
    case 'code':
      return b.v
    case 'table':
      return [b.head, ...b.rows].map((row) => row.map(flatInline).join(' ')).join(' ')
    case 'hr':
      return ''
  }
}

/** Read one block's text into inline nodes. */
export function inline(text: string): Inline[] {
  const out: Inline[] = []
  let buf = ''
  const flush = () => {
    if (buf) out.push({ t: 'text', v: buf })
    buf = ''
  }
  let i = 0
  while (i < text.length) {
    const ch = text[i] ?? ''
    const rest = text.slice(i)
    if (ch === '\\' && ESCAPABLE.test(text[i + 1] ?? '')) {
      buf += text[i + 1]
      i += 2
      continue
    }
    if (ch === '\n') {
      flush()
      buf = buf.replace(/ +$/, '')
      out.push({ t: 'br' })
      i++
      continue
    }
    if (ch === '`') {
      const run = /^`+/.exec(rest)?.[0] ?? '`'
      const close = findRun(text, '`', run.length, i + run.length)
      if (close >= 0) {
        flush()
        let v = text.slice(i + run.length, close).replace(/\n/g, ' ')
        if (v.length > 2 && v.startsWith(' ') && v.endsWith(' ')) v = v.slice(1, -1)
        out.push({ t: 'code', v })
        i = close + run.length
        continue
      }
      buf += run
      i += run.length
      continue
    }
    if (ch === '!' && text[i + 1] === '[') {
      const link = readLink(text, i + 1)
      if (link) {
        // an image is never loaded: its alt text stands in
        buf += link.label
        i = link.end
        continue
      }
    }
    if (ch === '[') {
      const link = readLink(text, i)
      if (link) {
        flush()
        const target = safeHref(link.url)
        if (target) out.push({ t: 'link', href: target.href, internal: target.internal, host: target.host, c: inline(link.label) })
        else out.push(...inline(link.label))
        i = link.end
        continue
      }
    }
    if (ch === '<') {
      const auto = /^<((?:https?:\/\/|mailto:)[^\s<>]+)>/i.exec(rest)
      const target = auto ? safeHref(auto[1] ?? '') : null
      if (auto && target) {
        flush()
        out.push({ t: 'link', href: target.href, internal: false, host: target.host, c: [{ t: 'text', v: auto[1] ?? '' }] })
        i += auto[0].length
        continue
      }
    }
    if ((ch === 'h' || ch === 'H') && !/[\w/]$/.test(buf)) {
      const bare = BARE_URL.exec(rest)
      const target = bare ? safeHref(bare[0]) : null
      if (bare && target) {
        flush()
        out.push({ t: 'link', href: target.href, internal: false, host: target.host, c: [{ t: 'text', v: bare[0] }] })
        i += bare[0].length
        continue
      }
    }
    if (ch === '*' || ch === '_' || (ch === '~' && text[i + 1] === '~')) {
      const span = readEmphasis(text, i, buf)
      if (span) {
        flush()
        out.push(span.node)
        i = span.end
        continue
      }
      const run = new RegExp(`^\\${ch}+`).exec(rest)?.[0] ?? ch
      buf += run
      i += run.length
      continue
    }
    buf += ch
    i++
  }
  flush()
  return out
}

/** The index of the next run of exactly `n` of `ch` from `from`, or -1. */
function findRun(text: string, ch: string, n: number, from: number): number {
  let k = text.indexOf(ch, from)
  while (k >= 0) {
    let len = 0
    while (text[k + len] === ch) len++
    if (len === n) return k
    k = text.indexOf(ch, k + len)
  }
  return -1
}

function readLink(text: string, at: number): { label: string; url: string; end: number } | null {
  let depth = 0
  let k = at
  for (; k < text.length; k++) {
    const c = text[k]
    if (c === '\\') {
      k++
      continue
    }
    if (c === '[') depth++
    else if (c === ']') {
      depth--
      if (depth === 0) break
    } else if (c === '\n' && text[k + 1] === '\n') return null
  }
  if (depth !== 0 || text[k + 1] !== '(') return null
  const label = text.slice(at + 1, k)
  let p = k + 2
  let parens = 0
  let url = ''
  for (; p < text.length; p++) {
    const c = text[p] ?? ''
    if (c === '(') parens++
    else if (c === ')') {
      if (parens === 0) break
      parens--
    } else if (/\s/.test(c)) {
      // a title after the url: skip to the closing parenthesis
      const close = text.indexOf(')', p)
      if (close < 0) return null
      return { label, url, end: close + 1 }
    }
    url += c
  }
  if (text[p] !== ')') return null
  return { label, url, end: p + 1 }
}

function readEmphasis(text: string, at: number, before: string): { node: Inline; end: number } | null {
  const ch = text[at] ?? ''
  const run = /^(\*\*|__|~~|\*|_)/.exec(text.slice(at))?.[0] ?? ch
  const n = run.length
  const after = text[at + n] ?? ''
  // an opener is followed by a non-space; `_` must not sit inside a word (snake_case stays text)
  if (!after || /\s/.test(after)) return null
  if (ch === '_' && /[\p{L}\p{N}]$/u.test(before)) return null
  let k = at + n
  while (k < text.length) {
    const close = text.indexOf(run, k)
    if (close < 0) return null
    const prev = text[close - 1] ?? ''
    const next = text[close + n] ?? ''
    const inside = text.slice(at + n, close)
    const ok =
      close > at + n &&
      !/\s/.test(prev) &&
      !(ch === '_' && /[\p{L}\p{N}]/u.test(next)) &&
      // `*a **b** c*`: a single star skips the double ones inside
      !(n === 1 && next === ch) &&
      !inside.includes('\n\n')
    if (ok) {
      const kind = ch === '~' ? 'del' : n === 2 ? 'strong' : 'em'
      return { node: { t: kind, c: inline(inside) }, end: close + n }
    }
    k = close + (n === 1 && next === ch ? 2 : n)
  }
  return null
}
