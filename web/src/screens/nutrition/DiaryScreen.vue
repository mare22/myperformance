<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { fetchDiary, fetchNutritionStats, nutritionKeys, useDiaryQuery, type DaySlot, type Meal, type MealItem, type MealSlot } from '../../api/nutrition'
import {
  MpAlert,
  MpButton,
  MpCard,
  MpDatepicker,
  MpDaystrip,
  MpEmpty,
  MpMeal,
  MpPhotoViewer,
  MpPhotos,
  MpSheet,
  MpSkeleton,
  MpTopbar,
  MpTopbarButton,
  type MealItemProps,
  type Tone,
} from '../../components/ui'
import { useSwipeRows } from '../../components/ui/useSwipeRows'
import { PageDashboard } from '../../layouts/templates'
import { WEEK_START_ISO, addDays } from '../../lib/calendar'
import { date as fmtDate, dateFull, dateWeekday, grams as fmtGrams, kcal, num, toDate, weekday } from '../../lib/format'
import { dayMayTake } from '../../lib/swipe'
import { useOutbox } from '../../lib/useOutbox'
import { DESKTOP, useMedia } from '../training/useMedia'
import AddFoodPanel from './diary/AddFoodPanel.vue'
import CopySheet, { type CopyChosen, type CopyFrom } from './diary/CopySheet.vue'
import DiaryEnergyCard from './diary/DiaryEnergyCard.vue'
import DiaryInfoSheet from './diary/DiaryInfoSheet.vue'
import DiaryMacroCard from './diary/DiaryMacroCard.vue'
import DiaryWeekCard from './diary/DiaryWeekCard.vue'
import EditItemSheet from './diary/EditItemSheet.vue'
import { isMassUnit, mealName, photoTiles, recipeByWeight, servingsChoice, viewerPhotos } from './diary/diary'
import { hintDue, hintShown } from './diary/swipeHint'
import { provideDiaryWrites } from './diary/useDiaryWrites'
import { useSwipe } from './diary/useSwipe'
import NutritionTabs from './NutritionTabs.vue'
import { usePantryWords } from './pantry/pantry'
import AiSetupSheet from '../ai/AiSetupSheet.vue'
import ProcessingStrip from '../ai/ProcessingStrip.vue'
import { provideProcessing } from '../ai/useProcessing'

/**
 * The diary (`/nutrition` today, `/nutrition/:date`): the day as MyFitnessPal lays it out (theme
 * tpl-nutrition; DiaryPayload).
 *  - The day: ‹ › and a date picker in the top bar, the week strip (logged days dotted), a swipe on
 *    the day, ← → on a keyboard; neighbouring days are fetched ahead so a swipe is instant.
 *  - Goal − Food + Exercise = Remaining (the goal's range and basis behind "i"), then the macro card
 *    (three columns, bars against the goal row's grams), then one section per slot - breakfast,
 *    lunch, snack, dinner, and "No meal" only when a meal has no slot - with the server's kcal
 *    and macros in the head and the foods under it; a sentence still waiting is hatched and makes
 *    its slot and the day a floor ("≥"). A tap on a row edits it (amount, unit, slot), copies it or
 *    deletes it (with "Restore"); "Add food" per slot; "Copy from yesterday" on an empty slot,
 *    "Copy meal" on one with food.
 *  - A food swiped left brings in Copy and Delete over its amount and kcal, its name left readable
 *    (MpMeal, useSwipeRows): Delete acts at once, the toast's "Restore" is the undo; a waiting
 *    sentence, or a row still waiting to be sent, only Delete. A right swipe on a closed row is
 *    still the previous day. The first such row on a touch screen hints once (diary/swipeHint.ts).
 *  - Copy (the copy sheet): one row or a slot's ticked items into a slot of any day, the user's
 *    today by default; copies landing on the day on screen glow once.
 *  - Adding: a full-height sheet on phone, the side column from 1024 px (AddFoodPanel), beside the
 *    day's week.
 *  - A meal's photos (the dish, a nutrition label) as a small strip under its last row; a tap opens
 *    them full screen (MpPhotoViewer - never the raw file: the installed app has no back button).
 *    A meal that is only a picture is named "Meal from the photo". Writes go through the offline outbox; what waits to be sent is said, never hidden.
 * Missing is not zero: an unlogged day is dashes, not 0 kcal; nothing here sums a slot or a day.
 */
const props = defineProps<{ date?: string }>()
const { t } = useI18n()
const words = usePantryWords()
const router = useRouter()
const qc = useQueryClient()
const wide = useMedia(DESKTOP)
const writes = provideDiaryWrites()
const outbox = useOutbox()
const nutritionBox = outbox.scope('nutrition')
/** "Process": the coach costs a waiting sentence where it stands (screens/ai/useProcessing.ts) */
const processing = provideProcessing()

const query = useDiaryQuery(() => props.date ?? null)
const day = computed(() => query.data.value)
/** the day before (for "Copy from yesterday"); asked for once the day itself has said which date that is */
const prev = useQuery({
  queryKey: computed(() => nutritionKeys.diary(day.value?.prev_date ?? 'pending')),
  queryFn: ({ queryKey, signal }) => fetchDiary(queryKey[2], signal),
  enabled: computed(() => !!day.value),
  staleTime: 30_000,
})
const prevDay = computed(() => (day.value && prev.data.value?.date === day.value.prev_date ? prev.data.value : undefined))

// ---- navigation --------------------------------------------------------------------------------

function go(target: string | null | undefined): void {
  if (!target || !day.value) return
  if (target === day.value.today) void router.replace({ name: 'nutrition' })
  else void router.replace({ name: 'nutrition-day', params: { date: target } })
}
const goPrev = () => go(day.value?.prev_date)
const goNext = () => go(day.value?.next_date)
const goToday = () => go(day.value?.today)

/** the neighbours load ahead: a swipe or an arrow lands on a day that is already there */
watch(day, (d) => {
  if (!d) return
  for (const target of [d.prev_date, d.next_date]) {
    const key = target === d.today ? nutritionKeys.diary(null) : nutritionKeys.diary(target)
    void qc.prefetchQuery({ queryKey: key, queryFn: ({ signal }) => fetchDiary(target === d.today ? null : target, signal), staleTime: 30_000 })
  }
})

const column = ref<HTMLElement | null>(null)
/** a food row swiped left shows Copy and Delete; the day's own swipe keeps the rest (lib/swipe.ts dayMayTake) */
const rows = useSwipeRows()
useSwipe(column, { left: goNext, right: goPrev, allow: (dx) => dayMayTake(rows.gesture(), dx) })
watch(() => day.value?.date, () => rows.close())

function overlayOpen(): boolean {
  return !!document.querySelector('.mp-sheet, .mp-modal, .mp-drawer')
}
function onKey(event: KeyboardEvent): void {
  const el = event.target as HTMLElement | null
  if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || overlayOpen()) return
  if (el && (el.closest('input, textarea, select, [contenteditable="true"]') || el.isContentEditable)) return
  if (event.key === 'ArrowLeft') goPrev()
  else if (event.key === 'ArrowRight') goNext()
  else if (event.key === '/') {
    event.preventDefault()
    openAdd(panelSlot.value)
  } else return
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

const MINUS_DAY = (d: string) => addDays(d, -1)
const title = computed(() => {
  const d = day.value
  if (!d) return t('nutrition.diary.title')
  if (d.is_today) return t('nutrition.diary.today')
  if (d.date === MINUS_DAY(d.today)) return t('nutrition.diary.yesterday')
  if (d.date === addDays(d.today, 1)) return t('nutrition.diary.tomorrow')
  return capital(dateWeekday(d.date))
})
const sub = computed(() => (day.value ? capital(dateFull(day.value.date)) : undefined))
const cardWindow = computed(() => (day.value?.is_today ? t('ui.today') : day.value ? fmtDate(day.value.date) : ''))
function capital(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1)
}

const strip = computed(() => {
  const d = day.value
  if (!d) return []
  return d.week.days.map((w) => {
    const dots: Tone[] = []
    if (w.logged) dots.push('kcal')
    if (w.unparsed > 0) dots.push('watch')
    const at = toDate(w.date)
    return {
      key: w.date,
      name: capital(weekday(w.date)),
      num: at ? String(at.getDate()) : '',
      dots,
      today: w.is_today,
      selected: w.date === d.date,
      future: w.is_future,
    }
  })
})

// ---- the date picker ---------------------------------------------------------------------------

const pickerOpen = ref(false)
/** the copy sheet (below) dots its day strip from the same history */
const copyOpen = ref(false)
const picked = ref<string | null>(null)
watch(pickerOpen, (open) => {
  if (open) picked.value = day.value?.date ?? null
})
/** a tap on a day goes there (the footer's "Today" too): one tap, no confirm */
watch(picked, (value) => {
  if (pickerOpen.value && value && value !== day.value?.date) pickDay(value)
})
const weekStart = computed(() => WEEK_START_ISO[day.value?.week_start ?? 'monday'] ?? 1)
/** the picker dots every logged day of the last half year: one request, only once it opens */
const history = useQuery({
  queryKey: computed(() => nutritionKeys.stats({ start: addDays(day.value?.today ?? '2000-01-01', -183), end: day.value?.today ?? '2000-01-01' })),
  queryFn: ({ queryKey, signal }) => fetchNutritionStats(queryKey[2], signal),
  enabled: computed(() => (pickerOpen.value || copyOpen.value) && !!day.value),
  staleTime: 60_000,
})
const dots = computed(() => {
  const out: Record<string, Tone> = {}
  for (const d of history.data.value?.days ?? []) if (d.logged) out[d.date] = d.unparsed > 0 ? 'watch' : 'kcal'
  for (const w of day.value?.week.days ?? []) if (w.logged) out[w.date] = w.unparsed > 0 ? 'watch' : 'kcal'
  return out
})
function pickDay(value: string): void {
  pickerOpen.value = false
  go(value)
}

// ---- the slots ---------------------------------------------------------------------------------

/** a write is on its way somewhere in the day: the server's sums do not hold it yet (shown as a floor) */
const pendingSums = computed(() => !!day.value?.slots.some((s) => s.optimistic || s.meals.some((m) => m.queued || m.optimistic)))

function slotTitle(slot: MealSlot | null): string {
  return t(`nutrition.diary.slot.${slot ?? 'none'}`)
}

/** sr: 1 porcija · 1,5 / 2-4 porcije · 5+ porcija */
function servingsText(n: number): string {
  return t('nutrition.diary.servings', { n: num(n, Number.isInteger(n) ? 0 : 1) }, servingsChoice(n))
}

function servingOf(item: MealItem, meal: Meal): string {
  const parts: string[] = []
  if (item.kind === 'recipe') parts.push(recipeByWeight(item) ? `${fmtGrams(item.grams!)} g` : servingsText(item.servings ?? item.amount ?? 1))
  else if (item.kind === 'quick') {
    if (item.name) parts.push(t('nutrition.diary.quickName'))
  } else if (item.amount !== null && item.unit) {
    const amount = `${num(item.amount, Number.isInteger(item.amount) ? 0 : 1)} ${words.unit(item.unit)}`
    parts.push(!isMassUnit(item.unit) && item.grams !== null ? `${amount} · ${fmtGrams(item.grams)} g` : amount)
  } else if (item.grams !== null) parts.push(`${fmtGrams(item.grams)} g`)
  // a line the coach costed with no amount of its own: what it assumed says the portion
  if (!parts.length && item.assumption) parts.push(item.assumption)
  if (meal.recipe?.gone) parts.push(t('nutrition.diary.recipeGone'))
  else if (meal.recipe?.stale) parts.push(t('nutrition.diary.recipeChanged'))
  if (meal.queued) parts.push(t('nutrition.diary.queued'))
  else if (meal.optimistic) parts.push(t('nutrition.diary.sending'))
  return parts.join(' · ')
}

function macro(v: number | null): string {
  return v === null ? '—' : fmtGrams(v)
}

/** meals copied onto the day on screen a moment ago: their rows glow once */
const copiedFresh = ref(new Set<number>())

function rowsOf(slot: DaySlot): MealItemProps[] {
  const out: MealItemProps[] = []
  for (const meal of slot.meals) {
    const editable = meal.id > 0 && !meal.optimistic && !meal.queued
    // a row still in the outbox can be taken out of it (useDiaryWrites.remove); one on its way can not
    const removable = editable || !!meal.queued
    if (!meal.items.length) {
      const status = meal.status === 'needs_input' ? t('nutrition.diary.needsInput') : t('nutrition.diary.pending')
      // "Process" in the row while nothing is under way; the strip under it says the rest
      const view = editable ? processing.viewOf('meal', meal) : null
      out.push({
        key: `m:${meal.id}`,
        name: mealName(meal, t),
        serving: meal.queued ? `${status} · ${t('nutrition.diary.queued')}` : status,
        kcal: null,
        state: 'pending',
        select: editable,
        removable,
        label: editable ? t('nutrition.diary.editLabel', { name: meal.sentence.trim() || t('nutrition.photos.mealName') }) : undefined,
        ...(view?.state === 'idle' ? { action: t('processing.action'), actionTone: 'coach' as const, actionIcon: 'regular-chat-circle-dots' as const, actionLoading: view.busy } : {}),
      })
      continue
    }
    const fresh = processing.fresh('meal', meal.id) || copiedFresh.value.has(meal.id)
    for (const item of meal.items) {
      const name = item.name || t('nutrition.diary.quickName')
      out.push({
        key: `i:${meal.id}:${item.id}`,
        name,
        serving: servingOf(item, meal),
        kcal: kcal(item.kcal),
        macros: wide.value ? { p: macro(item.protein_g), c: macro(item.carb_g), f: macro(item.fat_g) } : undefined,
        state: meal.queued ? 'queued' : undefined,
        select: editable,
        label: editable ? t('nutrition.diary.editLabel', { name }) : undefined,
        fresh,
        copyable: editable,
        removable,
      })
    }
  }
  return out
}

const slots = computed(() => {
  const d = day.value
  if (!d) return []
  return d.slots.map((s) => {
    const floor = (s.floor || !!s.optimistic) && s.totals.kcal !== null
    const prevBlock = prevDay.value?.slots.find((b) => b.slot === s.slot)
    const canCopy = !!s.slot && !s.meals.length && !!prevBlock?.meals.length
    // an empty slot copies the day before's; one with food copies (the ticked part of) its own
    const canCopyMeal = !!s.slot && copyRowsOf(s).length > 0
    return {
      key: s.slot ?? 'none',
      slot: s.slot,
      title: slotTitle(s.slot),
      kcal: s.logged && s.totals.kcal !== null ? kcal(s.totals.kcal) : null,
      floor,
      macros: s.logged && s.totals.kcal !== null ? { p: s.totals.protein_g === null ? null : fmtGrams(s.totals.protein_g), c: s.totals.carb_g === null ? null : fmtGrams(s.totals.carb_g), f: s.totals.fat_g === null ? null : fmtGrams(s.totals.fat_g) } : undefined,
      items: rowsOf(s),
      add: s.slot !== null,
      secondary: canCopy ? copyLabel.value : canCopyMeal ? t('nutrition.diary.copyMeal') : undefined,
      block: s,
    }
  })
})
const copyLabel = computed(() => {
  const d = day.value
  if (!d) return ''
  return d.prev_date === MINUS_DAY(d.today) ? t('nutrition.diary.copyYesterday') : t('nutrition.diary.copyPrev')
})

function copySlot(slot: MealSlot | null): void {
  if (!slot || !prevDay.value || !day.value) return
  void writes.copySlot(prevDay.value.date, slot, day.value.date, slot)
}
/** the slot's foot: "Copy from yesterday" on an empty slot, else "Copy meal" (the copy sheet) */
function onSecondary(block: DaySlot): void {
  if (block.meals.length) openCopySlot(block)
  else copySlot(block.slot)
}
const copyDay = computed(() => {
  const d = day.value
  const p = prevDay.value
  if (!d || !p || d.logged || d.is_future || !p.logged) return null
  return { kcal: p.energy.food_kcal, floor: p.energy.food_floor }
})
function copyWholeDay(): void {
  if (!prevDay.value || !day.value) return
  void writes.copySlot(prevDay.value.date, 'all', day.value.date)
}

// ---- photos ------------------------------------------------------------------------------------

/** the meal whose photos go under a row: that meal's last row (its sentence, or its last item) */
const photosAfter = computed(() => {
  const out = new Map<string, Meal>()
  for (const s of day.value?.slots ?? []) {
    for (const meal of s.meals) {
      if (!meal.photos?.length) continue
      const last = meal.items[meal.items.length - 1]
      out.set(meal.items.length ? `i:${meal.id}:${last!.id}` : `m:${meal.id}`, meal)
    }
  }
  return out
})
const viewerOpen = ref(false)
const viewerIndex = ref(0)
const viewerMeal = ref<Meal | null>(null)
const viewerList = computed(() => {
  const meal = viewerMeal.value
  if (!meal) return []
  const context = meal.slot ? t(`nutrition.diary.slot.${meal.slot}`) : undefined
  return viewerPhotos((meal.photos ?? []).map((p) => ({ key: p.id, src: p.url, kind: p.kind })), t, context)
})
function openPhotos(meal: Meal, index: number): void {
  viewerMeal.value = meal
  viewerIndex.value = index
  viewerOpen.value = true
}

// ---- editing a row -----------------------------------------------------------------------------

const editOpen = ref(false)
const editing = ref<{ meal: Meal; item: MealItem | null } | null>(null)
/** the row being edited as the day has it now (a photo added or removed in the sheet lands in the day) */
const editRow = computed(() => {
  const e = editing.value
  if (!e) return null
  const meal = day.value?.slots.flatMap((s) => s.meals).find((m) => m.id === e.meal.id) ?? e.meal
  const item = e.item ? (meal.items.find((it) => it.id === e.item!.id) ?? e.item) : null
  return { meal, item }
})
function select(key: string | number): void {
  const [kind, mealId, itemId] = String(key).split(':')
  const meal = day.value?.slots.flatMap((s) => s.meals).find((m) => m.id === Number(mealId))
  if (!meal) return
  editing.value = { meal, item: kind === 'i' ? (meal.items.find((it) => it.id === Number(itemId)) ?? null) : null }
  editOpen.value = true
}
function removeRow(meal: Meal, item: MealItem | null): void {
  void writes.remove(meal, item)
}

/** the meal and item of a row's key (`i:<meal>:<item>`, or `m:<meal>` for a sentence) */
function rowOf(key: string | number): { meal: Meal; item: MealItem | null } | null {
  const [kind, mealId, itemId] = String(key).split(':')
  const meal = day.value?.slots.flatMap((s) => s.meals).find((m) => m.id === Number(mealId))
  if (!meal) return null
  const item = kind === 'i' ? (meal.items.find((it) => it.id === Number(itemId)) ?? null) : null
  return kind === 'i' && !item ? null : { meal, item }
}
/** the swipe's Delete: at once, no question - the toast's "Restore" is the undo */
function removeKey(key: string | number): void {
  const row = rowOf(key)
  if (row) removeRow(row.meal, row.item)
}

// ---- copying -----------------------------------------------------------------------------------

const copySource = ref<CopyFrom | null>(null)

function copyRow(meal: Meal, item: MealItem): CopyFrom['rows'][number] {
  return { id: item.id, name: item.name || t('nutrition.diary.quickName'), serving: servingOf(item, meal), kcal: kcal(item.kcal) }
}
/** what a slot's "Copy meal" offers: the costed items of meals on the server (not a waiting sentence, nothing in the outbox) */
function copyRowsOf(block: DaySlot): CopyFrom['rows'] {
  return block.meals.filter((m) => m.id > 0 && !m.optimistic && !m.queued).flatMap((m) => m.items.map((it) => copyRow(m, it)))
}
function openCopy(meal: Meal, item: MealItem): void {
  rows.close()
  copySource.value = { date: meal.local_date, slot: meal.slot, rows: [copyRow(meal, item)], whole: false }
  copyOpen.value = true
}
function openCopySlot(block: DaySlot): void {
  if (!day.value) return
  rows.close()
  copySource.value = { date: day.value.date, slot: block.slot, rows: copyRowsOf(block), whole: true }
  copyOpen.value = true
}
function copyKey(key: string | number): void {
  const row = rowOf(key)
  if (row?.item) openCopy(row.meal, row.item)
}
/** the edit sheet's "Copy": that sheet closes first, so focus returns to the row before the copy sheet takes it */
async function copyFromEdit(meal: Meal, item: MealItem): Promise<void> {
  editOpen.value = false
  await nextTick()
  openCopy(meal, item)
}
async function onCopy(chosen: CopyChosen): Promise<void> {
  const from = copySource.value
  if (!from) return
  const copies = await writes.copyItems({ date: from.date, slot: from.slot, itemIds: chosen.itemIds }, { date: chosen.date, slot: chosen.slot }, { where: chosen.where, what: chosen.what })
  if (!copies?.length || chosen.date !== day.value?.date) return
  // onto the day on screen: the new rows glow once, and the first is brought into view
  const ids = copies.map((m) => m.id)
  copiedFresh.value = new Set([...copiedFresh.value, ...ids])
  window.setTimeout(() => {
    const next = new Set(copiedFresh.value)
    for (const id of ids) next.delete(id)
    copiedFresh.value = next
  }, 4000)
  await nextTick()
  // brought to the middle only when it is not already clear of the top bar, and of the tab bar and
  // the toast at the foot (both float over the page)
  const row = column.value?.querySelector<HTMLElement>('.mp-meal__item[data-fresh]')
  const box = row?.getBoundingClientRect()
  if (row && box && (box.top < 80 || box.bottom > window.innerHeight - 200)) {
    row.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })
  }
}

// ---- the one-time peek -------------------------------------------------------------------------

/**
 * On a touch screen, the first time the diary shows a row with swipe actions: once that row is
 * wholly in view its actions come in 64 px and go back, and never again on this device (nor after
 * a row was opened by hand). Never with reduced motion.
 */
const firstSwipe = computed(() => slots.value.flatMap((s) => s.items).find((i) => i.copyable || i.removable)?.key ?? null)
let hintWatch: IntersectionObserver | null = null
let hintTimer = 0
function stopHint(): void {
  hintWatch?.disconnect()
  hintWatch = null
  window.clearTimeout(hintTimer)
}
watch(
  firstSwipe,
  async (key) => {
    stopHint()
    if (key === null || !hintDue() || typeof IntersectionObserver === 'undefined') return
    if (!matchMedia('(pointer: coarse)').matches || matchMedia('(prefers-reduced-motion: reduce)').matches) return
    await nextTick()
    const el = column.value?.querySelector('.mp-meal__swipe')
    if (!el) return
    hintWatch = new IntersectionObserver(
      (entries) => {
        if (!entries.some((e) => e.isIntersecting)) return
        stopHint()
        hintTimer = window.setTimeout(() => {
          if (overlayOpen() || rows.state.open !== null || !hintDue()) return
          rows.peek(key)
          hintShown()
        }, 600)
      },
      { threshold: 1 },
    )
    hintWatch.observe(el)
  },
  { immediate: true },
)
watch(
  () => rows.state.open,
  (key) => {
    if (key !== null) hintShown()
  },
)
onBeforeUnmount(stopHint)

// ---- Process -----------------------------------------------------------------------------------

function mealOf(key: string | number): Meal | null {
  const [kind, mealId] = String(key).split(':')
  if (kind !== 'm') return null
  return day.value?.slots.flatMap((s) => s.meals).find((m) => m.id === Number(mealId)) ?? null
}
function processMeal(key: string | number): void {
  const meal = mealOf(key)
  if (meal) void processing.start('meal', meal)
}
/** "Process all": two or more sentences of the day wait with nothing under way */
const processableCount = computed(() => {
  const meals = day.value?.slots.flatMap((s) => s.meals) ?? []
  return meals.filter((m) => m.id > 0 && !m.queued && !m.optimistic && m.status === 'pending' && ['idle', 'failed'].includes(processing.viewOf('meal', m).state ?? '')).length
})
function processDay(): void {
  if (day.value) void processing.all(day.value.date, ['meals'])
}

// ---- adding ------------------------------------------------------------------------------------

const sheetOpen = ref(false)
const sheetSlot = ref<MealSlot | null>(null)
const panelSlot = ref<MealSlot | null>(null)
const focusSignal = ref(0)
const added = ref(0)
watch(sheetOpen, (open) => {
  if (open) added.value = 0
})

function openAdd(slot: MealSlot | null): void {
  if (wide.value) {
    if (slot) panelSlot.value = slot
    focusSignal.value++
  } else {
    sheetSlot.value = slot
    sheetOpen.value = true
  }
}
const sheetTitle = computed(() => (sheetSlot.value ? t('nutrition.diary.add.titleInto', { slot: t(`nutrition.diary.slotInto.${sheetSlot.value}`) }) : t('nutrition.diary.add.title')))

// ---- info and the outbox -----------------------------------------------------------------------

const infoOpen = ref(false)
const infoKind = ref<'energy' | 'macros' | null>(null)
function openInfo(kind: 'energy' | 'macros'): void {
  infoKind.value = kind
  infoOpen.value = true
}

const failedCount = computed(() => nutritionBox.value.failed)
const pendingCount = computed(() => nutritionBox.value.pending)
function discardFailed(): void {
  for (const e of outbox.entries()) if (e.scope === 'nutrition' && e.state === 'failed') void outbox.discard(e.id)
}

const loading = computed(() => !day.value && query.isPending.value)
</script>

<template>
  <PageDashboard>
    <template #topbar>
      <MpTopbar :title="title" :sub="sub">
        <template #lead><MpTopbarButton icon="regular-caret-left" :label="t('nutrition.diary.prevDay')" @click="goPrev" /></template>
        <template #actions>
          <MpTopbarButton icon="regular-caret-right" :label="t('nutrition.diary.nextDay')" @click="goNext" />
          <MpButton v-if="day && !day.is_today" variant="ghost" size="sm" @click="goToday">{{ t('nutrition.diary.today') }}</MpButton>
          <MpTopbarButton icon="regular-calendar-blank" :label="t('nutrition.diary.pickDay')" @click="pickerOpen = true" />
        </template>
      </MpTopbar>
    </template>

    <template #hero>
      <NutritionTabs current="diary" />
      <MpDaystrip v-if="strip.length" :label="t('nutrition.diary.week.strip')" :days="strip" @select="go" />
    </template>

    <div ref="column" class="flex flex-col gap-3 lg:gap-4 min-w-0">
      <!-- loading: the real layout in skeletons -->
      <template v-if="loading">
        <MpCard :title="t('nutrition.diary.energy.title')" icon="duotone-fire" tone="kcal" state="loading">
          <div class="flex flex-col gap-3" aria-busy="true"><MpSkeleton shape="num" /><MpSkeleton shape="text" /></div>
        </MpCard>
        <MpSkeleton shape="card" />
        <MpSkeleton shape="card" />
      </template>

      <MpEmpty v-else-if="!day" variant="card" tone="kcal" icon="duotone-wifi-slash" :title="t('nutrition.error.title')" :text="t('nutrition.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>

      <template v-else>
        <MpAlert v-if="pendingCount" tone="info" variant="compact" icon="regular-cloud-arrow-up" :text="t('nutrition.diary.outboxPending', { n: pendingCount }, pendingCount)">
          <template #end><MpButton variant="ghost" size="sm" @click="outbox.flush()">{{ t('nutrition.diary.sendNow') }}</MpButton></template>
        </MpAlert>
        <MpAlert v-if="failedCount" tone="watch" variant="compact" :text="t('nutrition.diary.outboxFailed', { n: failedCount }, failedCount)">
          <template #end><MpButton variant="ghost" size="sm" @click="discardFailed">{{ t('outbox.discard') }}</MpButton></template>
        </MpAlert>

        <DiaryEnergyCard :day="day" :window="cardWindow" :pending-sums="pendingSums" :wide="wide" :info-open="infoOpen && infoKind === 'energy'" @info="openInfo('energy')" />
        <DiaryMacroCard :day="day" :window="cardWindow" :pending-sums="pendingSums" :info-open="infoOpen && infoKind === 'macros'" @info="openInfo('macros')" />

        <MpAlert v-if="day.unparsed" tone="watch" variant="compact" :text="t('nutrition.diary.pendingAlert', { n: day.unparsed }, day.unparsed)">
          <template v-if="processableCount >= 2" #end>
            <MpButton variant="soft" tone="coach" size="sm" icon="regular-chat-circle-dots" :loading="processing.allBusy.value" @click="processDay">{{ t('processing.all') }}</MpButton>
          </template>
        </MpAlert>
        <MpAlert v-if="copyDay" tone="info" variant="compact" icon="regular-copy" :text="t('nutrition.diary.emptyDay')">
          <template #end>
            <MpButton variant="ghost" size="sm" @click="copyWholeDay">{{
              copyDay.kcal === null ? t('nutrition.diary.copyDay') : t('nutrition.diary.copyDayKcal', { kcal: (copyDay.floor ? '≥ ' : '') + kcal(copyDay.kcal) })
            }}</MpButton>
          </template>
        </MpAlert>

        <div class="flex flex-col gap-3">
          <MpMeal
            v-for="s in slots"
            :key="s.key"
            :title="s.title"
            :kcal="s.kcal"
            :floor="s.floor"
            :macros="s.macros"
            :items="s.items"
            :macro-labels="{ p: t('nutrition.diary.short.p'), c: t('nutrition.diary.short.c'), f: t('nutrition.diary.short.f') }"
            :add-label="s.add ? t('nutrition.diary.addFood') : undefined"
            :secondary-label="s.secondary"
            @add="openAdd(s.slot)"
            @secondary="onSecondary(s.block)"
            @select="select"
            @action="processMeal"
            @copy="copyKey"
            @remove="removeKey"
          >
            <template #item-after="{ item }">
              <ProcessingStrip v-if="String(item.key).startsWith('m:')" kind="meal" :item="mealOf(item.key)" variant="inline" />
              <MpPhotos
                v-if="photosAfter.get(String(item.key))"
                size="sm"
                :items="photoTiles(photosAfter.get(String(item.key))!.photos)"
                :label="t('nutrition.photos.label')"
                @open="(i) => openPhotos(photosAfter.get(String(item.key))!, i)"
              />
            </template>
          </MpMeal>
        </div>
      </template>
    </div>

    <template v-if="wide && day" #aside>
      <MpCard :title="t('nutrition.diary.add.title')" icon="duotone-magnifying-glass" tone="kcal">
        <AddFoodPanel v-model:slot="panelSlot" :date="day.date" :today="day.today" :yesterday="prevDay" inline :focus-signal="focusSignal" />
      </MpCard>
      <DiaryWeekCard :day="day" />
    </template>
  </PageDashboard>

  <MpSheet v-model:open="sheetOpen" :title="sheetTitle" :subtitle="cardWindow" icon="duotone-fork-knife" tone="kcal" size="full">
    <AddFoodPanel v-if="day" v-model:slot="sheetSlot" :date="day.date" :today="day.today" :yesterday="prevDay" @added="added++" />
    <template v-if="added" #footer>
      <MpButton variant="primary" icon="bold-check" @click="sheetOpen = false">{{ t('nutrition.diary.add.done', { n: added }, added) }}</MpButton>
    </template>
  </MpSheet>

  <EditItemSheet v-model:open="editOpen" :row="editRow" @remove="removeRow" @copy="copyFromEdit" />
  <CopySheet v-if="day" v-model:open="copyOpen" :source="copySource" :today="day.today" :week-start="weekStart" :dots="dots" @copy="onCopy" />
  <MpPhotoViewer v-model:open="viewerOpen" v-model:index="viewerIndex" :photos="viewerList" :label="t('nutrition.photos.viewer')" />
  <AiSetupSheet v-model:open="processing.setupOpen.value" />
  <DiaryInfoSheet v-model:open="infoOpen" :day="day" :kind="infoKind" />

  <MpSheet v-model:open="pickerOpen" :title="t('nutrition.diary.pickDay')" icon="duotone-calendar-dots" tone="kcal">
    <MpDatepicker v-model="picked" variant="inline" :week-start="weekStart" :today="day?.today" :dots="dots" :max="day ? addDays(day.today, 366) : undefined" :footer="!day?.is_today" @confirm="pickDay">
      <template #footer><MpButton variant="ghost" size="sm" @click="picked = day?.today ?? null">{{ t('nutrition.diary.toToday') }}</MpButton></template>
    </MpDatepicker>
  </MpSheet>
</template>
