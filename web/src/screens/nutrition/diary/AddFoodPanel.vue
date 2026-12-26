<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  MEAL_SLOTS,
  useFoodSearchQuery,
  useFoodSuggestionsQuery,
  useRecipesQuery,
  type DiaryPayload,
  type FoodRow,
  type MealSlot,
  type RecipeView,
} from '../../../api/nutrition'
import {
  MpAlert,
  MpButton,
  MpDropzone,
  MpEmpty,
  MpField,
  MpInput,
  MpInputGroup,
  MpList,
  MpPhotoViewer,
  MpPhotos,
  MpQuickadd,
  MpRow,
  MpSegmented,
  MpSkeletonRow,
  MpTabs,
  type Tone,
} from '../../../components/ui'
import { addDays } from '../../../lib/calendar'
import { date as fmtDate, grams as fmtGrams, kcal, num, parseDecimal } from '../../../lib/format'
import { WIDE_CARD, useMedia } from '../../training/useMedia'
import { usePantryWords } from '../pantry/pantry'
import { defaultServing, foodPreview, leadMacro, unitChoices, viewerPhotos } from './diary'
import BarcodeEntry from '../pantry/BarcodeEntry.vue'
import NewFoodForm from './NewFoodForm.vue'
import ServingStep from './ServingStep.vue'
import { useDiaryWrites } from './useDiaryWrites'
import { MAX_PHOTOS, usePhotoDraft } from './usePhotoDraft'

/**
 * "Dodaj hranu": the add flow of Dnevnik, the same in the phone's full-height sheet and in the
 * desktop side column. Three ways in (Pretraga · Brzo dodavanje · Rečenica) under the slot it goes
 * into (the user's choice, never derived from the clock):
 *  - Pretraga: before typing, Nedavno · Često · Omiljeno · Recepti for this slot (the last serving
 *    shown and prefilled), and "Kopiraj od juče" when yesterday had this slot; while typing, the
 *    autosuggest (the user's own foods first, diacritics folded both ways - it only proposes; the pick is
 *    by id). A pick opens the portion step (ServingStep): amount, unit chips, live kcal and macros,
 *    one tap or Enter. Nothing found -> a new food right here (NewFoodForm).
 *  - Brzo dodavanje: kcal and, if known, macros (an empty macro is unknown, never 0).
 *  - Rečenica: the user's words, stored verbatim and waiting for processing, with photos if any - the
 *    dish (the coach judges the portion) or a nutrition label (it reads the figures): the photo
 *    button (an iPhone offers the camera or the library), a picture pasted anywhere in the panel,
 *    or dropped on it (desktop). Each goes up as soon as it is added (usePhotoDraft); the meal
 *    may be photos alone. Photos need the network; a sentence without them keeps the outbox.
 * Speed: a repeat food is three taps (Dodaj hranu, the food, Dodaj); on desktop the search has the
 * focus, Enter picks the first match and Enter again logs it.
 */
const props = defineProps<{ date: string; today: string; yesterday?: DiaryPayload; inline?: boolean; focusSignal?: number }>()
const slot = defineModel<MealSlot | null>('slot', { default: null })
const emit = defineEmits<{ added: [] }>()
const { t } = useI18n()
const words = usePantryWords()
const writes = useDiaryWrites()
/** the side column from 1024 to 1279 px is ~270 px inside: short mode words, compact list tabs */
const roomy = useMedia(WIDE_CARD)
const narrow = computed(() => !!props.inline && !roomy.value)

type Mode = 'search' | 'quick' | 'sentence'
type Tab = 'recent' | 'frequent' | 'favourites' | 'recipes'
const mode = ref<Mode>('search')
const step = ref<'list' | 'serving' | 'new' | 'barcode'>('list')
/** a barcode nothing had: the new food is made with it */
const newBarcode = ref<string | null>(null)
const picked = ref<{ food?: FoodRow; recipe?: RecipeView } | null>(null)
const tab = ref<Tab>('recent')
const q = ref('')
const dq = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
watch(q, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => (dq.value = value.trim()), value.trim() === '' ? 0 : 140)
})

const searchEl = ref<HTMLElement | null>(null)
const listEl = ref<HTMLElement | null>(null)

const quickEl = ref<HTMLElement | null>(null)
const sentenceEl = ref<{ $el: HTMLElement } | null>(null)

/** the search gets the focus; `reveal` also brings it into view (desktop: "Dodaj hranu" far down the day) */
async function focusSearch(reveal = false): Promise<void> {
  await nextTick()
  const input = searchEl.value?.querySelector('input')
  if (reveal) searchEl.value?.scrollIntoView({ block: 'center', behavior: 'smooth' })
  input?.focus({ preventScroll: true })
}
onMounted(() => {
  if (props.inline) void focusSearch()
})
watch(
  () => props.focusSignal,
  () => {
    mode.value = 'search'
    step.value = 'list'
    void focusSearch(true)
  },
)
/** a way in that is all typing takes the focus at once (the numbers, the sentence) */
watch(mode, async (m) => {
  await nextTick()
  if (m === 'quick') quickEl.value?.querySelector('input')?.focus({ preventScroll: true })
  else if (m === 'sentence') sentenceEl.value?.$el.querySelector('textarea')?.focus({ preventScroll: true })
  else if (props.inline) void focusSearch()
})

const suggestions = useFoodSuggestionsQuery(() => slot.value)
const search = useFoodSearchQuery(() => ({ q: dq.value, slot: slot.value, limit: 20 }))
const book = useRecipesQuery()

// ---- rows -------------------------------------------------------------------------------------

interface Row {
  key: string
  title: string
  sub?: string
  trailing?: string | null
  dot?: Tone
  icon?: 'duotone-cooking-pot' | 'duotone-copy'
  tone?: Tone
  disabled?: boolean
  pick: () => void
}

function when(d: string): string {
  if (d === props.today) return t('nutrition.diary.add.today')
  if (d === addDays(props.today, -1)) return t('nutrition.diary.add.yesterday')
  return fmtDate(d)
}

function foodRow(f: FoodRow, withWhen: boolean): Row {
  const choices = unitChoices(f)
  const d = defaultServing(f, choices)
  const g = d.amount * d.choice.gramsEach
  const p = foodPreview(f, g)
  const amount = num(d.amount, Number.isInteger(d.amount) ? 0 : 1)
  const serving = d.choice.mass ? `${amount} ${words.unit(d.choice.unit)}` : `${amount} ${words.unit(d.choice.unit)} · ${fmtGrams(g)} g`
  // a catalogue row says where it came from (its licence asks for the attribution), before the
  // serving, so a long brand and package never cut it off on a phone
  const source = f.own ? null : words.dataset(f.provenance) || t('nutrition.diary.add.shared')
  const sub = [f.brand, source, serving, withWhen && f.last_used ? when(f.last_used.date) : null].filter(Boolean).join(' · ')
  return { key: `f${f.id}`, title: f.name, sub, trailing: p.kcal === null ? null : kcal(p.kcal), dot: leadMacro(f.per_100g) ?? undefined, pick: () => pickFood(f) }
}

function recipeRow(r: RecipeView): Row {
  const sub = r.loggable
    ? [t('nutrition.diary.servings', { n: num(1) }, 1), r.serving_g !== null ? `${fmtGrams(r.serving_g)} g` : null].filter(Boolean).join(' · ')
    : t('nutrition.diary.add.recipeNotLoggableShort')
  return {
    key: `r${r.id}`,
    title: r.name,
    sub,
    trailing: r.per_serving?.kcal == null ? null : kcal(r.per_serving.kcal),
    icon: 'duotone-cooking-pot',
    tone: 'kcal',
    disabled: !r.loggable,
    pick: () => pickRecipe(r),
  }
}

/** yesterday's same slot, offered as one tap (the whole slot copied with its numbers) */
const copyRow = computed<Row | null>(() => {
  const y = props.yesterday
  const s = slot.value
  if (!y || !s) return null
  const block = y.slots.find((b) => b.slot === s)
  if (!block || !block.meals.length) return null
  const items = block.meals.reduce((n, m) => n + Math.max(1, m.items.length), 0)
  return {
    key: 'copy',
    // "od juče" only when it is yesterday; another day's day before is "od dana pre"
    title: t(y.date === addDays(props.today, -1) ? 'nutrition.diary.add.copyTitle' : 'nutrition.diary.add.copyTitlePrev', { slot: t(`nutrition.diary.slotInto.${s}`) }),
    sub: t('nutrition.diary.add.copySub', { n: items }, items),
    trailing: block.totals.kcal === null ? null : (block.floor ? '≥ ' : '') + kcal(block.totals.kcal),
    icon: 'duotone-copy',
    tone: 'kcal',
    pick: () => void copyYesterday(s),
  }
})

const tabRows = computed<Row[]>(() => {
  const s = suggestions.data.value
  if (tab.value === 'recipes') {
    const list = [...(book.data.value?.recipes ?? [])].filter((r) => !r.archived)
    list.sort((a, b) => Number(b.loggable) - Number(a.loggable) || (b.last_logged ?? '').localeCompare(a.last_logged ?? '') || a.name.localeCompare(b.name))
    return list.map(recipeRow)
  }
  const foods = tab.value === 'recent' ? s?.recent : tab.value === 'frequent' ? s?.frequent : s?.favourites
  return (foods ?? []).map((f) => foodRow(f, tab.value === 'recent'))
})
const tabLoading = computed(() => (tab.value === 'recipes' ? book.isPending.value && !book.data.value : suggestions.isPending.value && !suggestions.data.value))

const results = computed(() => {
  const r = search.data.value
  if (!r || dq.value === '') return null
  return {
    own: r.foods.filter((f) => f.own).map((f) => foodRow(f, false)),
    shared: r.foods.filter((f) => !f.own).map((f) => foodRow(f, false)),
    recipes: r.recipes.filter((x) => !x.archived).map(recipeRow),
  }
})
const firstResult = computed(() => {
  const r = results.value
  return r ? (r.own[0] ?? r.shared[0] ?? r.recipes.find((x) => !x.disabled) ?? null) : null
})
const searching = computed(() => dq.value !== '' && search.isFetching.value && !results.value)
const noResults = computed(() => !!results.value && !results.value.own.length && !results.value.shared.length && !results.value.recipes.length)

// ---- steps ------------------------------------------------------------------------------------

function pickFood(f: FoodRow): void {
  picked.value = { food: f }
  step.value = 'serving'
}
function pickRecipe(r: RecipeView): void {
  if (!r.loggable) return
  picked.value = { recipe: r }
  step.value = 'serving'
}
function back(): void {
  step.value = 'list'
  picked.value = null
  newBarcode.value = null
  if (props.inline) void focusSearch()
}
function added(): void {
  emit('added')
  q.value = ''
  dq.value = ''
  back()
}
/** "Barkod": the code nothing had becomes a new food of one's own, with the code on it */
function createFromBarcode(code: string): void {
  newBarcode.value = code
  step.value = 'new'
}
function created(food: FoodRow): void {
  q.value = ''
  dq.value = ''
  pickFood(food)
}

async function copyYesterday(s: MealSlot): Promise<void> {
  if (!props.yesterday) return
  if (await writes.copySlot(props.yesterday.date, s, props.date, s)) emit('added')
}

function onSearchKey(event: KeyboardEvent): void {
  if (event.key === 'Enter') {
    event.preventDefault()
    const first = dq.value === '' && q.value.trim() === '' ? null : firstResult.value
    if (first) first.pick()
  } else if (event.key === 'ArrowDown') {
    const button = listEl.value?.querySelector<HTMLElement>('button.mp-row:not([aria-disabled="true"])')
    if (button) {
      event.preventDefault()
      button.focus()
    }
  }
}

/** arrow keys move between the rows of the list (Tab works too) */
function onListKey(event: KeyboardEvent): void {
  if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return
  const rows = [...(listEl.value?.querySelectorAll<HTMLElement>('button.mp-row') ?? [])]
  const i = rows.indexOf(document.activeElement as HTMLElement)
  if (i < 0) return
  event.preventDefault()
  if (event.key === 'ArrowUp' && i === 0) void focusSearch()
  else rows[Math.min(rows.length - 1, Math.max(0, i + (event.key === 'ArrowDown' ? 1 : -1)))]?.focus()
}

// ---- quick add and the sentence ---------------------------------------------------------------

const quick = ref({ kcal: '', protein: '', carbs: '', fat: '' })
const quickLabel = ref('')
const sentence = ref('')
const busy = ref(false)

function quickValue(text: string): number | null {
  const v = parseDecimal(text)
  return v === null || Number.isNaN(v) ? null : v
}
const quickInvalid = computed(() => {
  const bad = (s: string) => {
    const v = parseDecimal(s)
    return v !== null && (Number.isNaN(v) || v < 0 || v > 5000)
  }
  const k = parseDecimal(quick.value.kcal)
  return { kcal: quick.value.kcal.trim() !== '' && (k === null || Number.isNaN(k) || k < 0 || k > 20000), protein: bad(quick.value.protein), carbs: bad(quick.value.carbs), fat: bad(quick.value.fat) }
})
const quickReady = computed(() => quickValue(quick.value.kcal) !== null && !Object.values(quickInvalid.value).some(Boolean) && !!slot.value && !busy.value)

async function saveQuick(): Promise<void> {
  if (!quickReady.value) return
  busy.value = true
  const k = quickValue(quick.value.kcal)!
  const p = quickValue(quick.value.protein)
  const c = quickValue(quick.value.carbs)
  const f = quickValue(quick.value.fat)
  const label = quickLabel.value.trim()
  const ok = await writes.log(
    {
      kind: 'quick',
      kcal: k,
      ...(p !== null ? { protein_g: p } : {}),
      ...(c !== null ? { carb_g: c } : {}),
      ...(f !== null ? { fat_g: f } : {}),
      ...(label ? { label } : {}),
      date: props.date,
      slot: slot.value,
    },
    { name: label, kcal: k },
    `${label || t('nutrition.diary.quickName')} · ${kcal(k)} kcal`,
  )
  busy.value = false
  if (ok) {
    quick.value = { kcal: '', protein: '', carbs: '', fat: '' }
    quickLabel.value = ''
    emit('added')
  }
}

// ---- photos with the sentence -----------------------------------------------------------------

const photos = usePhotoDraft()
const photoNote = ref<string | null>(null)
const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine)
const setOnline = () => (online.value = navigator.onLine)
onMounted(() => {
  window.addEventListener('online', setOnline)
  window.addEventListener('offline', setOnline)
})
onBeforeUnmount(() => {
  window.removeEventListener('online', setOnline)
  window.removeEventListener('offline', setOnline)
})

/** pictures from the button, a paste or a drop: they belong to the sentence, so that is where we go */
function addPhotos(files: File[]): void {
  if (step.value !== 'list') back()
  mode.value = 'sentence'
  const { left } = photos.add(files)
  photoNote.value = left > 0 ? t('nutrition.photos.tooMany', { n: MAX_PHOTOS }) : null
}
const photoAlert = computed(() => {
  if (photoNote.value) return photoNote.value
  const code = photos.error.value
  if (code) return t(`nutrition.photos.errors.${code}`, t('nutrition.photos.errors.failed'))
  return null
})

const viewerOpen = ref(false)
const viewerIndex = ref(0)
const viewerList = computed(() =>
  viewerPhotos(
    photos.items.value.filter((p) => p.preview).map((p) => ({ key: p.key, src: p.preview!, kind: p.kind })),
    t,
  ),
)
function openPhoto(index: number): void {
  // the squares count every photo, the viewer only those already drawn
  const key = photos.items.value[index]?.key
  const at = viewerList.value.findIndex((v) => v.key === key)
  if (at < 0) return
  viewerIndex.value = at
  viewerOpen.value = true
}

const hasPhotos = computed(() => photos.items.value.length > 0)
const sentenceReady = computed(
  () => (sentence.value.trim() !== '' || hasPhotos.value) && sentence.value.length <= 2000 && !!slot.value && !busy.value && !photos.failed.value.length,
)
const sentenceLabel = computed(() => {
  if (!slot.value) return t('nutrition.diary.add.pickSlot')
  if (busy.value && photos.busy.value) return t('nutrition.photos.sending')
  return t('nutrition.diary.sentence.save', { slot: t(`nutrition.diary.slotInto.${slot.value}`) })
})
async function saveSentence(): Promise<void> {
  if (!sentenceReady.value) return
  busy.value = true
  try {
    // Save waits for the photos still going up; one that did not get there stops it
    await photos.settled()
    if (photos.failed.value.length) {
      photoNote.value = t('nutrition.photos.waitFailed')
      return
    }
    const refs = photos.refs()
    const keys = photos.done.value.map((p) => p.key)
    const text = sentence.value
    const what = text.trim() || t('nutrition.photos.mealName')
    const ok = await writes.log(
      { kind: 'sentence', sentence: text, date: props.date, slot: slot.value, ...(refs.length ? { photos: refs } : {}) },
      refs.length && !text.trim() ? { name: what } : undefined,
      what,
    )
    if (ok) {
      sentence.value = ''
      photos.release(keys)
      photoNote.value = null
      emit('added')
    }
  } finally {
    busy.value = false
  }
}

// ---- labels -----------------------------------------------------------------------------------

const slotOptions = computed(() => MEAL_SLOTS.map((s) => ({ value: s, label: t(`nutrition.diary.slot.${s}`) })))
const slotModel = computed({
  get: () => slot.value ?? undefined,
  set: (v: MealSlot | undefined) => {
    slot.value = v ?? null
  },
})
const addLabel = computed(() => (slot.value ? t('nutrition.diary.add.addInto', { slot: t(`nutrition.diary.slotInto.${slot.value}`) }) : t('nutrition.diary.add.pickSlot')))
const modes = computed(() => [
  { value: 'search' as Mode, label: t('nutrition.diary.add.modeSearch') },
  { value: 'quick' as Mode, label: t(narrow.value ? 'nutrition.diary.add.modeQuickShort' : 'nutrition.diary.add.modeQuick') },
  { value: 'sentence' as Mode, label: t('nutrition.diary.add.modeSentence') },
])
const tabs = computed(() => [
  { value: 'recent' as Tab, label: t('nutrition.diary.add.recent') },
  { value: 'frequent' as Tab, label: t('nutrition.diary.add.frequent') },
  { value: 'favourites' as Tab, label: t('nutrition.diary.add.favourites') },
  { value: 'recipes' as Tab, label: t('nutrition.diary.add.recipes') },
])
const tabEmpty = computed(() => t(`nutrition.diary.add.empty.${tab.value}`))
</script>

<template>
  <MpDropzone :hint="t('nutrition.photos.drop')" @files="addPhotos">
  <div class="flex flex-col gap-3">
    <MpSegmented v-model="slotModel" :label="t('nutrition.diary.edit.slot')" :options="slotOptions" variant="accent" tone="accent" block />

    <ServingStep
      v-if="step === 'serving' && picked"
      :food="picked.food"
      :recipe="picked.recipe"
      :slot="slot"
      :date="date"
      :add-label="addLabel"
      :autofocus="inline"
      :compact="inline"
      @back="back"
      @added="added"
    />
    <NewFoodForm v-else-if="step === 'new'" :name="newBarcode ? '' : q" :barcode="newBarcode" @back="back" @created="created" />
    <BarcodeEntry v-else-if="step === 'barcode'" :back-label="t('nutrition.diary.add.back')" @found="pickFood" @create="createFromBarcode" @back="back" />

    <template v-else>
      <MpTabs v-model="mode" :label="t('nutrition.diary.add.modes')" :items="modes" variant="pill" block />

      <!-- Pretraga -->
      <template v-if="mode === 'search'">
        <div ref="searchEl">
          <MpInputGroup icon="regular-magnifying-glass" size="lg" tone="kcal">
            <MpInput
              v-model="q"
              type="search"
              size="lg"
              autocomplete="off"
              enterkeyhint="search"
              :placeholder="t('nutrition.diary.add.searchPlaceholder')"
              :aria-label="t('nutrition.diary.add.searchLabel')"
              @keydown="onSearchKey"
            />
            <template #trailing>
              <MpButton variant="ghost" size="sm" icon="regular-barcode" :label="t('nutrition.barcode.open')" @click="step = 'barcode'" />
            </template>
          </MpInputGroup>
        </div>

        <div ref="listEl" class="flex flex-col gap-3" @keydown="onListKey">
          <!-- before typing: the slot's own lists -->
          <template v-if="dq === '' && q.trim() === ''">
            <MpTabs v-model="tab" :label="t('nutrition.diary.add.lists')" :items="tabs" :size="narrow ? 'sm' : undefined" />
            <MpList v-if="tab === 'recent' && copyRow" variant="plain">
              <MpRow as="button" :title="copyRow.title" :sub="copyRow.sub" :icon="copyRow.icon" :tone="copyRow.tone" :trailing="copyRow.trailing" trailing-unit="kcal" @click="copyRow.pick" />
            </MpList>
            <div v-if="tabLoading" class="flex flex-col gap-2" aria-busy="true"><MpSkeletonRow /><MpSkeletonRow /><MpSkeletonRow /></div>
            <MpList v-else-if="tabRows.length" variant="plain">
              <MpRow
                v-for="row in tabRows"
                :key="row.key"
                as="button"
                :title="row.title"
                :sub="row.sub"
                :dot="row.dot"
                :icon="row.icon"
                :tone="row.tone"
                :disabled="row.disabled"
                :trailing="row.trailing"
                trailing-unit="kcal"
                @click="row.pick"
              />
            </MpList>
            <MpEmpty v-else size="sm" variant="dashed" icon="duotone-bowl-food" tone="kcal" :title="tabEmpty" />
          </template>

          <!-- while typing: the autosuggest -->
          <template v-else>
            <div v-if="searching" class="flex flex-col gap-2" aria-busy="true"><MpSkeletonRow /><MpSkeletonRow /></div>
            <template v-else-if="results">
              <MpList v-if="results.own.length" :title="t('nutrition.diary.add.ownFoods')" :count="results.own.length" variant="plain">
                <MpRow v-for="row in results.own" :key="row.key" as="button" :title="row.title" :sub="row.sub" :dot="row.dot" :trailing="row.trailing" trailing-unit="kcal" @click="row.pick" />
              </MpList>
              <MpList v-if="results.recipes.length" :title="t('nutrition.diary.add.recipes')" :count="results.recipes.length" variant="plain">
                <MpRow
                  v-for="row in results.recipes"
                  :key="row.key"
                  as="button"
                  :title="row.title"
                  :sub="row.sub"
                  :icon="row.icon"
                  :tone="row.tone"
                  :disabled="row.disabled"
                  :trailing="row.trailing"
                  trailing-unit="kcal"
                  @click="row.pick"
                />
              </MpList>
              <MpList v-if="results.shared.length" :title="t('nutrition.diary.add.sharedFoods')" :count="results.shared.length" variant="plain">
                <MpRow v-for="row in results.shared" :key="row.key" as="button" :title="row.title" :sub="row.sub" :dot="row.dot" :trailing="row.trailing" trailing-unit="kcal" @click="row.pick" />
              </MpList>
              <MpEmpty v-if="noResults" size="sm" variant="dashed" icon="duotone-magnifying-glass" tone="kcal" :title="t('nutrition.diary.add.noMatch', { q: dq })" :text="t('nutrition.diary.add.noMatchText')" />
            </template>
            <MpButton variant="secondary" block icon="regular-plus-circle" @click="step = 'new'">{{ t('nutrition.diary.add.newFood', { name: q.trim() }) }}</MpButton>
          </template>
        </div>
      </template>

      <!-- Brzo dodavanje -->
      <template v-else-if="mode === 'quick'">
        <div ref="quickEl"><MpQuickadd v-model="quick" :hint="t('nutrition.diary.quick.hint')" :invalid="quickInvalid" @submit="saveQuick" /></div>
        <MpField :label="t('nutrition.diary.quick.label')" optional>
          <MpInput v-model="quickLabel" autocomplete="off" enterkeyhint="done" :placeholder="t('nutrition.diary.quick.placeholder')" @keydown.enter.prevent="saveQuick" />
        </MpField>
        <MpButton variant="primary" size="lg" block icon="bold-plus" :disabled="!quickReady" :loading="busy" @click="saveQuick">{{ addLabel }}</MpButton>
      </template>

      <!-- Rečenica -->
      <template v-else>
        <MpField ref="sentenceEl" :label="t('nutrition.diary.sentence.label')" :hint="t('nutrition.diary.sentence.hint')">
          <MpInput v-model="sentence" multiline mono :rows="3" :placeholder="t('nutrition.diary.sentence.placeholder')" maxlength="2000" @keydown.enter.meta.prevent="saveSentence" @keydown.enter.ctrl.prevent="saveSentence" />
        </MpField>
        <MpField :label="t('nutrition.photos.field')" label-tag="span" :hint="t('nutrition.photos.hint')">
          <MpPhotos
            :items="photos.tiles.value"
            :label="t('nutrition.photos.label')"
            removable
            kind-toggle
            :add-label="photos.items.value.length < MAX_PHOTOS ? t('nutrition.photos.add') : undefined"
            @files="addPhotos"
            @open="openPhoto"
            @remove="(k) => photos.remove(String(k))"
            @kind="(k) => photos.toggleKind(String(k))"
            @retry="(k) => photos.retry(String(k))"
          />
        </MpField>
        <MpAlert v-if="hasPhotos && !online" tone="info" variant="compact" :text="t('nutrition.photos.offlineNote')" />
        <MpAlert v-else-if="photoAlert" tone="watch" variant="compact" :text="photoAlert" />
        <MpButton variant="primary" size="lg" block icon="bold-plus" :disabled="!sentenceReady && !busy" :loading="busy" @click="saveSentence">{{ sentenceLabel }}</MpButton>
      </template>
    </template>
  </div>
  </MpDropzone>
  <MpPhotoViewer v-model:open="viewerOpen" v-model:index="viewerIndex" :photos="viewerList" :label="t('nutrition.photos.viewer')" />
</template>
