<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpEmpty, MpList, MpRow, MpSearch, MpSheet, MpSkeletonRow, type SearchItem } from '../../../components/ui'
import { useFoodSearchQuery, useFoodSuggestionsQuery, type FoodRow } from '../../../api/nutrition'
import { kcal as fmtKcal } from '../../../lib/format'
import { dominantMacro, gramsText, macrosOf, usePantryWords } from './pantry'

/**
 * Pick a food from the pantry (the recipe builder's "Add an ingredient"): the add flow's own search -
 * folded both ways (đ = dj), one's own foods first, the user picks (never a fuzzy auto-pick) - and,
 * before anything is typed, what was used lately and the starred foods. Arrow keys move, Enter
 * picks, Escape closes.
 */
const props = defineProps<{ title: string; subtitle?: string; exclude?: number[] }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ pick: [food: FoodRow] }>()
const { t } = useI18n()
const words = usePantryWords()

const q = ref('')
const root = ref<HTMLElement | null>(null)
watch(open, async (o) => {
  if (!o) return
  q.value = ''
  await nextTick()
  // after the sheet has put focus on its first control
  setTimeout(() => root.value?.querySelector<HTMLInputElement>('input')?.focus(), 30)
})

const search = useFoodSearchQuery(() => ({ q: q.value.trim(), limit: 15 }))
const suggestions = useFoodSuggestionsQuery(null)
const typed = computed(() => q.value.trim().length > 0)

function meta(f: FoodRow): string {
  const parts = [`${words.macroShort('protein')} ${gramsText(f.per_100g.protein_g)} g`]
  if (f.countable) parts.push(`${words.amount(1, f.countable.unit)} = ${gramsText(f.countable.grams)} g`)
  if (!f.own) parts.push(t('nutrition.pantry.shared'))
  return parts.join(' · ')
}
const found = computed(() => (search.data.value?.foods ?? []).filter((f) => !props.exclude?.includes(f.id)))
const items = computed<Array<SearchItem & { food: FoodRow }>>(() =>
  found.value.map((f) => ({
    id: f.id,
    name: f.name,
    meta: meta(f),
    value: f.per_100g.kcal === null ? '—' : fmtKcal(f.per_100g.kcal),
    unit: 'kcal',
    recent: f.last_used !== null && f.uses_90d > 0,
    icon: 'duotone-bowl-food' as const,
    tone: dominantMacro(macrosOf(f.per_100g)) ?? 'kcal',
    food: f,
  })),
)

const groups = computed(() => {
  const s = suggestions.data.value
  if (!s) return []
  const seen = new Set<number>(props.exclude ?? [])
  const pick = (rows: FoodRow[]) => rows.filter((f) => !seen.has(f.id) && (seen.add(f.id), true)).slice(0, 8)
  return [
    { key: 'recent', title: t('nutrition.pantry.picker.recent'), rows: pick(s.recent) },
    { key: 'frequent', title: t('nutrition.pantry.picker.frequent'), rows: pick(s.frequent) },
    { key: 'favourites', title: t('nutrition.pantry.picker.favourites'), rows: pick(s.favourites) },
  ].filter((g) => g.rows.length)
})

function choose(food: FoodRow): void {
  emit('pick', food)
  open.value = false
}
</script>

<template>
  <MpSheet v-model:open="open" :title="title" :subtitle="subtitle" icon="duotone-magnifying-glass" tone="kcal" size="full">
    <div ref="root" class="flex flex-col gap-4">
      <MpSearch
        v-model="q"
        :items="items"
        size="lg"
        :placeholder="t('nutrition.pantry.picker.placeholder')"
        :label="t('nutrition.pantry.picker.placeholder')"
        :empty-text="search.isFetching.value ? t('nutrition.pantry.loading') : t('nutrition.pantry.picker.none', { q: q.trim() })"
        @select="(item) => choose(item.food)"
      />
      <template v-if="!typed">
        <template v-if="suggestions.isPending.value">
          <MpList><MpSkeletonRow v-for="i in 4" :key="i" /></MpList>
        </template>
        <MpEmpty v-else-if="!groups.length" size="sm" icon="duotone-magnifying-glass" tone="kcal" :title="t('nutrition.pantry.picker.emptyTitle')" :text="t('nutrition.pantry.picker.emptyText')" />
        <MpList v-for="g in groups" :key="g.key" :title="g.title">
          <MpRow
            v-for="f in g.rows"
            :key="f.id"
            as="button"
            size="sm"
            :title="f.name"
            :sub="meta(f)"
            :dot="dominantMacro(macrosOf(f.per_100g)) ?? 'kcal'"
            :trailing="f.per_100g.kcal === null ? null : fmtKcal(f.per_100g.kcal)"
            trailing-unit="kcal"
            :trailing-sub="t('nutrition.pantry.per100')"
            @click="choose(f)"
          />
        </MpList>
      </template>
    </div>
  </MpSheet>
</template>
