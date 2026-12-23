<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import {
  MpBadge,
  MpButton,
  MpCard,
  MpCardNote,
  MpChip,
  MpEmpty,
  MpIcon,
  MpInfoSheet,
  MpInput,
  MpInputGroup,
  MpKpi,
  MpKpiGrid,
  MpList,
  MpListDate,
  MpMenuItem,
  MpRow,
  MpSheet,
  MpSkeletonRow,
  MpSpinner,
  MpSubbar,
  MpTopbarButton,
  type IconName,
} from '../../components/ui'
import { useFoodsInfiniteQuery, type FoodRow, type FoodSort } from '../../api/nutrition'
import BarcodeEntry from './pantry/BarcodeEntry.vue'
import { PageFeed } from '../../layouts/templates'
import { kcal as fmtKcal, num } from '../../lib/format'
import NutritionTabs from './NutritionTabs.vue'
import { FOOD_SORTS, listParams, narrowings, usePantryQuery } from './pantry/foodsQuery'
import { dominantMacro, gramsText, macrosOf, SOURCE_TONE, SOURCES, usePantryWords } from './pantry/pantry'

/**
 * Namirnice (`/ishrana/namirnice`): the pantry. The search filters the list as it is typed (the
 * server ranks one's own foods first, then a name that starts with the text), chips narrow it by
 * source, portions, recent use and the star, a sort sheet orders it; pages of 40 come from the
 * server as the list scrolls. Each row: the food's dominant macro as its dot, name, source badge,
 * protein, and kcal per 100 g. Everything is in the URL, so a food's back arrow returns here as it
 * was. Desktop: the pantry's numbers and the source rank beside the list.
 *
 * Without a search the list is the pantry: one's own foods and the catalogue rows one has logged,
 * cooked with or starred. A search reaches the whole shared catalogue (USDA, Open Food Facts),
 * ranked after one's own foods. "Barkod" finds a food by the number on its package (typed, or the
 * camera where the browser reads barcodes itself) and opens it.
 */
const { t } = useI18n()
const words = usePantryWords()
const router = useRouter()
const { state, update } = usePantryQuery()

const list = useFoodsInfiniteQuery(() => listParams(state.value))
const pages = computed(() => list.data.value?.pages ?? [])
const first = computed(() => pages.value[0])
const rows = computed<FoodRow[]>(() => pages.value.flatMap((p) => p.foods))
const total = computed(() => first.value?.total)
const stale = computed(() => list.isPlaceholderData.value)
const narrowed = computed(() => narrowings(state.value))

// ---- search: typed text -> the URL a moment later ---------------------------------------------------
const text = ref(state.value.q)
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (v) => {
  clearTimeout(timer)
  timer = setTimeout(() => update({ q: v }), 220)
})
watch(
  () => state.value.q,
  (q) => {
    if (q.trim() !== text.value.trim()) text.value = q
  },
)
onBeforeUnmount(() => clearTimeout(timer))
function onSearchKey(event: KeyboardEvent): void {
  if (event.key === 'Enter') {
    event.preventDefault()
    clearTimeout(timer)
    update({ q: text.value })
    const top = rows.value[0]
    if (top && !stale.value && state.value.q.trim() === text.value.trim()) void router.push({ name: 'nutrition-food', params: { id: top.id } })
  } else if (event.key === 'Escape' && text.value) {
    text.value = ''
  }
}

// ---- chips ----------------------------------------------------------------------------------------
function toggleSource(s: (typeof SOURCES)[number]): void {
  const now = state.value.sources
  update({ sources: now.includes(s) ? now.filter((x) => x !== s) : [...now, s] })
}
/**
 * The chip row scrolls sideways: a pantry opened with its filters on (the back arrow from a food,
 * a link) brings the first pressed chip into view, so a narrowing is never hidden off the edge.
 * Chips keep their order (a tap never moves the one beside the finger).
 */
const subbar = ref<{ $el: HTMLElement } | null>(null)
onMounted(async () => {
  if (!narrowed.value) return
  await nextTick()
  const bar = subbar.value?.$el
  const chip = bar?.querySelector<HTMLElement>('[aria-pressed="true"]')
  if (bar && chip && chip.offsetLeft + chip.offsetWidth > bar.clientWidth) bar.scrollLeft = Math.max(0, chip.offsetLeft - 16)
})
function resetAll(): void {
  text.value = ''
  update({ q: '', sources: [], hasPortions: false, recent: false, favourite: false, archived: false })
}

// ---- sort -----------------------------------------------------------------------------------------
const sortOpen = ref(false)
const SORT_ICON: Record<FoodSort, IconName> = {
  name: 'regular-sort-ascending',
  recent: 'regular-clock-counter-clockwise',
  uses: 'regular-chart-line-up',
  kcal: 'regular-fire',
}
function setSort(sort: FoodSort): void {
  update({ sort })
  sortOpen.value = false
}
const sortLabel = computed(() => t(`nutrition.foods.sorts.${state.value.sort}`))

// ---- rows -----------------------------------------------------------------------------------------
function rowSub(f: FoodRow): string {
  const parts: string[] = []
  if (f.brand) parts.push(f.brand)
  const p = f.per_100g.protein_g
  parts.push(`${words.macroShort('protein')} ${p === null ? '—' : gramsText(p)} g`)
  if (f.countable) parts.push(`${words.amount(1, f.countable.unit)} = ${gramsText(f.countable.grams)} g`)
  return parts.join(' · ')
}
const countText = computed(() => {
  if (total.value === undefined) return undefined
  const all = first.value?.pantry.foods
  if (state.value.q) return t('nutrition.foods.count', { n: num(total.value) }, total.value)
  return narrowed.value ? t('nutrition.foods.countOf', { n: num(total.value), all: num(all ?? total.value) }) : t('nutrition.foods.count', { n: num(total.value) }, total.value)
})

// ---- endless list ---------------------------------------------------------------------------------
const sentinel = ref<HTMLElement | null>(null)
let observer: IntersectionObserver | null = null
watch(sentinel, (el) => {
  observer?.disconnect()
  if (!el || !('IntersectionObserver' in window)) return
  observer = new IntersectionObserver(
    (entries) => {
      if (entries.some((e) => e.isIntersecting) && list.hasNextPage.value && !list.isFetchingNextPage.value) void list.fetchNextPage()
    },
    { rootMargin: '600px 0px' },
  )
  observer.observe(el)
})
onBeforeUnmount(() => observer?.disconnect())

const infoOpen = ref(false)
const barcodeOpen = ref(false)
function barcodeFound(f: FoodRow): void {
  barcodeOpen.value = false
  void router.push({ name: 'nutrition-food', params: { id: f.id } })
}
function barcodeCreate(code: string): void {
  barcodeOpen.value = false
  void router.push({ name: 'nutrition-food-new', query: { barcode: code } })
}
const sourceBands = computed(() => SOURCES.map((s) => ({ label: words.source(s), value: t(`nutrition.pantry.sourceRank.${s}`), tone: SOURCE_TONE[s] })))
const newFood = computed(() => ({ name: 'nutrition-food-new', query: state.value.q.trim() ? { name: state.value.q.trim() } : {} }))
</script>

<template>
  <PageFeed :title="t('nutrition.foods.title')" :eyebrow="t('nutrition.tabs')" eyebrow-tone="kcal" :heading="t('nutrition.foods.title')" :window="countText">
    <template #actions>
      <span class="flex lg:hidden">
        <MpTopbarButton icon="regular-barcode" :label="t('nutrition.barcode.open')" @click="barcodeOpen = true" />
        <MpTopbarButton :icon="SORT_ICON[state.sort]" :label="t('nutrition.foods.sort', { sort: sortLabel })" @click="sortOpen = true" />
        <MpTopbarButton icon="regular-plus" :label="t('nutrition.food.new')" :to="newFood" />
      </span>
    </template>
    <template #header-actions>
      <MpButton variant="secondary" size="sm" icon="regular-barcode" @click="barcodeOpen = true">{{ t('nutrition.barcode.open') }}</MpButton>
      <MpButton variant="secondary" size="sm" :icon="SORT_ICON[state.sort]" @click="sortOpen = true">{{ sortLabel }}</MpButton>
      <MpButton variant="primary" size="sm" icon="bold-plus" :to="newFood">{{ t('nutrition.food.new') }}</MpButton>
    </template>

    <template #filters>
      <NutritionTabs current="foods" />
      <MpInputGroup icon="regular-magnifying-glass" size="lg">
        <MpInput
          v-model="text"
          type="search"
          size="lg"
          autocomplete="off"
          enterkeyhint="search"
          :placeholder="t('nutrition.foods.search')"
          :aria-label="t('nutrition.foods.search')"
          @keydown="onSearchKey"
        />
        <template v-if="text" #trailing>
          <MpButton variant="ghost" size="sm" icon="regular-x" :label="t('nutrition.foods.clear')" @click="text = ''" />
        </template>
      </MpInputGroup>
      <MpSubbar ref="subbar">
        <MpChip v-for="s in SOURCES" :key="s" :pressed="state.sources.includes(s)" :tone="SOURCE_TONE[s]" :dot="!!SOURCE_TONE[s]" @click="toggleSource(s)">{{ words.source(s) }}</MpChip>
        <MpChip :pressed="state.hasPortions" @click="update({ hasPortions: !state.hasPortions })">{{ t('nutrition.foods.filters.portions') }}</MpChip>
        <MpChip :pressed="state.recent" @click="update({ recent: !state.recent })">{{ t('nutrition.foods.filters.recent') }}</MpChip>
        <MpChip :pressed="state.favourite" @click="update({ favourite: !state.favourite })">{{ t('nutrition.foods.filters.favourite') }}</MpChip>
        <MpChip :pressed="state.archived" variant="outline" @click="update({ archived: !state.archived })">{{ t('nutrition.foods.filters.archived') }}</MpChip>
        <template v-if="stale" #end><MpSpinner size="sm" :label="t('nutrition.pantry.loading')" /></template>
      </MpSubbar>
    </template>

    <template v-if="list.isPending.value">
      <MpList>
        <MpSkeletonRow v-for="i in 6" :key="i" />
      </MpList>
    </template>
    <MpEmpty v-else-if="list.isError.value" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('nutrition.error.title')" :text="t('nutrition.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="list.refetch()">{{ t('nutrition.pantry.retry') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty
      v-else-if="total === 0 && !state.q && !narrowed"
      variant="card"
      tone="kcal"
      icon="duotone-bowl-food"
      :title="t('nutrition.foods.empty.title')"
      :text="t('nutrition.foods.empty.text')"
    >
      <template #actions><MpButton variant="secondary" icon="bold-plus" :to="{ name: 'nutrition-food-new' }">{{ t('nutrition.food.new') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty
      v-else-if="total === 0"
      variant="card"
      tone="kcal"
      icon="duotone-magnifying-glass"
      :title="state.q ? t('nutrition.foods.none.titleQ', { q: state.q }) : t('nutrition.foods.none.title')"
      :text="state.q ? t('nutrition.foods.none.textQ') : t('nutrition.foods.none.text')"
    >
      <template #actions>
        <MpButton v-if="state.q" variant="secondary" icon="bold-plus" :to="newFood">{{ t('nutrition.foods.none.add', { q: state.q }) }}</MpButton>
        <MpButton v-if="narrowed" variant="secondary" icon="regular-funnel-simple-x" @click="resetAll">{{ t('nutrition.foods.none.reset') }}</MpButton>
      </template>
    </MpEmpty>
    <template v-else>
      <MpList :title="state.archived ? t('nutrition.foods.archivedTitle') : t('nutrition.foods.listTitle')" :count="countText">
        <MpRow
          v-for="f in rows"
          :key="f.id"
          :to="{ name: 'nutrition-food', params: { id: f.id } }"
          :title="f.name"
          :dot="dominantMacro(macrosOf(f.per_100g)) ?? 'kcal'"
          :trailing="f.per_100g.kcal === null ? null : fmtKcal(f.per_100g.kcal)"
          trailing-unit="kcal"
          :trailing-sub="t('nutrition.pantry.per100')"
        >
          <template #sub>
            <MpBadge :tone="f.source ? SOURCE_TONE[f.source] : undefined" size="sm">{{ words.source(f.source) }}</MpBadge>
            <MpBadge v-if="!f.own" size="sm" variant="outline">{{ f.provenance ? words.dataset(f.provenance) : t('nutrition.pantry.shared') }}</MpBadge>
            <MpIcon v-if="f.favourite" name="fill-star" :label="t('nutrition.foods.isFavourite')" />{{ rowSub(f) }}
          </template>
        </MpRow>
      </MpList>
      <div ref="sentinel" class="flex flex-col items-center gap-2 py-2">
        <MpButton v-if="list.hasNextPage.value" variant="ghost" size="sm" :loading="list.isFetchingNextPage.value" @click="list.fetchNextPage()">
          {{ list.isFetchingNextPage.value ? t('nutrition.pantry.loading') : t('nutrition.foods.more') }}
        </MpButton>
        <MpListDate v-else-if="rows.length > 12">{{ t('nutrition.foods.end') }}</MpListDate>
      </div>
    </template>

    <template #aside>
      <MpCard
        class="hidden lg:flex"
        :title="t('nutrition.foods.pantry')"
        icon="duotone-bowl-food"
        tone="kcal"
        :info="t('nutrition.foods.sourceInfo')"
        :info-open="infoOpen"
        @info="infoOpen = true"
      >
        <div class="flex flex-col gap-3">
          <MpKpiGrid :cols="3">
            <MpKpi size="sm" tone="kcal" :label="t('nutrition.foods.kpi.foods')" :value="first ? num(first.pantry.foods) : null" />
            <MpKpi size="sm" tone="accent" :label="t('nutrition.foods.kpi.own')" :value="first ? num(first.pantry.own) : null" />
            <MpKpi size="sm" tone="info" :label="t('nutrition.foods.kpi.catalogue')" :value="first ? num(first.pantry.catalogue) : null" />
          </MpKpiGrid>
          <MpCardNote>{{ t('nutrition.foods.rankNote') }}</MpCardNote>
          <MpCardNote>{{ t('nutrition.foods.catalogueNote') }}</MpCardNote>
        </div>
      </MpCard>
    </template>
  </PageFeed>

  <MpSheet v-model:open="barcodeOpen" :title="t('nutrition.barcode.title')" icon="duotone-barcode" tone="kcal">
    <BarcodeEntry v-if="barcodeOpen" @found="barcodeFound" @create="barcodeCreate" />
  </MpSheet>
  <MpSheet v-model:open="sortOpen" :title="t('nutrition.foods.sortTitle')" variant="menu">
    <div role="menu" :aria-label="t('nutrition.foods.sortTitle')">
      <MpMenuItem
        v-for="key in FOOD_SORTS"
        :key="key"
        :label="t(`nutrition.foods.sorts.${key}`)"
        :sub="t(`nutrition.foods.sortSub.${key}`)"
        :icon="SORT_ICON[key]"
        :checked="state.sort === key"
        @click="setSort(key)"
      />
    </div>
  </MpSheet>
  <MpSheet v-model:open="infoOpen" variant="info" :title="t('nutrition.foods.sourceInfo')">
    <MpInfoSheet
      :term="t('nutrition.foods.sourceInfo')"
      :def="t('nutrition.foods.sourceDef')"
      icon="duotone-shield-check"
      tone="info"
      :bands-label="t('nutrition.foods.sourceBands')"
      :bands="sourceBands"
    />
  </MpSheet>
</template>
