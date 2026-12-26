/**
 * "About me" is one Markdown text; the screen shows it as its `##` sections. Splitting and joining
 * are lossless: a text that was only split and joined again is the same text, byte for byte, so
 * editing one section never rewrites another (a text of blank lines only has no sections and
 * joins to nothing). A `##` line inside a code fence is not a heading.
 */

export interface AboutSection {
  /** the heading's words; null for the text before the first heading */
  heading: string | null
  /** the text under the heading, without the blank lines around it */
  body: string
  /** the section exactly as it stands in the text, heading line and line ends included */
  raw: string
}

const HEADING = /^##[ \t]+(\S.*)$/
const FENCE = /^ {0,3}(`{3,}|~{3,})/

export function splitAbout(text: string): AboutSection[] {
  const sections: AboutSection[] = []
  let raw = ''
  let heading: string | null = null
  // the marker that opened the code fence the line is in (closed by the same character, at least as long)
  let fence: string | null = null
  const flush = () => {
    if (raw === '' && heading === null) return
    const body = heading === null ? raw : raw.slice(raw.indexOf('\n') + 1 || raw.length)
    if (heading !== null || body.trim() !== '') sections.push({ heading, body: trimBlankLines(body), raw })
    else if (sections.length === 0) sections.push({ heading: null, body: '', raw })
  }
  for (const line of text.match(/[^\n]*\n|[^\n]+$/g) ?? []) {
    const bare = line.endsWith('\n') ? line.slice(0, -1) : line
    const mark = FENCE.exec(bare)?.[1]
    const wasFenced = fence !== null
    if (mark && fence === null) fence = mark
    else if (mark && fence !== null && mark[0] === fence[0] && mark.length >= fence.length && bare.trim() === mark) fence = null
    const match = wasFenced || fence !== null ? null : HEADING.exec(bare)
    if (match) {
      flush()
      raw = ''
      heading = (match[1] ?? '').trim()
    }
    raw += line
  }
  flush()
  // blank lines before the first heading are kept with it, not shown as a section of their own
  const first = sections[0]
  const second = sections[1]
  if (first && second && first.heading === null && first.body === '') {
    second.raw = first.raw + second.raw
    sections.shift()
  }
  // a blank text has no sections
  const only = sections.length === 1 ? sections[0] : undefined
  return only && only.heading === null && only.body === '' ? [] : sections
}

export function joinAbout(sections: AboutSection[]): string {
  let text = ''
  sections.forEach((section, i) => {
    text += section.raw
    // a section that was the last one ends without a line end: give it one before the next
    if (i < sections.length - 1 && !section.raw.endsWith('\n')) text += '\n\n'
  })
  return text
}

/** A section as it is written into the text: the heading line, a blank line, the body. */
export function aboutSection(heading: string | null, body: string): AboutSection {
  // one line of words: no line breaks, and no leading # (the section mark is written here)
  const words = heading === null ? null : heading.replace(/\s+/g, ' ').replace(/^[# ]+/, '').trim()
  const clean = trimBlankLines(body.replace(/\r\n?/g, '\n'))
  const raw = words === null ? `${clean}\n\n` : clean === '' ? `## ${words}\n\n` : `## ${words}\n\n${clean}\n\n`
  return { heading: words, body: clean, raw }
}

/** A section's first words on one line: list marks dropped, items and lines run together. */
export function aboutPreview(body: string, chars = 280): string {
  const lines = body.split('\n').map((line) => line.trim()).filter((line) => line !== '' && !FENCE.test(line))
  let out = ''
  for (const line of lines) {
    const item = /^(?:[-*+]|\d+[.)])\s+/.exec(line)
    const words = item ? line.slice(item[0].length) : line.replace(/^#{1,6}\s+/, '')
    out += out === '' ? words : (item ? ' · ' : ' ') + words
    if (out.length >= chars) break
  }
  // by code points: a cut never splits an emoji's surrogate pair
  return Array.from(out).slice(0, chars).join('')
}

/** The text's size as the server counts it: UTF-8 bytes. */
export function aboutBytes(text: string): number {
  return new TextEncoder().encode(text).length
}

function trimBlankLines(text: string): string {
  return text.replace(/^(?:[ \t]*\n)+/, '').replace(/\s+$/, '')
}

/**
 * One section being edited. `index` is where it is in the text it was opened on (null = a new
 * section); `intro` = the text before the first heading; `was` and `nth` are the heading it had
 * when opened and which of the sections with that heading it was (0 = the first), to find it
 * again in another version of the text.
 */
export interface SectionDraft {
  index: number | null
  intro: boolean
  was: string | null
  nth: number
  heading: string
  body: string
}

/** A draft of the section at `index` of the text, as it stands. */
export function draftOf(text: string, index: number): SectionDraft | null {
  const sections = splitAbout(text)
  const s = sections[index]
  if (!s) return null
  const nth = sections.slice(0, index).filter((x) => x.heading === s.heading).length
  return { index, intro: s.heading === null, was: s.heading, nth, heading: s.heading ?? '', body: s.body }
}

/** The whole text with the draft applied; every other section stays as it is. */
export function applySection(text: string, draft: SectionDraft): string {
  const list = splitAbout(text)
  const made = aboutSection(draft.intro ? null : draft.heading, draft.body)
  // the text before the first heading has no heading to keep it: emptied, it is gone
  const keep = !(draft.intro && made.body === '')
  if (draft.index === null || !list[draft.index]) {
    if (keep && draft.intro) list.unshift(made)
    else if (keep) list.push(made)
  } else if (keep) {
    list[draft.index] = made
  } else {
    list.splice(draft.index, 1)
  }
  return joinAbout(list).trim()
}

/** The whole text without the section at `index`. */
export function removeSection(text: string, index: number): string {
  const list = splitAbout(text)
  list.splice(index, 1)
  return joinAbout(list).trim()
}

/**
 * Where the drafted section is in another version of the text (one saved elsewhere in the
 * meantime): the same heading, the same one of its namesakes; null when it is not there any
 * more or was new - the draft is then added as a section.
 */
export function locateSection(text: string, draft: Pick<SectionDraft, 'index' | 'intro' | 'was' | 'nth'>): number | null {
  const sections = splitAbout(text)
  if (draft.intro) return sections[0]?.heading === null ? 0 : null
  if (draft.index === null) return null
  let seen = 0
  for (let i = 0; i < sections.length; i++) {
    if (sections[i]?.heading !== draft.was) continue
    if (seen === draft.nth) return i
    seen++
  }
  return null
}

/**
 * A form of a few plain fields over the text, each standing for one section: `headings` are the
 * names the section may have (the same field in each language, and older names for it); the
 * first is the one a new section is written under.
 */
export interface AboutField {
  key: string
  headings: string[]
}

/** A heading as it is compared: case and spacing aside. */
function headingKey(heading: string): string {
  return heading.replace(/\s+/g, ' ').trim().toLocaleLowerCase()
}

/** Where the field's section is: the first one under any of its headings, or -1. */
function fieldIndex(sections: AboutSection[], field: AboutField): number {
  const names = new Set(field.headings.map(headingKey))
  return sections.findIndex((s) => s.heading !== null && names.has(headingKey(s.heading)))
}

/** What the text holds for each field: the body of its section, '' when it has none. */
export function readFields(text: string, fields: AboutField[]): Record<string, string> {
  const sections = splitAbout(text)
  return Object.fromEntries(fields.map((field) => [field.key, sections[fieldIndex(sections, field)]?.body ?? '']))
}

/**
 * The text with the fields written into it. A field that holds what its section already says
 * is left alone, so the section stays byte for byte; a changed one replaces its section's body
 * (keeping the heading it has and its place); one with no section yet is added at the end under
 * the field's first heading; one that was emptied takes its section away, and an empty field
 * without a section adds none. Sections that belong to no field are never touched.
 */
export function writeFields(text: string, fields: AboutField[], values: Record<string, string>): string {
  const sections = splitAbout(text)
  let changed = false
  for (const field of fields) {
    const index = fieldIndex(sections, field)
    const now = sections[index]
    const made = aboutSection(now?.heading ?? field.headings[0] ?? field.key, values[field.key] ?? '')
    if (made.body === (now?.body ?? '')) continue
    changed = true
    if (now && made.body === '') sections.splice(index, 1)
    else if (now) sections[index] = made
    else sections.push(made)
  }
  return changed ? joinAbout(sections).trim() : text
}
