import { useI18n } from 'vue-i18n'
import type { JournalEntry, JournalType } from '../../../api/wellness'
import type { IconName, Tone } from '../../../components/ui'
import { date, kg } from '../../../lib/format'

/**
 * The journal's words and marks, shared by Telo and its sheet: one icon and tone per type (an
 * injury or an illness is `watch` - something to keep an eye on, never a red verdict), the
 * title a row shows and the line under it. Severity is 1-5 where 5 is the worst: its own scale,
 * not the morning's (where 5 is always good), so it is always said in words beside its number.
 */
export const JOURNAL_TYPES: JournalType[] = ['injury', 'illness', 'note', 'weight']

export function journalIcon(type: JournalType): IconName {
  return type === 'injury' ? 'duotone-bandaids' : type === 'illness' ? 'duotone-thermometer-simple' : type === 'weight' ? 'duotone-scales' : 'duotone-notebook'
}

export function journalTone(type: JournalType): Tone {
  return type === 'injury' || type === 'illness' ? 'watch' : type === 'weight' ? 'weight' : 'coach'
}

export function isNiggle(e: Pick<JournalEntry, 'type'>): boolean {
  return e.type === 'injury' || e.type === 'illness'
}

/** Days since a date, counted in the user's calendar (both ISO days). */
function daysBetween(from: string, to: string): number {
  return Math.round((Date.parse(`${to}T12:00:00Z`) - Date.parse(`${from}T12:00:00Z`)) / 86_400_000)
}

export function useJournalWords() {
  const { t, te } = useI18n()

  const type = (k: JournalType) => t(`wellness.type.${k}`)
  /** A body site stored as a key ("achilles") in words; anything typed stays as typed. */
  const area = (a: string | null) => (a && te(`wellness.sites.${a}`) ? t(`wellness.sites.${a}`) : a)

  function firstLine(text: string | null): string | null {
    const line = (text ?? '').split('\n').find((l) => l.trim() !== '')
    return line ? line.trim() : null
  }

  /** "Ahilova tetiva", else the area, else the note's first line, else the type. */
  function title(e: JournalEntry): string {
    if (e.type === 'weight') return type('weight')
    return e.label?.trim() || area(e.area?.trim() || null) || (e.type === 'note' ? firstLine(e.note) : null) || type(e.type)
  }

  /** "Povreda · list · jačina 3 od 5 · traje 11 dana" / "prošlo 12. nov"; `when` leads with the day. */
  function sub(e: JournalEntry, today: string, when?: string): string | undefined {
    const parts: string[] = []
    if (when) parts.push(when)
    if (e.type !== 'note' && e.type !== 'weight') parts.push(type(e.type))
    if (e.label && e.area) parts.push(area(e.area) ?? '')
    if (e.severity !== null) parts.push(t('wellness.journal.severityShort', { n: e.severity }))
    if (isNiggle(e)) {
      if (e.resolved) parts.push(e.resolved_on ? t('wellness.journal.resolvedOn', { date: date(e.resolved_on) }) : t('wellness.journal.resolved'))
      else parts.push(t('wellness.journal.ongoing', { n: Math.max(0, daysBetween(e.date, today)) }, Math.max(0, daysBetween(e.date, today))))
    }
    if (e.type === 'note' && !e.label) {
      const lines = (e.note ?? '').split('\n').filter((l) => l.trim() !== '')
      if (lines.length > 1) parts.push(lines.slice(1).join(' '))
    } else if (e.note && e.type !== 'weight') parts.push(firstLine(e.note) ?? '')
    if (e.type === 'weight' && e.note) parts.push(firstLine(e.note) ?? '')
    return parts.filter(Boolean).join(' · ') || undefined
  }

  function value(e: JournalEntry): string | undefined {
    return e.type === 'weight' && e.value !== null ? kg(e.value) : undefined
  }

  return { type, area, title, sub, value }
}
