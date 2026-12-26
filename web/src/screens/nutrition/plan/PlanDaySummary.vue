<script setup lang="ts">
import { computed } from 'vue'
import type { DiaryPayload, MacroLine, PlanDay } from '../../../api/nutrition'
import { MpCard, MpEnergy, MpMacro, MpMacroList, MpSkeleton } from '../../../components/ui'
import { grams, kcal } from '../../../lib/format'
import { MACROS, dayPlannedText, usePlanWords } from './plan'

/**
 * The day on the meal plan, as the diary draws it: Goal − Food + Exercise =
 * Remaining with the ring, then protein, carbs and fat in three columns against the goal - with the
 * plan as a hairline across the ring and each bar. The numbers are the day's diary
 * (DiaryPayload: the same equation, the same floor and over), the hairlines the plan's day. A day
 * still ahead has nothing eaten: it shows what the plan holds against the base goal instead.
 * Over is the same hue hatched, a waiting meal makes it a floor ("≥") - never red.
 */
const props = defineProps<{ day: PlanDay; diary: DiaryPayload | undefined; window: string; wide?: boolean }>()
const emit = defineEmits<{ info: [kind: 'energy' | 'macros'] }>()
const { t } = usePlanWords()

const MINUS = '−'
const future = computed(() => props.day.is_future)
const hasPlan = computed(() => props.day.entries.length > 0)
const floor = computed(() => !!props.diary?.energy.food_floor)

/** where the plan sits against the day's goal (with training), 0-1 */
const ringPlan = computed(() => {
  const total = props.diary?.energy.total_goal_kcal ?? props.day.goal_kcal ?? props.day.base_kcal
  const planned = props.day.planned_kcal
  return hasPlan.value && planned !== null && total ? planned / total : null
})

const ring = computed(() => {
  const d = props.diary
  if (future.value) {
    const goal = d?.energy.goal_kcal ?? props.day.base_kcal
    const planned = props.day.planned_kcal
    if (planned === null || !goal) return { value: null, display: '', sub: '', label: t('nutrition.plan.day.ringNoPlan') }
    const over = planned > goal
    return {
      value: Math.min(1, planned / goal),
      over,
      display: kcal(planned),
      sub: t('nutrition.plan.day.inPlan'),
      label: t('nutrition.plan.day.ringFuture', { n: kcal(planned), goal: kcal(goal) }),
    }
  }
  if (!d) return { value: null, display: '', sub: '', label: '' }
  const en = d.energy
  const total = en.total_goal_kcal
  if (total === null || en.goal_kcal === null) return { value: null, display: '', sub: '', label: t('nutrition.plan.day.ringNoGoal'), plan: ringPlan.value }
  if (en.food_kcal === null) return { value: null, display: '', sub: '', label: t('nutrition.plan.day.ringNothing', { goal: kcal(total) }), plan: ringPlan.value }
  const remaining = en.remaining_kcal ?? total - en.food_kcal
  if (en.over) {
    return { value: 1, over: true, floor: floor.value, plan: ringPlan.value, display: kcal(Math.abs(remaining)), sub: t('nutrition.plan.day.over'), label: t('nutrition.plan.day.overLabel', { n: kcal(Math.abs(remaining)) }) }
  }
  return {
    value: total > 0 ? en.food_kcal / total : 0,
    floor: floor.value,
    plan: ringPlan.value,
    display: kcal(remaining),
    sub: floor.value ? t('nutrition.plan.day.leftAtMost') : t('nutrition.plan.day.left'),
    label: t(floor.value ? 'nutrition.plan.day.leftAtMostLabel' : 'nutrition.plan.day.leftLabel', { n: kcal(remaining) }),
  }
})

const terms = computed(() => {
  const d = props.diary
  if (future.value) {
    const goal = d?.energy.goal_kcal ?? props.day.base_kcal
    const planned = props.day.planned_kcal
    const plannedText = dayPlannedText(props.day)
    const le = props.day.planned_kcal_partial ? '≤ ' : props.day.planned_kcal_range ? '~' : ''
    return [
      { value: goal === null ? '—' : kcal(goal), label: t('nutrition.plan.day.goal') },
      { value: plannedText === null ? '—' : `${MINUS} ${plannedText}`, label: t('nutrition.plan.day.plan') },
      { value: goal === null || planned === null ? '—' : planned > goal ? `= ${MINUS}${kcal(planned - goal)}` : `= ${le}${kcal(goal - planned)}`, label: t('nutrition.plan.day.remaining'), tone: 'kcal' as const },
    ]
  }
  if (!d) return []
  const en = d.energy
  const food = en.food_kcal === null ? '—' : `${MINUS} ${floor.value ? '≥ ' : ''}${kcal(en.food_kcal)}`
  const ex = en.exercise_kcal === null ? '—' : `+ ${kcal(en.exercise_kcal)}`
  let left = '—'
  if (en.remaining_kcal !== null) {
    const r = en.remaining_kcal
    left = r < 0 ? `= ${MINUS}${kcal(Math.abs(r))}` : `= ${floor.value ? '≤ ' : ''}${kcal(r)}`
  }
  return [
    { value: en.goal_kcal === null ? '—' : kcal(en.goal_kcal), label: t('nutrition.plan.day.goal') },
    { value: food, label: t('nutrition.plan.day.food') },
    { value: ex, label: t('nutrition.plan.day.exercise'), tone: 'volume' as const },
    { value: left, label: t('nutrition.plan.day.remaining'), tone: 'kcal' as const },
  ]
})

const note = computed(() => {
  const parts: string[] = []
  const day = props.day
  const plannedDay = dayPlannedText(day)
  if (hasPlan.value && plannedDay !== null) {
    parts.push(future.value ? t('nutrition.plan.day.noteFuture', { kcal: plannedDay }) : t('nutrition.plan.day.notePlan', { kcal: plannedDay }))
  } else if (!hasPlan.value) parts.push(t('nutrition.plan.day.noteNoPlan'))
  if (future.value) parts.push(t('nutrition.plan.day.noteTraining'))
  const en = props.diary?.energy
  if (en && !future.value) {
    if (en.goal_source === 'athlete' && en.goal_kcal !== null) parts.push(t('nutrition.plan.day.goalOwn'))
    else if (en.goal_kcal !== null && en.goal_low !== null && en.goal_high !== null && en.goal_low !== en.goal_high)
      parts.push(t('nutrition.plan.day.goalRange', { low: kcal(en.goal_low), high: kcal(en.goal_high) }))
    // goal_kcal already holds the adjustment: name it, so "your base" is not read as the 2,200
    const adj = props.diary?.goal.adjustment_kcal ?? 0
    if (en.goal_kcal !== null && adj) parts.push(t('nutrition.diary.energy.noteAdjust', { kcal: (adj > 0 ? '+' : MINUS) + kcal(Math.abs(adj)) }))
  }
  return parts.join(' · ')
})

const macros = computed(() =>
  MACROS.map((m) => {
    const label = t(`nutrition.plan.macro.${m.short}`)
    const planned = props.day.planned_macros?.[m.key] ?? null
    const planOk = hasPlan.value && props.day.planned_macros_missing === 0 && planned !== null
    if (future.value) {
      const goal = props.day.macro_targets?.[m.key] ?? props.diary?.macros[m.key].goal ?? null
      const value = planOk ? planned : null
      return {
        key: m.key,
        tone: m.tone,
        label,
        value: value === null ? null : grams(value),
        goal: goal === null ? (value === null ? undefined : ' g') : `/ ${grams(goal)} g`,
        progress: value !== null && goal ? value / goal : 0,
        over: value !== null && goal !== null && value > goal,
        floor: false,
        plan: undefined as number | undefined,
        note: value === null ? undefined : t('nutrition.plan.day.inPlan'),
      }
    }
    const line: MacroLine | undefined = props.diary?.macros[m.key]
    const eaten = line?.eaten ?? null
    const goal = line?.goal ?? null
    const fl = !!line?.floor && eaten !== null
    let note: string | undefined
    if (eaten !== null && goal === null) note = t('nutrition.plan.day.noMacroGoal')
    else if (line?.over && eaten !== null && goal !== null) note = t('nutrition.plan.day.macroOver', { g: grams(eaten - goal) })
    else if (line?.remaining !== null && line?.remaining !== undefined) note = t(fl ? 'nutrition.plan.day.macroLeftAtMost' : 'nutrition.plan.day.macroLeft', { g: grams(line.remaining) })
    return {
      key: m.key,
      tone: m.tone,
      label,
      value: eaten === null ? null : (fl ? '≥ ' : '') + grams(eaten),
      goal: goal === null ? (eaten === null ? undefined : ' g') : `/ ${grams(goal)} g`,
      progress: eaten !== null && goal ? eaten / goal : 0,
      over: !!line?.over,
      floor: fl,
      plan: planOk && goal ? Math.min(1, (planned as number) / goal) : undefined,
      note,
    }
  }),
)
</script>

<template>
  <template v-if="!diary && !future">
    <MpCard :title="t('nutrition.plan.day.energyTitle')" icon="duotone-fire" tone="kcal" state="loading">
      <div class="flex flex-col gap-3" aria-busy="true"><MpSkeleton shape="num" /><MpSkeleton shape="text" /></div>
    </MpCard>
  </template>
  <template v-else>
    <MpCard :title="t('nutrition.plan.day.energyTitle')" :window="window" icon="duotone-fire" tone="kcal" :info="t('nutrition.plan.day.energyInfo')" @info="emit('info', 'energy')">
      <MpEnergy :ring="ring" :terms="terms" :note="note" :ring-size="wide ? 'lg' : 'md'" />
    </MpCard>
    <MpCard :title="t('nutrition.plan.day.macrosTitle')" :window="window" icon="duotone-chart-pie-slice" tone="protein" :info="t('nutrition.plan.day.macrosInfo')" @info="emit('info', 'macros')">
      <MpMacroList cols>
        <MpMacro
          v-for="m in macros"
          :key="m.key"
          :tone="m.tone"
          :label="m.label"
          :value="m.value"
          :goal="m.goal"
          :progress="m.progress"
          :over="m.over"
          :floor="m.floor"
          :plan="m.plan"
          :note="m.note"
        />
      </MpMacroList>
    </MpCard>
  </template>
</template>
