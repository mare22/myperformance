<script setup lang="ts">
import { computed } from 'vue'
import type { PlanCooking } from '../../../api/nutrition'
import { MpAlert, MpBadge, MpCard, MpCardNote } from '../../../components/ui'
import { dateWeekday, num } from '../../../lib/format'
import { capital, usePlanWords } from './plan'

/**
 * One cooking of the week (Kuvanje): when, what, how many portions, which day and meal eats each
 * one (a frozen portion says so), how long the fridge keeps it and what the payload warns about.
 * "Is there a portion for Thursday" is answered by looking, not by counting.
 */
const props = defineProps<{ cook: PlanCooking }>()
const { t, slotName, servings } = usePlanWords()

const subtitle = computed(() => `${capital(dateWeekday(props.cook.date))} · ${t('nutrition.plan.cook.portions', { n: num(props.cook.servings, Number.isInteger(props.cook.servings) ? 0 : 1) }, props.cook.servings === 1 ? 1 : props.cook.servings < 5 ? 2 : 5)}`)

const portions = computed(() => {
  const out = props.cook.portions.map((p) => ({
    key: `e${p.entry_id}`,
    text: `${capital(dateWeekday(p.date))} · ${slotName(p.slot)}${p.servings !== 1 ? ` · ${servings(p.servings)}` : ''}`,
    icon: p.frozen ? ('regular-snowflake' as const) : p.status === 'eaten' ? ('bold-check' as const) : undefined,
    tone: p.frozen ? ('info' as const) : p.status === 'eaten' ? ('kcal' as const) : undefined,
    label: [p.frozen ? t('nutrition.plan.cook.frozen') : null, p.status === 'eaten' ? t('nutrition.plan.cook.eaten') : null].filter(Boolean).join(', '),
  }))
  const spare = Math.max(0, Math.ceil(props.cook.unallocated - 1e-9))
  for (let i = 0; i < spare; i++) out.push({ key: `s${i}`, text: t('nutrition.plan.cook.spare'), icon: undefined, tone: undefined, label: '' })
  return out
})

const shelf = computed(() => {
  const c = props.cook
  const parts = [c.fridge_until ? t('nutrition.plan.cook.fridgeUntil', { date: dateWeekday(c.fridge_until) }) : t('nutrition.plan.cook.fridgeUnknown')]
  if (c.unallocated > 0) parts.push(t('nutrition.plan.cook.unallocated', { n: num(c.unallocated, Number.isInteger(c.unallocated) ? 0 : 1) }, c.unallocated === 1 ? 1 : c.unallocated < 5 ? 2 : 5))
  return parts.join(' · ')
})

const warnings = computed(() =>
  props.cook.warnings.map((w, i) => ({
    key: `${w.code}-${i}`,
    text: t(`nutrition.plan.cook.warning.${w.code}`, {
      date: w.fridge_until ? dateWeekday(w.fridge_until) : '',
      n: w.allocated !== undefined ? num(w.allocated, 1) : '',
      of: w.servings !== undefined ? num(w.servings, 1) : '',
    }),
  })),
)
</script>

<template>
  <MpCard :title="cook.name" :subtitle="subtitle" icon="duotone-cooking-pot" tone="kcal">
    <div class="flex flex-wrap gap-1" role="list" :aria-label="t('nutrition.plan.cook.portionsLabel')">
      <span v-for="p in portions" :key="p.key" role="listitem" :aria-label="p.label ? `${p.text}: ${p.label}` : p.text">
        <MpBadge :tone="p.tone" :icon="p.icon" :variant="p.tone ? undefined : 'outline'">{{ p.text }}</MpBadge>
      </span>
    </div>
    <MpCardNote>{{ shelf }}</MpCardNote>
    <MpAlert v-for="w in warnings" :key="w.key" tone="watch" variant="compact" :text="w.text" />
  </MpCard>
</template>
