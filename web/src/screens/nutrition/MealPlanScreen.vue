<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter, type LocationQueryRaw } from 'vue-router'
import {
  useAddPlanEntryMutation,
  useDeletePlanEntryMutation,
  useDiaryQuery,
  useMealPlanQuery,
  type MealSlot,
  type PlanEntry,
  type PlanEntryBody,
} from '../../api/nutrition'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpCardNote,
  MpDaystrip,
  MpEmpty,
  MpInfoSheet,
  MpSection,
  MpSegmented,
  MpSheet,
  MpSkeleton,
  MpTopbar,
  MpTopbarButton,
  type Tone,
} from '../../components/ui'
import { PageDashboard } from '../../layouts/templates'
import { date as fmtDate, dateFull, num, toDate, weekday } from '../../lib/format'
import { toast } from '../../lib/toast'
import { DESKTOP, useMedia } from '../training/useMedia'
import NutritionTabs from './NutritionTabs.vue'
import PlanCookCard from './plan/PlanCookCard.vue'
import PlanDaySummary from './plan/PlanDaySummary.vue'
import PlanEntrySheet from './plan/PlanEntrySheet.vue'
import PlanSlotCard from './plan/PlanSlotCard.vue'
import PlanSlotSheet from './plan/PlanSlotSheet.vue'
import PlanTomorrowCard from './plan/PlanTomorrowCard.vue'
import PlanWeekCard from './plan/PlanWeekCard.vue'
import PlanWishes from './plan/PlanWishes.vue'
import { capital, shiftWeek, usePlanWords, weekRange } from './plan/plan'
import ProposalsSection from '../ai/ProposalsSection.vue'

/**
 * Plan ishrane (`/ishrana/plan`; MealPlanPayload): it opens on today - the day as Dnevnik
 * draws it with the plan as a hairline
 * on the ring and each bar, then one card per meal (the dish, a small ring of eaten against
 * planned, macro chips; detail on tap), then tomorrow. Nothing here confirms a meal: what is logged
 * in Dnevnik with a slot shows under the planned meal by itself. Nedelja and Kuvanje (with the wish
 * list) are one tap away (`?view=`) and sit in the side column from 1024 px. Any week is
 * reachable (‹ › in the top bar, `?week=` any day of it, `?day=` the day open in it); a week with no
 * plan is the plain food log, never an error. Statuses are counts only, never a percentage.
 */
const { t, slotName } = usePlanWords()
const route = useRoute()
const router = useRouter()
const wide = useMedia(DESKTOP)

const qs = (key: string) => (typeof route.query[key] === 'string' ? (route.query[key] as string) : null)
const weekParam = computed(() => qs('week'))
const query = useMealPlanQuery(weekParam)
const plan = computed(() => query.data.value)

type View = 'dan' | 'nedelja' | 'kuvanje'
const VIEWS: View[] = ['dan', 'nedelja', 'kuvanje']
const view = computed<View>(() => (VIEWS as string[]).includes(qs('view') ?? '') ? (qs('view') as View) : 'dan')

function replace(patch: Record<string, string | null | undefined>): void {
  const next: LocationQueryRaw = { ...route.query }
  for (const [k, v] of Object.entries(patch)) {
    if (v === null || v === undefined) delete next[k]
    else next[k] = v
  }
  void router.replace({ query: next })
}

/** the day open in the week: `?day=` inside it, else today in this week, else the day asked for */
const selected = computed(() => {
  const p = plan.value
  if (!p) return null
  const day = qs('day')
  if (day && day >= p.week_start && day <= p.week_end) return day
  if (!weekParam.value && p.is_current_week) return p.today
  return p.date >= p.week_start && p.date <= p.week_end ? p.date : p.week_start
})
const day = computed(() => plan.value?.days.find((d) => d.date === selected.value) ?? null)
const dayIndex = computed(() => plan.value?.days.findIndex((d) => d.date === selected.value) ?? -1)
/** on the week's last day, tomorrow is in the next week: read it only then (Sunday is when the user looks ahead) */
const lastDay = computed(() => !!plan.value && dayIndex.value === plan.value.days.length - 1)
const nextWeekQuery = useMealPlanQuery(() => plan.value?.next_week ?? null, () => lastDay.value && !!plan.value)
const nextDay = computed(() => {
  if (dayIndex.value < 0) return null
  if (!lastDay.value) return plan.value?.days[dayIndex.value + 1] ?? null
  return nextWeekQuery.data.value?.days[0] ?? null
})
const tomorrowTo = computed(() => {
  const d = nextDay.value
  if (!d) return {}
  return lastDay.value ? { query: { ...route.query, week: d.date, day: undefined, meal: undefined } } : { query: { ...route.query, day: d.date, meal: undefined } }
})

/** the selected day's diary: the same equation Dnevnik draws (today shares Dnevnik's cache) */
const diaryDate = computed(() => (!selected.value || selected.value === plan.value?.today ? null : selected.value))
const diaryQuery = useDiaryQuery(diaryDate)
const diary = computed(() => {
  const d = diaryQuery.data.value
  return d && d.date === (selected.value ?? d.date) ? d : undefined
})

// ---- navigation --------------------------------------------------------------------------------

function stepWeek(by: number): void {
  if (!selected.value) return
  replace({ week: shiftWeek(selected.value, by), day: null, meal: null })
}
function toToday(): void {
  replace({ week: null, day: null, meal: null })
}
function selectDay(date: string): void {
  const p = plan.value
  if (!p) return
  const plain = date === p.today && !weekParam.value
  replace({ day: plain ? null : date, meal: null, view: wide.value ? qs('view') : null })
}
const onToday = computed(() => !!plan.value && plan.value.is_current_week && selected.value === plan.value.today)

/** ← → move a day (across into the next week at its edge) on a keyboard, as Dnevnik does */
function stepDay(by: number): void {
  const p = plan.value
  if (!p || !selected.value) return
  const target = shiftDays(selected.value, by)
  if (target >= p.week_start && target <= p.week_end) selectDay(target)
  else replace({ week: target, day: null, meal: null })
}
function onKey(event: KeyboardEvent): void {
  const el = event.target as HTMLElement | null
  if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey) return
  if (document.querySelector('.mp-sheet, .mp-modal, .mp-drawer')) return
  if (el && (el.closest('input, textarea, select, [contenteditable="true"]') || el.isContentEditable)) return
  if (event.key === 'ArrowLeft') stepDay(-1)
  else if (event.key === 'ArrowRight') stepDay(1)
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

const viewOptions = computed(() => VIEWS.map((v) => ({ value: v, label: t(`nutrition.plan.view.${v}`) })))
const viewModel = computed({
  get: () => view.value,
  set: (v: View) => replace({ view: v === 'dan' ? null : v }),
})

const sub = computed(() => {
  const p = plan.value
  if (!p) return undefined
  return p.is_current_week ? `${weekRange(p.week_start, p.week_end)} · ${t('nutrition.plan.thisWeek')}` : weekRange(p.week_start, p.week_end)
})

const strip = computed(() => {
  const p = plan.value
  if (!p) return []
  return p.days.map((d) => {
    const dots: Tone[] = []
    if (d.logged) dots.push('kcal')
    if (d.unparsed > 0) dots.push('watch')
    const at = toDate(d.date)
    return { key: d.date, name: capital(weekday(d.date)), num: at ? String(at.getDate()) : '', dots, today: d.is_today, selected: d.date === selected.value, future: d.is_future }
  })
})

// ---- the day -----------------------------------------------------------------------------------

const dayTitle = computed(() => {
  const d = day.value
  const p = plan.value
  if (!d || !p) return t('nutrition.plan.title')
  if (d.is_today) return t('nutrition.plan.today')
  if (toDate(d.date) && d.date === shiftDays(p.today, 1)) return t('nutrition.plan.tomorrowWord')
  if (d.date === shiftDays(p.today, -1)) return t('nutrition.plan.yesterday')
  return capital(dateFull(d.date))
})
const dayEyebrow = computed(() => {
  const d = day.value
  if (!d) return undefined
  const parts: string[] = []
  if (d.is_today || dayTitle.value !== capital(dateFull(d.date))) parts.push(capital(dateFull(d.date)))
  if (d.context) parts.push(d.context)
  if (d.training.length) parts.push(t('nutrition.plan.trainingLine', { n: num(d.training.length) }, d.training.length))
  return parts.join(' · ') || undefined
})
function shiftDays(iso: string, by: number): string {
  const at = toDate(iso)
  if (!at) return iso
  at.setDate(at.getDate() + by)
  return `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}-${String(at.getDate()).padStart(2, '0')}`
}
const diaryLink = computed(() => (selected.value && selected.value !== plan.value?.today ? { name: 'nutrition-day', params: { date: selected.value } } : { name: 'nutrition' }))
const anyLogged = computed(() => !!plan.value?.days.some((d) => d.logged))
const cardWindow = computed(() => (day.value?.is_today ? t('nutrition.plan.today') : day.value ? fmtDate(day.value.date) : ''))
const canEdit = computed(() => !!day.value && !day.value.is_past)

const blocks = computed(() => {
  const d = day.value
  if (!d) return []
  const next = d.is_today ? (d.entries.find((e) => e.id === d.next_entry)?.slot ?? null) : null
  return d.slots
    .filter((b) => b.planned || b.eaten)
    .map((b) => ({
      key: b.slot ?? 'none',
      block: b,
      entries: d.entries.filter((e) => b.planned?.entries.includes(e.id)),
      meals: d.meals.filter((m) => b.eaten?.meals.includes(m.id)),
      next: b.slot !== null && b.slot === next,
      to: { query: { ...route.query, meal: b.slot ?? 'none' } },
    }))
})

// ---- the slot detail (?meal=) ------------------------------------------------------------------

const mealKey = computed(() => qs('meal'))
const sheetSlot = computed<MealSlot | null>(() => (mealKey.value && mealKey.value !== 'none' ? (mealKey.value as MealSlot) : null))
const sheetOpen = computed({
  get: () => !!mealKey.value && !!day.value,
  set: (open: boolean) => {
    if (!open) replace({ meal: null })
  },
})
/** a slot that has nothing left (its last dish taken out, or an old link) closes its detail */
watch([mealKey, day], ([key, d]) => {
  if (!key || !d) return
  const slot = key === 'none' ? null : key
  if (!d.slots.some((b) => b.slot === slot)) replace({ meal: null })
})

// ---- adding and removing a dish ------------------------------------------------------------------

const entryOpen = ref(false)
const entrySlot = ref<MealSlot | null>(null)
function openEntry(slot: MealSlot | null): void {
  // from the day's own button: the first meal of the day with nothing planned yet
  const d = day.value
  const free = d && plan.value ? (plan.value.slots.find((s) => !d.entries.some((e) => e.slot === s)) ?? null) : null
  entrySlot.value = slot ?? free
  if (mealKey.value) replace({ meal: null })
  entryOpen.value = true
}
const entryDateLabel = computed(() => (day.value ? capital(dateFull(day.value.date)) : ''))

const del = useDeletePlanEntryMutation()
const readd = useAddPlanEntryMutation()
async function removeEntry(x: PlanEntry): Promise<void> {
  try {
    await del.mutateAsync({ id: x.id })
  } catch {
    toast({ title: t('nutrition.plan.writeFailed'), tone: 'watch' })
    return
  }
  const back: Omit<PlanEntryBody, 'client_id'> = {
    date: x.date,
    slot: x.slot,
    servings: x.servings,
    ...(x.source.recipe_id ? { recipe_id: x.source.recipe_id } : { sentence: x.sentence ?? x.title }),
    ...(x.title ? { title: x.title } : {}),
    ...(x.time ? { time: x.time.slice(0, 5) } : {}),
  }
  toast({
    title: t('nutrition.plan.entry.removed', { slot: slotName(x.slot) }),
    text: x.title,
    action: { label: t('nutrition.plan.undo'), run: () => void readd.mutateAsync(back).catch(() => toast({ title: t('nutrition.plan.writeFailed'), tone: 'watch' })) },
  })
}

// ---- the "i" and the plan's notes --------------------------------------------------------------

const infoOpen = ref(false)
const infoKind = ref<'energy' | 'macros' | 'notes'>('notes')
function openInfo(kind: 'energy' | 'macros' | 'notes'): void {
  infoKind.value = kind
  infoOpen.value = true
}
const caveats = computed(() => {
  const p = plan.value
  if (!p) return []
  const out = p.caveats.filter((c) => c !== 'no_plan').map((c) => t(`nutrition.plan.caveat.${c}`))
  if (p.plan && p.plan.parse_errors > 0) out.push(t('nutrition.plan.caveat.parse_errors', { n: num(p.plan.parse_errors) }, p.plan.parse_errors))
  if (p.freshness.stale && p.freshness.activities_missing_energy > 0) out.push(t('nutrition.plan.caveat.training_missing', { n: num(p.freshness.activities_missing_energy) }, p.freshness.activities_missing_energy))
  return out
})
const info = computed(() => {
  const kind = infoKind.value
  const goal = diary.value?.goal
  const how: string[] = []
  if (kind === 'energy' && goal) {
    if (goal.source === 'athlete') how.push(t('nutrition.plan.info.goalOwn'))
    else how.push(t('nutrition.plan.info.goalEstimate'))
    how.push(t('nutrition.plan.info.training'))
  }
  return {
    term: t(`nutrition.plan.info.${kind}.term`),
    def: t(`nutrition.plan.info.${kind}.def`),
    icon: kind === 'macros' ? ('duotone-chart-pie-slice' as const) : kind === 'energy' ? ('duotone-fire' as const) : ('duotone-calendar-dots' as const),
    tone: (kind === 'macros' ? 'protein' : 'kcal') as Tone,
    how: how.join(' '),
    caveats: caveats.value,
  }
})

const sections = computed(() =>
  (plan.value?.plan?.sections ?? [])
    .map((s, i) => ({ key: `${i}`, title: s.title, text: s.md.replace(/[*_`#>]/g, '').trim() }))
    .filter((s) => s.text),
)

const loading = computed(() => !plan.value && query.isPending.value)
const showDay = computed(() => wide.value || view.value === 'dan')
const showWeek = computed(() => !wide.value && view.value === 'nedelja')
const showCook = computed(() => !wide.value && view.value === 'kuvanje')
</script>

<template>
  <PageDashboard>
    <template #topbar>
      <MpTopbar :title="t('nutrition.plan.title')" :sub="sub">
        <template #lead><MpTopbarButton icon="regular-caret-left" :label="t('nutrition.plan.prevWeek')" @click="stepWeek(-1)" /></template>
        <template #actions>
          <MpTopbarButton icon="regular-caret-right" :label="t('nutrition.plan.nextWeek')" @click="stepWeek(1)" />
          <MpButton v-if="plan && !onToday" variant="ghost" size="sm" @click="toToday">{{ t('nutrition.plan.today') }}</MpButton>
          <MpTopbarButton icon="regular-basket" :label="t('nutrition.shopping.title')" :to="{ name: 'nutrition-shopping', query: plan && !plan.is_current_week ? { week: plan.week_start } : {} }" />
        </template>
      </MpTopbar>
    </template>

    <template #hero>
      <NutritionTabs current="plan" />
      <MpDaystrip v-if="strip.length" :label="t('nutrition.plan.strip')" :days="strip" @select="selectDay" />
      <MpSegmented v-if="!wide && plan" v-model="viewModel" :label="t('nutrition.plan.view.label')" :options="viewOptions" size="sm" block />
    </template>

    <!-- loading: the real layout in skeletons -->
    <template v-if="loading">
      <MpCard :title="t('nutrition.plan.day.energyTitle')" icon="duotone-fire" tone="kcal" state="loading">
        <div class="flex flex-col gap-3" aria-busy="true"><MpSkeleton shape="num" /><MpSkeleton shape="text" /></div>
      </MpCard>
      <MpSkeleton shape="card" />
      <MpSkeleton shape="card" />
    </template>

    <MpEmpty v-else-if="!plan" variant="card" tone="kcal" icon="duotone-wifi-slash" :title="t('nutrition.error.title')" :text="t('nutrition.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
    </MpEmpty>

    <template v-else>
      <!-- the coach's meal plan changes waiting for Prihvati / Odbij -->
      <ProposalsSection kind="meal_plan" />
      <!-- Dan -->
      <template v-if="showDay">
        <MpEmpty v-if="!plan.has_plan && !day?.logged" variant="card" tone="kcal" icon="duotone-calendar-dots" :title="t('nutrition.plan.none.title')" :text="t('nutrition.plan.none.text')">
          <template #actions>
            <MpButton variant="primary" icon="regular-notebook" :to="diaryLink">{{ t('nutrition.plan.none.toDiary') }}</MpButton>
            <MpButton v-if="canEdit" variant="secondary" icon="regular-plus" @click="openEntry(null)">{{ t('nutrition.plan.addDish') }}</MpButton>
          </template>
        </MpEmpty>

        <!-- a week without a plan whose day has meals: the plain food log of that day -->
        <template v-else-if="day">
          <MpSection :eyebrow="dayEyebrow" eyebrow-tone="kcal" :title="dayTitle" title-tag="h2" />
          <MpAlert v-if="!plan.has_plan" tone="info" variant="compact" icon="regular-calendar-dots" :text="t('nutrition.plan.none.logged')">
            <template #end><MpButton variant="ghost" size="sm" :to="diaryLink">{{ t('nutrition.plan.none.toDiary') }}</MpButton></template>
          </MpAlert>
          <PlanDaySummary :day="day" :diary="diary" :window="cardWindow" :wide="wide" @info="openInfo" />
          <MpAlert v-if="day.unparsed && !day.is_future" tone="watch" variant="compact" :text="t('nutrition.plan.pendingAlert', { n: day.unparsed }, day.unparsed)" />

          <div v-if="blocks.length" class="flex flex-col gap-3">
            <PlanSlotCard v-for="b in blocks" :key="b.key" :block="b.block" :entries="b.entries" :meals="b.meals" :next="b.next" :to="b.to" />
          </div>
          <MpEmpty v-else size="sm" variant="dashed" icon="duotone-fork-knife" tone="kcal" :title="t('nutrition.plan.dayEmpty.title')" :text="day.is_future ? undefined : t('nutrition.plan.dayEmpty.text')" />

          <div class="flex flex-wrap gap-2">
            <MpButton v-if="canEdit" variant="secondary" icon="regular-plus" @click="openEntry(null)">{{ t('nutrition.plan.addDish') }}</MpButton>
            <MpButton v-if="caveats.length" variant="ghost" icon="regular-info" @click="openInfo('notes')">{{ t('nutrition.plan.notesButton', { n: caveats.length }) }}</MpButton>
          </div>

          <PlanTomorrowCard v-if="nextDay && nextDay.entries.length" :day="nextDay" :slots="plan.slots" :tomorrow="nextDay.date === shiftDays(plan.today, 1)" :to="tomorrowTo" />
        </template>
      </template>

      <!-- Nedelja (phone) -->
      <PlanWeekCard v-if="showWeek" :plan="plan" :selected="selected ?? ''" @select="selectDay" />

      <!-- Kuvanje (phone) -->
      <template v-if="showCook">
        <MpEmpty v-if="plan.has_plan && !plan.cookings.length" size="sm" variant="dashed" icon="duotone-cooking-pot" tone="kcal" :title="t('nutrition.plan.cook.none')" />
        <MpEmpty v-else-if="!plan.has_plan" variant="card" icon="duotone-cooking-pot" tone="kcal" :title="t('nutrition.plan.none.title')" :text="t('nutrition.plan.cook.noPlan')" />
        <PlanCookCard v-for="c in plan.cookings" :key="c.id" :cook="c" />
        <MpCard v-for="s in sections" :key="s.key" :title="s.title ?? t('nutrition.plan.fromPlan')" icon="duotone-notebook" tone="kcal">
          <MpCardNote>{{ s.text }}</MpCardNote>
        </MpCard>
        <PlanWishes :plan="plan" />
      </template>
    </template>

    <template v-if="wide && plan" #aside>
      <!-- a week with no plan and nothing logged: the main column already says so -->
      <PlanWeekCard v-if="plan.has_plan || anyLogged" :plan="plan" :selected="selected ?? ''" @select="selectDay" />
      <template v-if="plan.has_plan">
        <MpSection :title="t('nutrition.plan.view.kuvanje')" title-tag="h2" size="sm" />
        <MpEmpty v-if="!plan.cookings.length" size="sm" variant="dashed" icon="duotone-cooking-pot" tone="kcal" :title="t('nutrition.plan.cook.none')" />
        <PlanCookCard v-for="c in plan.cookings" :key="c.id" :cook="c" />
        <MpCard v-for="s in sections" :key="s.key" :title="s.title ?? t('nutrition.plan.fromPlan')" icon="duotone-notebook" tone="kcal">
          <MpCardNote>{{ s.text }}</MpCardNote>
        </MpCard>
      </template>
      <PlanWishes :plan="plan" />
    </template>
  </PageDashboard>

  <PlanSlotSheet v-model:open="sheetOpen" :day="day" :slot="sheetSlot" :can-edit="canEdit" @add="openEntry" @remove="removeEntry" />
  <PlanEntrySheet v-if="day" v-model:open="entryOpen" :date="day.date" :date-label="entryDateLabel" :slot="entrySlot" />

  <MpSheet v-model:open="infoOpen" variant="info" :title="info.term">
    <MpInfoSheet :term="info.term" :def="info.def" :icon="info.icon" :tone="info.tone" :how-label="t('nutrition.plan.info.how')" :caveats-label="t('nutrition.plan.info.caveats')" :caveats="info.caveats">
      <template v-if="info.how" #how>{{ info.how }}</template>
    </MpInfoSheet>
  </MpSheet>
</template>
