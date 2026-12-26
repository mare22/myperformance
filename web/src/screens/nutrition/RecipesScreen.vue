<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { useRoute, useRouter } from 'vue-router'
import {
  MpButton,
  MpCard,
  MpCardGrid,
  MpCardNote,
  MpChip,
  MpEmpty,
  MpInput,
  MpInputGroup,
  MpList,
  MpRow,
  MpSection,
  MpSkeleton,
  MpSpinner,
  MpSubbar,
  MpTopbarButton,
} from '../../components/ui'
import { useRecipesQuery, useWishRecipeMutation, type RecipeView } from '../../api/nutrition'
import { PageFeed } from '../../layouts/templates'
import { kcal as fmtKcal, num } from '../../lib/format'
import { toast } from '../../lib/toast'
import NutritionTabs from './NutritionTabs.vue'
import RecipeCard from './pantry/RecipeCard.vue'
import RecipeLogSheet from './pantry/RecipeLogSheet.vue'
import { setWishedInCache, usePantryWords } from './pantry/pantry'

/**
 * Recipes (`/nutrition/recipes`): the recipe book. Today first: the recipes logged most lately on
 * top (what is likely to be eaten again), then the whole book A-Z. A card says what a serving is
 * (exact kcal and the macros), carries the heart - a wish for next week's meal plan - and logs a
 * serving in two taps. The search (folded: đ = dj) and the chips live in the URL (`?q=`,
 * `?wished=1`, `?archived=1`). Desktop: the wish list beside the book.
 */
const { t } = useI18n()
const words = usePantryWords()
const route = useRoute()
const router = useRouter()
const qc = useQueryClient()

const q = computed(() => (typeof route.query.q === 'string' ? route.query.q : ''))
const wishedOnly = computed(() => route.query.wished === '1')
const archived = computed(() => route.query.archived === '1')
function setQuery(patch: Record<string, string | undefined>): void {
  void router.replace({ query: { ...route.query, ...patch } })
}

const query = useRecipesQuery(() => ({ q: q.value.trim() || undefined, archived: archived.value || undefined }))
const all = computed<RecipeView[]>(() => query.data.value?.recipes ?? [])
const stale = computed(() => query.isPlaceholderData.value)
const shown = computed(() => (wishedOnly.value ? all.value.filter((r) => r.wished) : all.value))
const wishes = computed(() => all.value.filter((r) => r.wished))

/** Recently logged first: the three last logged in the past 30 days (only on the plain book). */
const RECENT = 3
const recent = computed(() => {
  if (q.value || wishedOnly.value || archived.value) return []
  return [...all.value]
    .filter((r) => r.last_logged && r.loggable)
    .sort((a, b) => (b.last_logged ?? '').localeCompare(a.last_logged ?? ''))
    .slice(0, RECENT)
})

// ---- search ---------------------------------------------------------------------------------------
const text = ref(q.value)
let timer: ReturnType<typeof setTimeout> | undefined
watch(text, (v) => {
  clearTimeout(timer)
  timer = setTimeout(() => setQuery({ q: v.trim() || undefined }), 220)
})
watch(q, (v) => {
  if (v.trim() !== text.value.trim()) text.value = v
})
onBeforeUnmount(() => clearTimeout(timer))
function onSearchKey(event: KeyboardEvent): void {
  if (event.key === 'Enter') {
    event.preventDefault()
    const top = shown.value[0]
    if (top && !stale.value && q.value.trim() === text.value.trim()) void router.push({ name: 'nutrition-recipe', params: { id: top.id } })
  } else if (event.key === 'Escape' && text.value) {
    text.value = ''
  }
}

// ---- the heart ------------------------------------------------------------------------------------
const wish = useWishRecipeMutation()
async function toggleWish(r: RecipeView): Promise<void> {
  const next = !r.wished
  setWishedInCache(qc, r.id, next)
  try {
    await wish.mutateAsync({ id: r.id, wished: next })
    toast({
      title: next ? t('nutrition.recipe.wished', { name: r.name }) : t('nutrition.recipe.unwished', { name: r.name }),
      tone: next ? 'ok' : 'info',
      action: next ? { label: t('nutrition.recipes.toPlan'), run: () => void router.push({ name: 'nutrition-plan' }) } : undefined,
    })
  } catch {
    setWishedInCache(qc, r.id, !next)
    toast({ title: t('nutrition.pantry.errors.failed'), tone: 'watch' })
  }
}

// ---- log a serving ------------------------------------------------------------------------------------
const logging = ref<RecipeView | null>(null)
const logOpen = ref(false)
function openLog(r: RecipeView): void {
  logging.value = r
  logOpen.value = true
}

const windowText = computed(() => {
  const d = query.data.value
  if (!d) return undefined
  return t('nutrition.recipes.count', { n: num(d.count), loggable: num(d.loggable) }, d.count)
})
</script>

<template>
  <PageFeed :title="t('nutrition.recipes.title')" :eyebrow="t('nutrition.tabs')" eyebrow-tone="kcal" :heading="t('nutrition.recipes.title')" :window="windowText">
    <template #actions>
      <span class="flex lg:hidden">
        <MpTopbarButton icon="regular-plus" :label="t('nutrition.recipe.new')" :to="{ name: 'nutrition-recipe-new' }" />
      </span>
    </template>
    <template #header-actions>
      <MpButton variant="primary" size="sm" icon="bold-plus" :to="{ name: 'nutrition-recipe-new' }">{{ t('nutrition.recipe.new') }}</MpButton>
    </template>

    <template #filters>
      <NutritionTabs current="recipes" />
      <MpInputGroup icon="regular-magnifying-glass" size="lg">
        <MpInput
          v-model="text"
          type="search"
          size="lg"
          autocomplete="off"
          enterkeyhint="search"
          :placeholder="t('nutrition.recipes.search')"
          :aria-label="t('nutrition.recipes.search')"
          @keydown="onSearchKey"
        />
        <template v-if="text" #trailing>
          <MpButton variant="ghost" size="sm" icon="regular-x" :label="t('nutrition.foods.clear')" @click="text = ''" />
        </template>
      </MpInputGroup>
      <MpSubbar>
        <MpChip :pressed="!wishedOnly && !archived" @click="setQuery({ wished: undefined, archived: undefined })">{{ t('nutrition.recipes.filters.all') }}</MpChip>
        <MpChip :pressed="wishedOnly" tone="accent" @click="setQuery({ wished: wishedOnly ? undefined : '1', archived: undefined })">
          {{ t('nutrition.recipes.filters.wished', { n: num(wishes.length) }) }}
        </MpChip>
        <MpChip :pressed="archived" variant="outline" @click="setQuery({ archived: archived ? undefined : '1', wished: undefined })">{{ t('nutrition.recipes.filters.archived') }}</MpChip>
        <template v-if="stale" #end><MpSpinner size="sm" :label="t('nutrition.pantry.loading')" /></template>
      </MpSubbar>
    </template>

    <MpCardGrid v-if="query.isPending.value">
      <MpSkeleton v-for="i in 4" :key="i" shape="card" />
    </MpCardGrid>
    <MpEmpty v-else-if="query.isError.value" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('nutrition.error.title')" :text="t('nutrition.error.text')">
      <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('nutrition.pantry.retry') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty
      v-else-if="!all.length && !q && !archived"
      variant="card"
      tone="kcal"
      icon="duotone-cooking-pot"
      :title="t('nutrition.recipes.empty.title')"
      :text="t('nutrition.recipes.empty.text')"
    >
      <template #actions><MpButton variant="secondary" icon="bold-plus" :to="{ name: 'nutrition-recipe-new' }">{{ t('nutrition.recipe.new') }}</MpButton></template>
    </MpEmpty>
    <MpEmpty
      v-else-if="!shown.length"
      variant="card"
      tone="kcal"
      icon="duotone-magnifying-glass"
      :title="q ? t('nutrition.recipes.none.titleQ', { q }) : wishedOnly ? t('nutrition.recipes.none.wished') : t('nutrition.recipes.none.archived')"
      :text="wishedOnly ? t('nutrition.recipes.none.wishedText') : undefined"
    >
      <template v-if="q" #actions>
        <MpButton variant="secondary" icon="regular-x" @click="text = ''">{{ t('nutrition.foods.clear') }}</MpButton>
      </template>
    </MpEmpty>
    <template v-else>
      <template v-if="recent.length">
        <MpSection size="sm" :eyebrow="t('nutrition.recipes.recent')" eyebrow-tone="kcal" />
        <MpCardGrid>
          <RecipeCard v-for="r in recent" :key="`recent-${r.id}`" :recipe="r" @wish="toggleWish(r)" @log="openLog(r)" />
        </MpCardGrid>
        <MpSection size="sm" :eyebrow="t('nutrition.recipes.all')" />
      </template>
      <MpCardGrid>
        <RecipeCard v-for="r in shown" :key="r.id" :recipe="r" @wish="toggleWish(r)" @log="openLog(r)" />
      </MpCardGrid>
    </template>

    <template #aside>
      <MpCard
        class="hidden lg:flex"
        :title="t('nutrition.recipes.wishes.title')"
        icon="duotone-heart"
        tone="accent"
        :action-label="t('nutrition.recipes.toPlan')"
        :action-to="{ name: 'nutrition-plan' }"
      >
        <MpList v-if="wishes.length">
          <MpRow
            v-for="r in wishes"
            :key="r.id"
            size="sm"
            :title="r.name"
            :sub="words.servings(r.servings)"
            :to="{ name: 'nutrition-recipe', params: { id: r.id } }"
            :trailing="r.per_serving?.kcal === null || r.per_serving?.kcal === undefined ? null : fmtKcal(r.per_serving.kcal)"
            trailing-unit="kcal"
          />
        </MpList>
        <MpCardNote v-else>{{ t('nutrition.recipes.wishes.empty') }}</MpCardNote>
      </MpCard>
    </template>
  </PageFeed>

  <RecipeLogSheet v-model:open="logOpen" :recipe="logging" />
</template>
