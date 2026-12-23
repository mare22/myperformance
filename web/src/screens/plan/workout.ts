import { useI18n } from 'vue-i18n'
import type { Workout, WorkoutStep, WorkoutTrace } from '../../api/plans'
import type { WorkoutPart, WorkoutTarget, ZoneTone } from '../../components/ui'
import { num } from '../../lib/format'

/**
 * A session's workout on MpWorkout's terms: the parts on one HR
 * scale (the zones' own bounds, from the API), the chosen part's pills, and a done session's HR per
 * minute as a polyline. Nothing here invents a number: a part without a target sits low and says
 * "lagano", a cool-down without a length is drawn open and says "ostatak".
 */

/** Height of a part with no target (easy, a walk backwards) on the 0-1 scale. */
const EASY = 0.28

export interface WorkoutScale {
  lo: number
  hi: number
}

/** The plot's HR scale: from below zone 2 to just above zone 4 (or the highest target). */
function workoutScale(w: Workout): WorkoutScale {
  const z = (i: number) => w.zones.find((x) => x.zone_index === i)?.lo ?? null
  const top = Math.max(...w.steps.map((s) => s.hr_hi ?? 0))
  const lo = (z(1) ?? 130) - 35
  const hi = Math.max((z(3) ?? 176) + 10, top + 6)
  return { lo, hi }
}

const at = (bpm: number, sc: WorkoutScale) => Math.min(1, Math.max(0, (bpm - sc.lo) / (sc.hi - sc.lo)))

/** The part a card chooses first: the first work part (the session's point), else the first. */
export function mainStep(w: Workout): number {
  const i = w.steps.findIndex((s) => s.kind === 'work')
  return i < 0 ? 0 : i
}

export function useWorkoutView() {
  const { t } = useI18n()
  const min = (s: number) => num(s / 60, s % 60 === 0 ? 0 : 1)

  function zoneTone(i: number | null): ZoneTone {
    return `zone-${Math.min(5, Math.max(1, (i ?? 0) + 1))}` as ZoneTone
  }

  function stepName(s: WorkoutStep): string {
    if (s.kind === 'work') return s.reps && s.reps > 1 ? `${s.label ?? t('plan.workout.kind.work')} ${s.rep}/${s.reps}` : (s.label ?? t('plan.workout.kind.work'))
    return t(`plan.workout.kind.${s.kind}`)
  }

  function time(s: WorkoutStep): { main: string; small: string | null } {
    if (s.duration_min_s === null || s.duration_max_s === null) return { main: t('plan.workout.remainder'), small: null }
    const text = s.duration_min_s === s.duration_max_s ? `${min(s.duration_min_s)} min` : `${min(s.duration_min_s)}–${min(s.duration_max_s)} min`
    return s.derived ? { main: `~${text}`, small: t('plan.workout.remainder') } : { main: text, small: null }
  }

  function targets(s: WorkoutStep): WorkoutTarget[] {
    const out: WorkoutTarget[] = []
    const tm = time(s)
    out.push({ tone: 'time', icon: 'regular-timer', main: tm.main, small: tm.small })
    if (s.hr_lo !== null && s.hr_hi !== null) {
      out.push({
        tone: zoneTone(s.zone_index),
        icon: 'regular-heartbeat',
        main: s.zone_index !== null ? `Z${s.zone_index + 1}` : t('plan.workout.pulse'),
        small: s.progressive ? `${s.hr_lo} → ${s.hr_hi}` : `${s.hr_lo}–${s.hr_hi}`,
      })
    } else {
      out.push({ tone: 'zone-1', icon: 'regular-heartbeat', main: t('plan.workout.easy') })
    }
    if (s.speed_lo_kmh !== null) {
      const hi = s.speed_hi_kmh ?? s.speed_lo_kmh
      const v = hi === s.speed_lo_kmh ? num(s.speed_lo_kmh, 1) : `${num(s.speed_lo_kmh, 1)}–${num(hi, 1)}`
      out.push({ tone: 'pace', icon: 'regular-gauge', main: `${s.speed_approx ? '~' : ''}${v} km/h`, small: s.speed_note })
    }
    if (s.grade_pct !== null) out.push({ tone: 'climb', icon: 'regular-mountains', main: `${num(s.grade_pct, s.grade_pct % 1 === 0 ? 0 : 1)} %` })
    return out
  }

  /**
   * MpWorkout's props for a workout, its chosen part and (done) the trace. The plot spans the
   * plan's minutes, or the activity's when it ran longer.
   */
  function view(w: Workout, selected: number, trace: WorkoutTrace | null) {
    const sc = workoutScale(w)
    const known = w.steps.map((s) => (s.duration_max_s ?? 0) / 60)
    const fallback = Math.max(5, Math.round(known.reduce((a, b) => a + b, 0) * 0.15))
    const parts: WorkoutPart[] = w.steps.map((s) => {
      const lo = s.duration_min_s !== null ? s.duration_min_s / 60 : fallback
      const hi = s.duration_max_s !== null ? s.duration_max_s / 60 : lo
      const tm = time(s)
      return {
        share: lo,
        rangeShare: hi > lo ? hi - lo : undefined,
        progress: s.hr_hi !== null ? Math.max(0.08, at(s.hr_hi, sc)) : EASY,
        tone: s.hr_lo !== null ? zoneTone(s.zone_index) : 'zone-1',
        open: s.duration_min_s === null || s.derived,
        label: [stepName(s), tm.main, s.hr_lo !== null ? `${t('plan.workout.pulse')} ${s.hr_lo}–${s.hr_hi}` : t('plan.workout.easy')].join(', '),
      }
    })
    const planMin = parts.reduce((a, p) => a + p.share + (p.rangeShare ?? 0), 0)
    const hr = trace?.hr_per_min ?? null
    const total = Math.max(planMin, hr ? hr.length : 0)
    const guides = w.zones
      .filter((z) => z.zone_index >= 1 && z.zone_index <= 3)
      .map((z) => ({ at: at(z.lo, sc), label: `Z${z.zone_index + 1}` }))
      .filter((g) => g.at > 0.02 && g.at < 0.98)
    const step = total > 100 ? 30 : 15
    const ticks: Array<{ at: number; label: string }> = []
    for (let m = 0; m <= total * 0.97; m += step) ticks.push({ at: m / total, label: m === 0 ? '0' : `${m}′` })

    let points: string | null = null
    let end: { x: number; y: number } | null = null
    if (hr && hr.length) {
      const pts: string[] = []
      for (let m = 0; m < hr.length; m++) {
        const bpm = hr[m]
        if (bpm === null || bpm === undefined) continue
        const x = ((m + 0.5) / total) * 100
        const y = at(bpm, sc)
        pts.push(`${x.toFixed(2)},${(100 - y * 100).toFixed(2)}`)
        end = { x: x / 100, y }
      }
      points = pts.length > 1 ? pts.join(' ') : null
    }
    const chosen = w.steps[selected] ?? w.steps[0]!
    const single = w.steps.length === 1
    return {
      parts,
      guides,
      ticks,
      spacer: total > planMin + 0.5 ? total - planMin : undefined,
      trace: points,
      end,
      name: single ? null : stepName(chosen),
      targets: targets(chosen),
    }
  }

  return { view }
}
