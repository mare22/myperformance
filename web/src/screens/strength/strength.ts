import { useI18n } from 'vue-i18n'
import type { LastSet, Metric, Muscle, SetGroup, SetKind, StrengthSet } from '../../api/strength'
import type { IconName } from '../../components/ui'
import { DASH, currentLocale, date, dateLong, num } from '../../lib/format'

/**
 * What the strength screens share: a weight as a lifter writes it (80, 82,5, 1,25 - no trailing
 * zeros), one set or a group of sets in words ("3 × 5 × 80 kg", "8/8 × 20 kg" per side, "8 bez
 * tega", "60 s", "40 m · 48 kg"), the logger's compact "previous" cell ("95 × 5"), which field a
 * movement's metric logs, and the muscle names. Display only: nothing here is a value.
 */

/** 80 · 82,5 · 1,25 (the user's locale; a dash when missing). */
export function liftKg(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return DASH
  const digits = Number.isInteger(value) ? 0 : Number.isInteger(value * 10) ? 1 : 2
  return num(value, digits)
}

type AnySet = Pick<StrengthSet, 'reps' | 'weight_kg' | 'seconds' | 'distance_m' | 'per_side' | 'kind'> | LastSet | SetGroup

/** The field a movement's sets are counted in: reps, or seconds for a hold, metres for a carry. */
export type AmountField = 'reps' | 'seconds' | 'distance_m'
export function amountField(metric: Metric): AmountField {
  return metric === 'time' ? 'seconds' : metric === 'distance' ? 'distance_m' : 'reps'
}
export function amountOf(set: Pick<StrengthSet, 'reps' | 'seconds' | 'distance_m'>, metric: Metric): number | null {
  return set[amountField(metric)]
}

/** The tile of a movement: a bar for lifts, a timer for holds, a walker for carries. */
export function metricIcon(metric: Metric): IconName {
  return metric === 'time' ? 'duotone-timer' : metric === 'distance' ? 'duotone-person-simple-walk' : 'duotone-barbell'
}

/**
 * A movement's display name. Serbian: the catalogue's gloss (written in lower case there:
 * "zadnji čučanj"), capitalised for a title, else the English identity. English: the identity.
 */
export function liftName(m: { name: string; name_sr: string | null }): string {
  const sr = m.name_sr?.trim()
  if (!sr || currentLocale() !== 'sr') return m.name
  return sr.charAt(0).toLocaleUpperCase('sr-Latn') + sr.slice(1)
}
/** The other name under it (the English identity under a Serbian title), or null. */
export function liftAlt(m: { name: string; name_sr: string | null }): string | null {
  return liftName(m) !== m.name ? m.name : null
}

/** "3. nov", with the year when it is not this one ("3. nov 2025"). */
export function liftDate(iso: string | null | undefined, today = new Date().toISOString().slice(0, 10)): string {
  if (!iso) return DASH
  return iso.slice(0, 4) === today.slice(0, 4) ? date(iso) : dateLong(iso)
}

/** The athlete's own words quoted the way their language quotes: „…“ in Serbian, “…” in English. */
export function quote(text: string): string {
  return currentLocale() === 'sr' ? `„${text}“` : `“${text}”`
}

/**
 * A session named in one line (a list row, a candidate to tie to a watch activity): its movements,
 * or - waiting to be processed - the first line of the athlete's own words, quoted; null when it has neither.
 */
export function sessionLine(s: { status: string; sentence: string; movements?: Array<{ name: string; name_sr: string | null }>; names?: string[] }): string | null {
  if (s.status !== 'parsed') {
    const line = s.sentence.split('\n').find((l) => l.trim() !== '')?.trim()
    return line ? quote(line) : null
  }
  const named = s.movements ?? (s.names ?? []).map((name) => ({ name, name_sr: null }))
  return named.length ? named.map(liftName).join(', ') : null
}

export function useStrengthWords() {
  const { t } = useI18n()

  const kgUnit = () => t('strength.units.kg')

  /**
   * One set: "5 × 80 kg", "8/8 × 20 kg", "8 · bez tega", "60 s", "40 m · 48 kg". `bw: false` drops
   * "bez tega" where the movement says it already (a list of pull-ups).
   */
  function setText(set: AnySet, bw = true): string {
    const parts: string[] = []
    if (set.reps !== null) parts.push(set.per_side ? `${num(set.reps)}/${num(set.reps)}` : num(set.reps))
    if (set.seconds !== null) parts.push(`${num(set.seconds)} ${t('strength.units.s')}`)
    if (set.distance_m !== null) parts.push(`${num(set.distance_m)} ${t('strength.units.m')}`)
    let text = parts.join(' · ')
    if (set.weight_kg !== null) text = text ? `${text} × ${liftKg(set.weight_kg)} ${kgUnit()}` : `${liftKg(set.weight_kg)} ${kgUnit()}`
    else if (bw && set.reps !== null && set.seconds === null && set.distance_m === null) text = `${text} · ${t('strength.set.bodyweight')}`
    return text || DASH
  }

  /** A group of identical sets: "3 × 5 × 80 kg". */
  function groupText(group: SetGroup): string {
    const one = setText(group)
    const kind = kindText(group.kind)
    const text = group.count > 1 ? `${num(group.count)} × ${one}` : one
    return kind ? `${text} (${kind})` : text
  }

  /** The kind of a set when it is not an ordinary working set ("zagrevanje"), else null. */
  function kindText(kind: AnySet['kind']): string | null {
    return kind === 'normal' ? null : t(`strength.set.${kind}`)
  }

  /** The logger's "previous" cell, in the columns' order: "95 × 5", "20 × 8/8", "8", "60 s", "48 × 40 m". */
  function prevText(set: AnySet, metric: Metric): string {
    const field = amountField(metric)
    const v = set[field] ?? set.reps ?? set.seconds ?? set.distance_m
    const unitOf = (f: AmountField) => (f === 'seconds' ? ` ${t('strength.units.s')}` : f === 'distance_m' ? ` ${t('strength.units.m')}` : '')
    const usedField: AmountField = set[field] !== null ? field : set.reps !== null ? 'reps' : set.seconds !== null ? 'seconds' : 'distance_m'
    const amount = v === null ? null : usedField === 'reps' && set.per_side ? `${num(v)}/${num(v)}` : `${num(v, Number.isInteger(v) ? 0 : 1)}${unitOf(usedField)}`
    if (set.weight_kg !== null && amount !== null) return `${liftKg(set.weight_kg)} × ${amount}`
    if (set.weight_kg !== null) return `${liftKg(set.weight_kg)} ${kgUnit()}`
    return amount ?? DASH
  }

  /** Sets folded the way a lifter says them: "1 × 5 × 40 kg (zagrevanje), 3 × 5 × 80 kg". */
  function setsText(sets: AnySet[], bw = true): string {
    const out: string[] = []
    let i = 0
    while (i < sets.length) {
      const s = sets[i]!
      let n = 1
      while (i + n < sets.length) {
        const o = sets[i + n]!
        if (o.reps !== s.reps || o.weight_kg !== s.weight_kg || o.seconds !== s.seconds || o.distance_m !== s.distance_m || o.per_side !== s.per_side || o.kind !== s.kind) break
        n++
      }
      const one = setText(s, bw)
      const kind = kindText(s.kind)
      const text = n > 1 ? `${num(n)} × ${one}` : one
      out.push(kind ? `${text} (${kind})` : text)
      i += n
    }
    return out.join(', ')
  }

  /** The set number: a working set's ordinal, a warm-up's letter ("Z" / "W"). */
  function setMark(kind: SetKind, ordinal: number): string {
    return kind === 'warmup' ? t('strength.logger.warmupMark') : num(ordinal)
  }

  const muscle = (m: Muscle) => t(`strength.muscles.${m}`)
  /** a muscle as a row's label ("Zadnja loža"); `muscle` stays lower case for the lists in a sentence */
  const muscleLabel = (m: Muscle) => {
    const w = muscle(m)
    return w.charAt(0).toLocaleUpperCase(currentLocale() === 'sr' ? 'sr-Latn' : 'en-GB') + w.slice(1)
  }

  return { setText, groupText, prevText, setsText, setMark, muscle, muscleLabel }
}
