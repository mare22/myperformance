<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import {
  MpAlert,
  MpBignum,
  MpButton,
  MpCard,
  MpCardNote,
  MpEmpty,
  MpField,
  MpInput,
  MpInputGroup,
  MpKpi,
  MpKpiGrid,
  MpList,
  MpMenuItem,
  MpRow,
  MpSheet,
  MpSkeleton,
  MpTable,
  MpTopbarButton,
  type TableColumn,
} from '../../components/ui'
import {
  nutritionKeys,
  useArchiveRecipeMutation,
  usePatchRecipeMutation,
  useRecipeQuery,
  useWishRecipeMutation,
  type RecipeView,
} from '../../api/nutrition'
import { toApiError } from '../../api/errors'
import { PageDetail } from '../../layouts/templates'
import { dateWeekday, kcal as fmtKcal, num, parseDecimal, pct } from '../../lib/format'
import { toast } from '../../lib/toast'
import { beforeRecipe } from '../../router/previous'
import MacroSplit from './pantry/MacroSplit.vue'
import RecipeForm from './pantry/RecipeForm.vue'
import RecipeLogSheet from './pantry/RecipeLogSheet.vue'
import { dominantMacro, fieldCodes, gramsText, macrosOf, MACROS, refusal, setWishedInCache, usePantryWords, type MacroKey } from './pantry/pantry'

/**
 * One recipe (`/nutrition/recipes/:id`): what a serving is - exact, the costed total over the
 * servings - with its macros and their energy split, then "Dodaj u dnevnik" one tap away; the
 * ingredients with their grams and their share of the pot; per 100 g only once the cooked dish was
 * weighed (and why not otherwise, with the scale's number one field away); the heart for next
 * week's plan. `?edit=1` opens the builder (a view in the URL: back leaves the form).
 */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const words = usePantryWords()
const route = useRoute()
const router = useRouter()
const qc = useQueryClient()

const id = computed(() => Number(props.id))
const query = useRecipeQuery(id)
const recipe = computed(() => query.data.value)
const notFound = computed(() => query.isError.value && toApiError(query.error.value).status === 404)
const per = computed(() => recipe.value?.per_serving ?? null)
const perMacros = computed(() => macrosOf(per.value))
const per100Macros = computed(() => macrosOf(recipe.value?.per_100g))

const editing = computed({
  get: () => route.query.edit === '1' && !!recipe.value && !recipe.value.archived,
  set: (on: boolean) => void router.replace({ query: { ...route.query, edit: on ? '1' : undefined } }),
})
const back = computed<RouteLocationRaw>(() => {
  const prev = typeof window !== 'undefined' ? (window.history.state?.back as string | null | undefined) : null
  return prev && beforeRecipe(prev) ? prev : { name: 'nutrition-recipes' }
})
const sub = computed(() => {
  const r = recipe.value
  if (!r) return undefined
  const parts = [words.servings(r.servings)]
  if (r.cooked_g !== null) parts.push(t('nutrition.recipe.cookedShort', { g: num(r.cooked_g) }))
  return parts.join(' · ')
})

// ---- the heart ------------------------------------------------------------------------------------
const wish = useWishRecipeMutation()
async function toggleWish(): Promise<void> {
  const r = recipe.value
  if (!r) return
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

// ---- retire (undo) / restore --------------------------------------------------------------------------
const menuOpen = ref(false)
const archive = useArchiveRecipeMutation()
const patch = usePatchRecipeMutation()
async function retire(): Promise<void> {
  const r = recipe.value
  if (!r) return
  menuOpen.value = false
  try {
    await archive.mutateAsync({ id: r.id })
    void router.push(back.value)
    toast({ title: t('nutrition.recipe.archived', { name: r.name }), tone: 'info', action: { label: t('nutrition.pantry.undo'), run: () => void restore(r) } })
  } catch {
    toast({ title: t('nutrition.pantry.errors.failed'), tone: 'watch' })
  }
}
async function restore(r: RecipeView): Promise<void> {
  menuOpen.value = false
  try {
    const outcome = await patch.mutateAsync({ id: r.id, patch: { archived: false } })
    if (outcome.status === 'sent') qc.setQueryData(nutritionKeys.recipe(r.id), outcome.data.recipe)
    toast({ title: t('nutrition.recipe.restored', { name: r.name }), tone: 'ok' })
  } catch {
    toast({ title: t('nutrition.pantry.errors.failed'), tone: 'watch' })
  }
}

// ---- edit -------------------------------------------------------------------------------------------
const formRef = ref<InstanceType<typeof RecipeForm> | null>(null)
function saved(next: RecipeView | null): void {
  if (next) qc.setQueryData(nutritionKeys.recipe(next.id), next)
  editing.value = false
  toast(next ? { title: t('nutrition.recipe.saved'), tone: 'ok' } : { title: t('nutrition.pantry.queued'), tone: 'info' })
}

// ---- the cooked weight, one field away -----------------------------------------------------------------
const weigh = ref('')
watch(id, () => (weigh.value = ''))
const weighError = ref<string | null>(null)
async function saveWeight(): Promise<void> {
  const r = recipe.value
  const g = parseDecimal(weigh.value)
  if (!r || g === null) return
  weighError.value = null
  if (Number.isNaN(g) || g <= 0 || g > 100000) {
    weighError.value = words.error('between')
    return
  }
  try {
    const outcome = await patch.mutateAsync({ id: r.id, patch: { cooked_g: g, updated_at: r.updated_at ?? undefined } })
    if (outcome.status === 'sent') qc.setQueryData(nutritionKeys.recipe(r.id), outcome.data.recipe)
    weigh.value = ''
    toast({ title: t('nutrition.recipe.weighed'), tone: 'ok' })
  } catch (error) {
    weighError.value = refusal(error).status === 409 ? t('nutrition.recipe.form.stale') : words.error(Object.values(fieldCodes(error))[0] ?? 'failed')
    if (refusal(error).status === 409) void query.refetch()
  }
}

// ---- log ----------------------------------------------------------------------------------------------
const logOpen = ref(false)

// ---- ingredients -----------------------------------------------------------------------------------------
type ItemRow = { key: string; name: string; amount: string; kcal: number | null; share: number | null; protein: number | null; tone: MacroKey | undefined }
const total = computed(() => recipe.value?.totals?.kcal ?? recipe.value?.lower_bound?.kcal ?? null)
const rows = computed<ItemRow[]>(() => {
  const r = recipe.value
  if (!r) return []
  const out: ItemRow[] = (r.items ?? []).map((i) => {
    const amount =
      i.unit && i.unit !== 'g' && i.qty !== null
        ? `${words.amount(i.qty, i.unit)}${i.grams !== null ? ` · ${gramsText(i.grams)} g` : ''}`
        : i.grams !== null
          ? `${gramsText(i.grams)} g`
          : i.line
    return {
      key: `i${i.id}`,
      name: i.food_id === null && !i.name ? i.line : (i.name ?? i.line),
      amount: i.kcal === null ? `${amount} · ${t('nutrition.recipe.itemNotCosted')}` : amount,
      kcal: i.kcal,
      share: i.kcal !== null && total.value ? i.kcal / total.value : null,
      protein: i.protein_g,
      tone: dominantMacro({ protein: i.protein_g, carbs: i.carb_g, fat: i.fat_g }),
    }
  })
  for (const [n, u] of r.unresolved.entries()) {
    const line = typeof u.line === 'string' ? u.line : String(n + 1)
    out.push({ key: `u${n}`, name: line, amount: t('nutrition.recipe.itemNotCosted'), kcal: null, share: null, protein: null, tone: undefined })
  }
  return out
})
const columns = computed<TableColumn<ItemRow>[]>(() => [
  { key: 'name', label: t('nutrition.recipe.table.item'), title: true, format: (r) => r.name, sub: (r) => r.amount },
  { key: 'kcal', label: 'kcal', num: true, format: (r) => (r.kcal === null ? null : fmtKcal(r.kcal)), bar: (r) => (r.share === null ? undefined : { value: r.share, tone: r.tone ?? 'kcal' }) },
  { key: 'share', label: t('nutrition.recipe.table.share'), num: true, format: (r) => (r.share === null ? null : pct(r.share)) },
  { key: 'protein', label: t('nutrition.recipe.table.protein'), num: true, format: (r) => (r.protein === null ? null : gramsText(r.protein)), unit: 'g' },
])
const foot = computed(() => {
  const r = recipe.value
  const totals = r?.totals ?? r?.lower_bound ?? null
  return {
    name: t('nutrition.recipe.table.total'),
    kcal: totals?.kcal === null || totals?.kcal === undefined ? null : `${r?.totals ? '' : '≥ '}${fmtKcal(totals.kcal)}`,
    share: '',
    protein: totals?.protein_g === null || totals?.protein_g === undefined ? null : `${gramsText(totals.protein_g)} g`,
  }
})

// ---- words ------------------------------------------------------------------------------------------
const massWhy = computed(() => {
  const r = recipe.value
  if (!r) return ''
  const b = r.mass_basis
  if (b.code === 'no_servings') return t('nutrition.recipe.mass.noServings')
  if (b.code === 'raw') return t('nutrition.recipe.mass.raw', { raw: num(b.raw_g), serving: b.raw_serving_g === null ? '—' : num(b.raw_serving_g) })
  if (b.code === 'unknown') return t('nutrition.recipe.mass.unknown')
  return ''
})
const notLoggable = computed(() => {
  const r = recipe.value
  if (!r || r.loggable) return null
  if (r.caveats.includes('no_servings')) return t('nutrition.recipe.mass.noServings')
  if (r.lines_costed < r.lines) return t('nutrition.recipe.notCosted', { n: r.lines - r.lines_costed }, r.lines - r.lines_costed)
  return t('nutrition.recipe.notLoggable')
})
const caveatTexts = computed(() =>
  (recipe.value?.caveats ?? []).filter((c) => ['waiting_for_answer', 'needs_input', 'low_confidence_line'].includes(c)).map((c) => t(`nutrition.recipe.caveats.${c}`)),
)
</script>

<template>
  <PageDetail :title="recipe?.name ?? t('nutrition.recipe.title')" :sub="sub" :back="back">
    <template v-if="recipe" #actions>
      <template v-if="!editing">
        <MpTopbarButton
          v-if="!recipe.archived"
          :icon="recipe.wished ? 'fill-heart' : 'regular-heart'"
          :tone="recipe.wished ? 'accent' : undefined"
          :label="recipe.wished ? t('nutrition.recipe.unwish') : t('nutrition.recipe.wish')"
          @click="toggleWish"
        />
        <MpTopbarButton v-if="!recipe.archived" icon="regular-pencil-simple" :label="t('nutrition.recipe.edit')" @click="editing = true" />
        <MpTopbarButton icon="regular-dots-three-vertical" :label="t('nutrition.pantry.more')" @click="menuOpen = true" />
      </template>
      <MpTopbarButton v-else icon="regular-check" tone="accent" :label="t('nutrition.pantry.save')" @click="formRef?.save()" />
    </template>

    <template #hero>
      <template v-if="query.isPending.value">
        <MpSkeleton shape="card" />
        <MpSkeleton shape="row" />
      </template>
      <MpEmpty v-else-if="notFound" variant="card" tone="kcal" icon="duotone-cooking-pot" :title="t('nutrition.recipe.notFound.title')" :text="t('nutrition.recipe.notFound.text')">
        <template #actions><MpButton variant="secondary" :to="{ name: 'nutrition-recipes' }">{{ t('nutrition.recipe.notFound.back') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty v-else-if="query.isError.value" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('nutrition.error.title')" :text="t('nutrition.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('nutrition.pantry.retry') }}</MpButton></template>
      </MpEmpty>
      <RecipeForm v-else-if="recipe && editing" ref="formRef" :recipe="recipe" @saved="saved" @cancel="editing = false" />
      <template v-else-if="recipe">
        <MpAlert v-if="recipe.archived" tone="info" :text="t('nutrition.recipe.isArchived')">
          <template #end><MpButton variant="ghost" size="sm" @click="restore(recipe)">{{ t('nutrition.recipe.restore') }}</MpButton></template>
        </MpAlert>
        <MpAlert v-if="notLoggable && !recipe.archived" tone="watch" :text="notLoggable">
          <template #end><MpButton variant="ghost" size="sm" @click="editing = true">{{ t('nutrition.recipe.edit') }}</MpButton></template>
        </MpAlert>
        <MpCard :title="t('nutrition.recipe.perServing')" icon="duotone-fire" tone="kcal" :window="words.servings(recipe.servings)">
          <div class="flex flex-col gap-4">
            <div class="grid gap-4 lg:grid-cols-2 lg:gap-8 items-center">
              <div class="flex flex-col gap-4 min-w-0">
                <MpBignum
                  :value="per?.kcal === null || per?.kcal === undefined ? null : fmtKcal(per.kcal)"
                  unit="kcal"
                  variant="tone"
                  :base="recipe.serving_g !== null ? t('nutrition.recipe.servingIs', { g: num(recipe.serving_g) }) : t('nutrition.recipe.massUnknownShort')"
                />
                <MpKpiGrid :cols="3">
                  <MpKpi v-for="m in MACROS" :key="m" size="sm" :tone="m" :label="words.macroTile(m)" :value="perMacros[m] === null ? null : gramsText(perMacros[m])" unit="g" />
                </MpKpiGrid>
              </div>
              <MacroSplit :macros="perMacros" />
            </div>
            <MpCardNote v-for="c in caveatTexts" :key="c" tone="info">{{ c }}</MpCardNote>
          </div>
        </MpCard>
      </template>
    </template>

    <template v-if="recipe && !editing && !recipe.archived" #headline>
      <div class="grid grid-cols-1 lg:grid-cols-[auto_minmax(0,1fr)]">
        <MpButton variant="primary" size="lg" icon="bold-plus" block :disabled="!recipe.loggable" @click="logOpen = true">{{ t('nutrition.pantry.log.action') }}</MpButton>
      </div>
    </template>

    <template v-if="recipe && !editing">
      <MpCard :title="t('nutrition.recipe.items')" icon="duotone-list-plus" tone="kcal" :window="t('nutrition.recipe.form.itemCount', { n: rows.length }, rows.length)">
        <MpTable v-if="rows.length" :columns="columns" :rows="rows" :row-key="(r) => r.key" :foot="foot" density="compact" />
        <MpEmpty v-else size="sm" icon="duotone-bowl-food" tone="kcal" :title="t('nutrition.recipe.form.noItems')" />
        <MpCardNote>{{ t('nutrition.recipe.frozenNote') }}</MpCardNote>
      </MpCard>
    </template>

    <template v-if="recipe && !editing" #aside>
      <MpCard :title="t('nutrition.recipe.per100')" icon="duotone-scales" tone="weight">
        <div class="flex flex-col gap-3">
          <template v-if="recipe.per_100g">
            <MpBignum size="sm" :value="recipe.per_100g.kcal === null ? null : fmtKcal(recipe.per_100g.kcal)" unit="kcal" :base="t('nutrition.recipe.cookedIs', { g: num(recipe.cooked_g) })" />
            <MpList>
              <MpRow
                v-for="m in MACROS"
                :key="m"
                size="sm"
                :dot="m"
                :title="words.macro(m)"
                :trailing="per100Macros[m] === null ? null : gramsText(per100Macros[m])"
                :trailing-unit="per100Macros[m] === null ? undefined : 'g'"
              />
            </MpList>
          </template>
          <template v-else>
            <MpCardNote>{{ t('nutrition.recipe.per100Why') }}</MpCardNote>
            <MpCardNote v-if="massWhy">{{ massWhy }}</MpCardNote>
          </template>
          <form v-if="!recipe.archived" class="flex flex-col gap-2" novalidate @submit.prevent="saveWeight">
            <MpField :label="recipe.cooked_g === null ? t('nutrition.recipe.weigh') : t('nutrition.recipe.reweigh')" :error="weighError ?? undefined" :hint="t('nutrition.recipe.weighHint')">
              <MpInputGroup unit="g">
                <MpInput v-model="weigh" num align="end" inputmode="decimal" autocomplete="off" :placeholder="recipe.cooked_g === null ? '—' : num(recipe.cooked_g)" />
              </MpInputGroup>
            </MpField>
            <div>
              <MpButton type="submit" variant="secondary" size="sm" icon="bold-check" :disabled="!weigh.trim()" :loading="patch.isPending.value">{{ t('nutrition.pantry.save') }}</MpButton>
            </div>
          </form>
        </div>
      </MpCard>
      <MpCard :title="t('nutrition.recipe.used')" icon="duotone-clock" tone="kcal" size="sm">
        <MpKpiGrid :cols="2">
          <MpKpi size="sm" :label="t('nutrition.recipe.uses')" :value="num(recipe.uses ?? 0)" />
          <MpKpi size="sm" :label="t('nutrition.food.used.last')" :value="recipe.last_logged ? dateWeekday(recipe.last_logged) : null" />
        </MpKpiGrid>
      </MpCard>
      <MpCard v-if="recipe.note" :title="t('nutrition.recipe.fields.note')" icon="duotone-notebook" tone="info" size="sm">
        <MpCardNote>{{ recipe.note }}</MpCardNote>
      </MpCard>
    </template>
  </PageDetail>

  <RecipeLogSheet v-model:open="logOpen" :recipe="recipe ?? null" />

  <MpSheet v-if="recipe" v-model:open="menuOpen" :title="recipe.name" variant="menu">
    <div role="menu" :aria-label="t('nutrition.pantry.more')">
      <MpMenuItem v-if="!recipe.archived" icon="regular-pencil-simple" :label="t('nutrition.recipe.edit')" @click="(menuOpen = false), (editing = true)" />
      <MpMenuItem v-if="!recipe.archived" icon="regular-archive" :label="t('nutrition.recipe.archive')" :sub="t('nutrition.recipe.archiveSub')" variant="danger" @click="retire" />
      <MpMenuItem v-else icon="regular-arrow-counter-clockwise" :label="t('nutrition.recipe.restore')" @click="restore(recipe)" />
    </div>
  </MpSheet>
</template>
