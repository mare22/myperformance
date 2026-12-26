<script setup lang="ts">
import { computed } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import type { Meal, PlanEntry, PlanSlotBlock } from '../../../api/nutrition'
import { MpBadge, MpCard, MpCardNote, MpRing, MpRingRow } from '../../../components/ui'
import { kcal } from '../../../lib/format'
import { MACROS, g, plannedLimit, plannedRingText, plannedText, signedKcal, usePlanWords } from './plan'

/**
 * One meal slot of the day on the meal plan: what is planned (the dish), a small ring of what was
 * eaten against what was planned, the macros as chips - and, by itself, what the user logged in
 * the diary with this slot. There is no button that confirms a meal; the card
 * only says the two numbers and their difference, never a grade. A tap opens the detail (eaten vs
 * planned per macro, the plan's lines, the logged foods).
 */
const props = defineProps<{ block: PlanSlotBlock; entries: PlanEntry[]; meals: Meal[]; next?: boolean; to: RouteLocationRaw }>()
const { t, slotName } = usePlanWords()

const p = computed(() => props.block.planned)
const e = computed(() => props.block.eaten)
const costed = computed(() => !!e.value && e.value.kcal !== null)
const floor = computed(() => !!e.value && e.value.pending > 0)
const limit = computed(() => plannedLimit(p.value))

const subtitle = computed(() => (props.entries.length ? props.entries.map((x) => x.title).join(' + ') : t('nutrition.plan.card.noPlan')))
const time = computed(() => props.entries.map((x) => x.time).find(Boolean)?.slice(0, 5))

const ring = computed(() => {
  const name = slotName(props.block.slot)
  if (costed.value) {
    const eaten = e.value!.kcal as number
    const lim = limit.value
    const over = lim !== null && lim > 0 && eaten > lim
    return {
      value: lim && lim > 0 ? Math.min(1, eaten / lim) : 0,
      over,
      floor: floor.value,
      display: (floor.value ? '≥' : '') + kcal(eaten),
      sub: p.value ? t('nutrition.plan.card.of', { kcal: plannedRingText(p.value) }) : 'kcal',
      label: p.value
        ? t(floor.value ? 'nutrition.plan.card.ringEatenFloor' : 'nutrition.plan.card.ringEaten', { slot: name, n: kcal(eaten), plan: plannedText(p.value) })
        : t('nutrition.plan.card.ringEatenNoPlan', { slot: name, n: kcal(eaten) }),
    }
  }
  return {
    value: null,
    display: p.value ? plannedRingText(p.value) : '',
    sub: p.value ? t('nutrition.plan.card.inPlan') : '',
    label: e.value ? t('nutrition.plan.card.ringPending', { slot: name }) : t('nutrition.plan.card.ringPlanned', { slot: name, plan: plannedText(p.value) }),
  }
})

/** the kcal line: "734 of 640 kcal eaten · +94" / "311 kcal planned" / "logged, waiting to be processed" */
const line = computed(() => {
  if (!e.value) return p.value ? t('nutrition.plan.card.planned', { kcal: plannedText(p.value) }) : ''
  if (!costed.value) return p.value ? t('nutrition.plan.card.pendingWithPlan', { kcal: plannedText(p.value) }) : t('nutrition.plan.card.pending')
  const eaten = (floor.value ? '≥ ' : '') + kcal(e.value.kcal)
  let delta: string | null = null
  if (props.block.delta) delta = signedKcal(props.block.delta.kcal)
  else if (props.block.delta_kcal_range) {
    const [lo, hi] = props.block.delta_kcal_range
    delta = lo > 0 || hi < 0 ? `${signedKcal(lo)} … ${signedKcal(hi)}` : t('nutrition.plan.card.inRange')
  }
  const text = p.value ? t('nutrition.plan.card.eatenOf', { kcal: eaten, plan: plannedText(p.value) }) : t('nutrition.plan.card.eaten', { kcal: eaten })
  return delta ? `${text} · ${delta}` : text
})

/** what was logged in this slot, by name (the comparison is the point of the page) */
const logged = computed(() => {
  if (!props.meals.length) return null
  const names: string[] = []
  for (const m of props.meals) {
    if (!m.items.length) names.push(m.sentence.trim() ? t('nutrition.plan.quoted', { text: m.sentence }) : t('nutrition.photos.mealName'))
    else for (const it of m.items) names.push(it.name || t('nutrition.plan.quickName'))
  }
  const shown = names.slice(0, 3).join(' · ')
  return names.length > 3 ? `${shown} ${t('nutrition.plan.card.more', { n: names.length - 3 })}` : shown
})

/** the plan's own words when nothing is eaten yet: "portion 2 of 5" */
const info = computed(() => {
  if (e.value || props.entries.length !== 1) return null
  const x = props.entries[0]!
  return x.portion ? t('nutrition.plan.portion', { n: x.portion.n, of: x.portion.of }) : null
})

const chips = computed(() =>
  MACROS.map((m) => {
    const got = costed.value && !floor.value && e.value?.macros ? e.value.macros[m.key] : null
    const plan = p.value?.macros && p.value.macros_missing === 0 ? p.value.macros[m.key] : null
    if (got === null && plan === null) return null
    const short = t(`nutrition.plan.short.${m.short}`)
    let text: string
    if (got !== null) text = plan !== null ? `${short} ${g(got)} / ${g(plan)} g` : `${short} ${g(got)} g`
    else if (!e.value) text = `${short} ${g(plan)} g`
    else text = `${short} — / ${g(plan)} g`
    return { key: m.key, tone: m.tone, text }
  }).filter((c): c is { key: (typeof MACROS)[number]['key']; tone: (typeof MACROS)[number]['tone']; text: string } => c !== null),
)
</script>

<template>
  <MpCard :title="slotName(block.slot)" :subtitle="subtitle" :window="time" icon="duotone-fork-knife" tone="kcal" :to="to">
    <template v-if="next" #header-end><MpBadge tone="accent" size="sm">{{ t('nutrition.plan.card.next') }}</MpBadge></template>
    <MpRingRow>
      <MpRing size="md" tone="kcal" :value="ring.value" :display="ring.display" :sub="ring.sub" :label="ring.label" :over="ring.over" :floor="ring.floor" />
      <template #text>
        <MpCardNote v-if="line">{{ line }}</MpCardNote>
        <MpCardNote v-if="logged">{{ t('nutrition.plan.card.logged', { names: logged }) }}</MpCardNote>
        <MpCardNote v-else-if="info">{{ info }}</MpCardNote>
        <div v-if="chips.length" class="flex flex-wrap gap-1">
          <MpBadge v-for="c in chips" :key="c.key" :tone="c.tone">{{ c.text }}</MpBadge>
        </div>
      </template>
    </MpRingRow>
  </MpCard>
</template>
