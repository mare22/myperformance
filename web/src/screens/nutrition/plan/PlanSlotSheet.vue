<script setup lang="ts">
import { computed } from 'vue'
import type { Meal, MealSlot, PlanDay, PlanEntry } from '../../../api/nutrition'
import { MpAlert, MpButton, MpEmpty, MpList, MpMacro, MpMacroList, MpRow, MpSheet } from '../../../components/ui'
import { dateWeekday, grams, isMissing, kcal, num } from '../../../lib/format'
import { usePantryWords } from '../pantry/pantry'
import { MACROS, capital, g, plannedLimit, plannedText, signedKcal, usePlanWords } from './plan'

/**
 * The detail of one meal slot (a tap on its card): eaten against planned per figure - kcal and the
 * three macros, each a bar against the plan with the difference in words - then the plan's lines
 * and what the user logged in the diary with this slot. Lines can be added or taken out of a day that is
 * not over; nothing here confirms a meal.
 */
const props = defineProps<{ day: PlanDay | null; slot: MealSlot | null; canEdit: boolean }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ add: [slot: MealSlot]; remove: [entry: PlanEntry] }>()
const { t, slotName, entryInfo } = usePlanWords()
const words = usePantryWords()

const block = computed(() => props.day?.slots.find((s) => s.slot === props.slot) ?? null)
const entries = computed(() => (props.day?.entries ?? []).filter((x) => block.value?.planned?.entries.includes(x.id)))
const meals = computed<Meal[]>(() => (props.day?.meals ?? []).filter((m) => block.value?.eaten?.meals.includes(m.id)))
const title = computed(() => slotName(props.slot))
const subtitle = computed(() => (props.day ? capital(dateWeekday(props.day.date)) : ''))

const rows = computed(() => {
  const b = block.value
  if (!b) return []
  const p = b.planned
  const e = b.eaten
  const floor = !!e && e.pending > 0
  const out: Array<{ key: string; tone: 'kcal' | 'protein' | 'carbs' | 'fat'; label: string; value: string | null; goal?: string; progress: number; over: boolean; floor: boolean; note?: string }> = []
  const limit = plannedLimit(p)
  const eatenKcal = e?.kcal ?? null
  let kcalNote: string | undefined
  if (b.delta) kcalNote = t('nutrition.plan.sheet.diff', { d: signedKcal(b.delta.kcal), unit: 'kcal' })
  else if (b.delta_kcal_range) kcalNote = t('nutrition.plan.sheet.diffRange', { lo: signedKcal(b.delta_kcal_range[0]), hi: signedKcal(b.delta_kcal_range[1]) })
  else if (floor) kcalNote = t('nutrition.plan.sheet.floor')
  else if (!e) kcalNote = t('nutrition.plan.sheet.nothingYet')
  out.push({
    key: 'kcal',
    tone: 'kcal',
    label: t('nutrition.plan.sheet.kcal'),
    value: eatenKcal === null ? null : (floor ? '≥ ' : '') + kcal(eatenKcal),
    goal: p ? `/ ${plannedText(p)} kcal` : ' kcal',
    progress: eatenKcal !== null && limit ? eatenKcal / limit : 0,
    over: eatenKcal !== null && limit !== null && eatenKcal > limit,
    floor: floor && eatenKcal !== null,
    note: kcalNote,
  })
  for (const m of MACROS) {
    const got = e?.macros ? e.macros[m.key] : null
    const plan = p?.macros && p.macros_missing === 0 ? p.macros[m.key] : null
    const d = b.delta?.macros ? b.delta.macros[m.key] : null
    out.push({
      key: m.key,
      tone: m.tone,
      label: t(`nutrition.plan.macro.${m.short}`),
      value: got === null ? null : grams(got),
      goal: plan === null ? ' g' : `/ ${g(plan)} g`,
      progress: got !== null && plan ? got / plan : 0,
      over: got !== null && plan !== null && got > plan,
      floor: false,
      note: d !== null && d !== undefined ? t('nutrition.plan.sheet.diff', { d: signedKcal(d), unit: 'g' }) : undefined,
    })
  }
  return out
})

const planMissing = computed(() => (block.value?.planned?.macros_missing ?? 0) > 0)

function entryKcal(x: PlanEntry): string {
  const k = plannedText(x)
  return isMissing(k) ? t('nutrition.plan.sheet.notCosted') : `${k} kcal`
}
function entrySub(x: PlanEntry): string {
  return [entryKcal(x), entryInfo(x), x.unresolved.length ? t('nutrition.plan.sheet.unresolved', { n: x.unresolved.length }, x.unresolved.length) : '']
    .filter(Boolean)
    .join(' · ')
}

const logged = computed(() => {
  const out: Array<{ key: string; title: string; sub: string; kcal: string | null }> = []
  for (const m of meals.value) {
    if (!m.items.length) {
      out.push({ key: `m${m.id}`, title: m.sentence.trim() ? t('nutrition.plan.quoted', { text: m.sentence }) : t('nutrition.photos.mealName'), sub: m.status === 'needs_input' ? t('nutrition.plan.sheet.needsInput') : t('nutrition.plan.sheet.waiting'), kcal: null })
      continue
    }
    for (const it of m.items) {
      const amount = it.kind === 'recipe' ? t('nutrition.plan.servings', { n: num(it.servings ?? 1, 1) }, 2) : it.amount !== null && it.unit ? `${num(it.amount, Number.isInteger(it.amount) ? 0 : 1)} ${words.unit(it.unit)}` : it.grams !== null ? `${grams(it.grams)} g` : ''
      out.push({ key: `i${it.id}`, title: it.name || t('nutrition.plan.quickName'), sub: [amount, m.time?.slice(0, 5)].filter(Boolean).join(' · '), kcal: kcal(it.kcal) })
    }
  }
  return out
})
</script>

<template>
  <MpSheet v-model:open="open" :title="title" :subtitle="subtitle" icon="duotone-fork-knife" tone="kcal">
    <div v-if="block" class="flex flex-col gap-5">
      <MpMacroList>
        <MpMacro v-for="r in rows" :key="r.key" :tone="r.tone" :label="r.label" :value="r.value" :goal="r.goal" :progress="r.progress" :over="r.over" :floor="r.floor" :note="r.note" />
      </MpMacroList>

      <MpList :title="t('nutrition.plan.sheet.planned')" :count="entries.length ? entries.length : undefined">
        <MpRow v-for="x in entries" :key="x.id" size="sm" :title="x.title" :sub="entrySub(x)">
          <template v-if="canEdit" #trailing>
            <MpButton variant="ghost" size="sm" icon="regular-trash" :label="t('nutrition.plan.sheet.remove', { name: x.title })" @click="emit('remove', x)" />
          </template>
        </MpRow>
        <MpEmpty v-if="!entries.length" size="sm" icon="duotone-calendar-dots" tone="kcal" :title="t('nutrition.plan.sheet.noPlan')" />
      </MpList>
      <MpAlert v-if="planMissing" tone="info" variant="compact" :text="t('nutrition.plan.sheet.macrosMissing')" />

      <MpList :title="t('nutrition.plan.sheet.logged')" :count="logged.length ? logged.length : undefined">
        <MpRow v-for="r in logged" :key="r.key" size="sm" :title="r.title" :sub="r.sub" :trailing="r.kcal" trailing-unit="kcal" />
        <MpEmpty v-if="!logged.length" size="sm" icon="duotone-notebook" tone="kcal" :title="t('nutrition.plan.sheet.nothingLogged')" :text="t('nutrition.plan.sheet.nothingLoggedText')" />
      </MpList>
    </div>
    <template #footer>
      <MpButton v-if="canEdit && slot" variant="secondary" icon="regular-plus" @click="emit('add', slot)">{{ t('nutrition.plan.sheet.add') }}</MpButton>
      <MpButton variant="primary" icon="regular-notebook" :to="day && !day.is_today ? { name: 'nutrition-day', params: { date: day.date } } : { name: 'nutrition' }">{{ t('nutrition.plan.sheet.toDiary') }}</MpButton>
    </template>
  </MpSheet>
</template>
