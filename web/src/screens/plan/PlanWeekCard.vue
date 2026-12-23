<script setup lang="ts">
import { computed } from 'vue'
import { Translation } from 'vue-i18n'
import type { PlanSession, PlanWeek } from '../../api/plans'
import { MpBadge, MpBand, MpButton, MpCard, MpCardNote, MpWeekstrip, MpWeekstripHead, type Tone, type WeekDay } from '../../components/ui'
import { dateSpan, distance, num } from '../../lib/format'
import { kindTone, plannedKm, stripDays, usePlanWords, weekNotes } from './plan'

/**
 * "Ova nedelja" (theme tpl-plan): the week's running km against the plan's, the week strip with
 * planned against done per day (tap a day: its sessions in full), the week's one-line purpose, the
 * counts ("4 od 6 urađeno", then what moved, was skipped, is not done or not synced yet - only the
 * ones that happened; never a percentage), the week's load against the plan's band (a position,
 * said once the week is over, never a verdict), and the notes behind a tap.
 */
const props = defineProps<{ week: PlanWeek; current: boolean; selected: string | null }>()
const emit = defineEmits<{ select: [date: string]; info: []; notes: [] }>()
const w = usePlanWords()
const { t } = w

const byId = computed(() => new Map<number, PlanSession>(props.week.sessions.map((s) => [s.id, s])))
const days = computed<WeekDay[]>(() => stripDays(props.week, props.selected, byId.value))
const kind = computed(() => w.kind(props.week.kind))
const title = computed(() => (props.current ? t('plan.thisWeek') : t('plan.week', { n: props.week.week_index })))
const c = computed(() => props.week.counts)
const windowText = computed(() =>
  props.week.state === 'future' ? t('plan.sessionsPlanned', { n: c.value.training }, c.value.training) : t('plan.counts', { done: num(c.value.done), of: num(c.value.training) }),
)

const head = computed(() => {
  const a = props.week.actual
  const plannedM = props.week.planned.run_distance_max_m
  if (!a || a.run_distance_m === null) return null
  return {
    total: distance(a.run_distance_m),
    goal: plannedM !== null ? plannedKm(plannedM) : undefined,
    progress: plannedM ? Math.min(1, a.run_distance_m / plannedM) : undefined,
  }
})
/** A week not started: what the plan asks of it, in words. */
const plannedLine = computed(() => {
  if (props.week.actual) return null
  const p = props.week.planned
  const parts: string[] = []
  if (p.run_distance_max_m !== null) parts.push(t('plan.weekPlan.km', { v: plannedKm(p.run_distance_max_m) }))
  if (p.load !== null) parts.push(p.load_partial ? t('plan.weekPlan.loadFloor', { v: num(p.load, 0) }) : t('plan.weekPlan.load', { v: num(p.load, 0) }))
  return parts.join(' · ') || null
})

/** Only the counts that happened, as words beside numbers. */
const chips = computed(() => {
  const k = c.value
  const out: { key: string; text: string; tone?: Tone }[] = []
  const add = (key: keyof typeof k, tone?: Tone) => {
    const n = k[key]
    if (typeof n === 'number' && n > 0) out.push({ key, text: t(`plan.count.${key}`, { n: num(n) }, n), tone })
  }
  add('moved', 'info')
  add('skipped')
  add('missed')
  add('unknown', 'info')
  add('training_open')
  if (props.week.state !== 'past') add('training_pending')
  add('deviation')
  // moved by hand into another week: out of this week's counts, said here (per week it went to)
  const out_ = new Map<number | null, number>()
  for (const m of props.week.moved_out ?? []) out_.set(m.to_week_index, (out_.get(m.to_week_index) ?? 0) + 1)
  for (const [week, n] of out_)
    out.push({ key: `moved_out_${week ?? 'none'}`, tone: 'info', text: week === null ? t('plan.count.moved_out_plain', { n: num(n) }, n) : t('plan.count.moved_out', { n: num(n), week: num(week) }, n) })
  if (props.week.unplanned.length) out.push({ key: 'unplanned', text: t('plan.count.unplanned', { n: num(props.week.unplanned.length) }, props.week.unplanned.length) })
  return out
})

/** The week's load against the plan's band: a position on a track, said in words. */
const band = computed(() => {
  const lt = props.week.load_target
  if (lt.min === null || lt.max === null) return null
  const actual = lt.actual
  const scale = Math.max(lt.max * 1.25, actual ?? 0) || 1
  const planned = lt.planned_partial ? t('plan.load.planFloor', { lo: num(lt.min, 0), hi: num(lt.max, 0) }) : t('plan.load.plan', { lo: num(lt.min, 0), hi: num(lt.max, 0) })
  let where: string
  if (lt.position) where = t(`plan.load.position.${lt.position}`)
  else if (props.week.ratio_suppressed_reason) where = t(`plan.load.suppressed.${props.week.ratio_suppressed_reason}`)
  else where = ''
  const now = actual !== null ? t('plan.load.actual', { v: num(actual, 0) }) : t('plan.load.none')
  return {
    low: lt.min / scale,
    high: lt.max / scale,
    value: actual !== null ? Math.min(1, actual / scale) : null,
    end: num(scale, 0),
    note: [now, where].filter(Boolean).join(' · '),
    label: `${t('plan.load.title')}: ${now}, ${planned}`,
    planned,
  }
})
const notes = computed(() => weekNotes(props.week))
const range = computed(() => dateSpan(props.week.start_date, props.week.end_date))
</script>

<template>
  <MpCard :variant="current ? 'hero' : undefined" :title="title" :window="windowText" icon="duotone-path" tone="volume" :info="t('plan.info.counts.label')" @info="emit('info')">
    <div class="flex flex-col gap-3">
      <div class="flex flex-wrap items-center gap-2">
        <MpBadge v-if="kind" size="sm" :tone="kindTone(week.kind)">{{ kind }}</MpBadge>
        <MpBadge size="sm" variant="outline">{{ range }}</MpBadge>
        <MpBadge v-if="c.key_planned" size="sm" variant="outline">{{ t('plan.count.key', { done: num(c.key_done), of: num(c.key_planned) }) }}</MpBadge>
      </div>
      <MpWeekstripHead v-if="head" :total="head.total" unit="km" :goal="head.goal" :progress="head.progress" />
      <MpCardNote v-else-if="plannedLine">{{ plannedLine }}</MpCardNote>
      <MpWeekstrip :days="days" :label="t('plan.stripLabel')" @select="(d) => emit('select', d.key)" />
      <MpCardNote v-if="week.purpose">
        <Translation keypath="plan.purpose" scope="global"><template #purpose><strong>{{ week.purpose }}</strong></template></Translation>
      </MpCardNote>
      <div v-if="chips.length" class="flex flex-wrap gap-2">
        <MpBadge v-for="chip in chips" :key="chip.key" size="sm" :tone="chip.tone">{{ chip.text }}</MpBadge>
      </div>
      <MpBand v-if="band" :low="band.low" :high="band.high" :value="band.value" start="0" :end="band.end" :note="band.note" :label="band.label" tone="fatigue" />
      <MpCardNote v-if="band">{{ t('plan.load.title') }} · {{ band.planned }}</MpCardNote>
      <div v-if="notes" class="flex">
        <MpButton variant="ghost" size="sm" icon="regular-notebook" @click="emit('notes')">{{ t('plan.notes.week') }}</MpButton>
      </div>
    </div>
  </MpCard>
</template>
