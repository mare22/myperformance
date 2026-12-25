import { useI18n } from 'vue-i18n'
import type { Metric, Muscle, StrengthSet } from '../../api/strength'
import type { IconName } from '../../components/ui'
import { DASH, currentLocale, date, dateLong, num } from '../../lib/format'

/**
 * What the strength screens share: a weight as a lifter writes it (80, 82,5, 1,25 - no trailing
 * zeros), a movement's sets in words ("3 × 5 × 80 kg", "8/8 × 20 kg" per side, "8 bez tega",
 * "60 s", "40 m · 48 kg"), a movement's name and tile, and the muscle names. Display only:
 * nothing here is a value.
 */

/** 80 · 82,5 · 1,25 (the user's locale; a dash when missing). */
export function liftKg(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return DASH
  const digits = Number.isInteger(value) ? 0 : Number.isInteger(value * 10) ? 1 : 2
  return num(value, digits)
}

type AnySet = Pick<StrengthSet, 'reps' | 'weight_kg' | 'seconds' | 'distance_m' | 'per_side' | 'kind'>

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
/** "3. nov", with the year when it is not this one ("3. nov 2025"). */
export function liftDate(iso: string | null | undefined, today = new Date().toISOString().slice(0, 10)): string {
  if (!iso) return DASH
  return iso.slice(0, 4) === today.slice(0, 4) ? date(iso) : dateLong(iso)
}

/** The athlete's own words quoted the way their language quotes: „…“ in Serbian, “…” in English. */
function quote(text: string): string {
  return currentLocale() === 'sr' ? `„${text}“` : `“${text}”`
}

/**
 * A session named in one line (a candidate to tie to a watch activity): its movements, or -
 * waiting to be processed - the first line of the athlete's own words, quoted; null when it has neither.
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

  /** The kind of a set when it is not an ordinary working set ("zagrevanje"), else null. */
  function kindText(kind: AnySet['kind']): string | null {
    return kind === 'normal' ? null : t(`strength.set.${kind}`)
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

  /** a muscle as a row's label ("Zadnja loža"; the catalogue's words are lower case) */
  const muscleLabel = (m: Muscle) => {
    const w = t(`strength.muscles.${m}`)
    return w.charAt(0).toLocaleUpperCase(currentLocale() === 'sr' ? 'sr-Latn' : 'en-GB') + w.slice(1)
  }

  return { setsText, muscleLabel }
}
