import { useI18n } from 'vue-i18n'
import type { DayRating, JournalEntry, JournalFollowup, JournalSide, JournalType } from '../../../api/wellness'
import type { IconName, Tone } from '../../../components/ui'
import { dayLabel, followupWord, recordTitle, relativeDay } from '../../../lib/body'
import { dateWeekday, num } from '../../../lib/format'

/**
 * The Body page's words and marks, shared by its screens: one icon and tone per type (an injury or an
 * illness is `watch`: something to keep an eye on, never a red verdict), what a record is called
 * and the line under it, how a day is named, what a row of a thread says beside its day, and the
 * words of a refusal. The rules themselves are in lib/body.ts; this file only puts the catalogue's
 * words and the render-time formats into them.
 */
export function bodyIcon(type: JournalType): IconName {
  return type === 'injury' ? 'duotone-bandaids' : type === 'illness' ? 'duotone-thermometer-simple' : 'duotone-notebook'
}

export function bodyTone(type: JournalType): Tone {
  return type === 'injury' || type === 'illness' ? 'watch' : 'coach'
}

/** What a title and a sub line need of a record: a whole entry, or the reference a diary row carries. */
type Named = Pick<JournalEntry, 'type' | 'area' | 'label'> & { side?: JournalSide | null; day?: number | null }

export function useBodyWords() {
  const { t, te } = useI18n()

  const type = (k: JournalType) => t(`wellness.type.${k}`)
  /** A body site stored as a key ("knee") in words; anything typed stays as typed. */
  const area = (a: string) => (te(`wellness.sites.${a}`) ? t(`wellness.sites.${a}`) : a)

  const title = (entry: Named) => recordTitle(entry, { type, area })

  /** "Injury · right · day 9": the type, the side, and the day it is on (or the days it lasted). */
  function sub(entry: Named, options: { closed?: boolean } = {}): string {
    const parts = [type(entry.type)]
    if (entry.side) parts.push(t(`wellness.body.record.sides.${entry.side}`))
    if (entry.day !== null && entry.day !== undefined) {
      parts.push(options.closed ? t('wellness.body.record.lasted', { n: num(entry.day) }, entry.day) : t('wellness.body.record.day', { n: num(entry.day) }))
    }
    return parts.join(' · ')
  }

  /** A day block's heading: "Today · Tue 12 Jan". */
  const heading = (date: string, today: string) =>
    dayLabel(date, today, { today: t('wellness.body.day.today'), yesterday: t('wellness.body.day.yesterday'), date: dateWeekday })

  /** A day inside a sentence: "today", "yesterday", otherwise "Sun 10 Jan". */
  function day(date: string, today: string): string {
    const rel = relativeDay(date, today)
    return rel === 'today' ? t('wellness.body.day.lastToday') : rel === 'yesterday' ? t('wellness.body.day.lastYesterday') : dateWeekday(date)
  }

  /** What a row says beside its day: how training went, or what was felt. */
  function rowMeta(row: Pick<JournalFollowup, 'training' | 'symptoms'>): string | undefined {
    const parts: string[] = []
    if (row.training) parts.push(t(`wellness.body.log.trainingMeta.${row.training}`))
    for (const s of row.symptoms) parts.push(t(`wellness.body.log.symptomWords.${s}`))
    return parts.length ? parts.join(' · ') : undefined
  }

  /** "began", "it is over", "it came back": the word of a row that is also an event of its record. */
  function rowWord(row: Pick<JournalFollowup, 'kind' | 'opens'>): string | undefined {
    const word = followupWord(row)
    return word ? t(`wellness.body.words.${word}`) : undefined
  }

  /** The bars in words, for a screen reader: every day's worst rating, a day without one said as such. */
  function bars(name: string, series: DayRating[], today?: string | null): string {
    const values = series.map((d) => {
      if (d.rating !== null) return num(d.rating)
      return today && d.date === today ? t('wellness.body.record.barsPending') : t('wellness.body.record.barsNone')
    })
    return t('wellness.body.record.bars', { title: name, values: values.join(', ') })
  }

  /** A refusal's code in words ("future_date"); an unknown code gets the general sentence. */
  const refusal = (code: string | undefined) => (code ? t(`wellness.errors.${code}`, t('wellness.errors.invalid')) : undefined)

  return { type, area, title, sub, heading, day, rowMeta, rowWord, bars, refusal }
}
