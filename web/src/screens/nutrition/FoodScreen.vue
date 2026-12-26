<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import {
  MpAlert,
  MpBadge,
  MpBignum,
  MpButton,
  MpCard,
  MpCardNote,
  MpEmpty,
  MpKpi,
  MpKpiGrid,
  MpList,
  MpMenuItem,
  MpRow,
  MpSheet,
  MpSkeleton,
  MpTopbarButton,
} from '../../components/ui'
import {
  nutritionKeys,
  useAddMealMutation,
  useArchiveFoodMutation,
  useFavouriteFoodMutation,
  useFoodQuery,
  type FoodDetail,
  type MealSlot,
} from '../../api/nutrition'
import { toApiError } from '../../api/errors'
import { PageDetail } from '../../layouts/templates'
import { dateWeekday, kcal as fmtKcal, num } from '../../lib/format'
import { toast } from '../../lib/toast'
import { beforeFood } from '../../router/previous'
import FoodAmount from './pantry/FoodAmount.vue'
import FoodForm from './pantry/FoodForm.vue'
import LogSheet from './pantry/LogSheet.vue'
import MacroSplit from './pantry/MacroSplit.vue'
import {
  defaultAmount,
  dominantMacro,
  fieldCodes,
  gramsText,
  macrosOf,
  MACROS,
  refusal,
  setFavouriteInCache,
  SOURCE_TONE,
  unitsOf,
  usePantryWords,
  userNote,
} from './pantry/pantry'

/**
 * One food (`/nutrition/foods/:id`): what 100 g of it is (kcal, the three macros and their
 * energy split, where the numbers come from), the portions it can be counted in, and where it was
 * used lately - then "Upiši u dnevnik" one tap away. `?edit=1` turns the page into the form (a view
 * is a search parameter: the back button leaves the form). A food from the shared catalogue says
 * where it came from (dataset, release, licence, its record there) and is never changed: its form
 * saves the user's own copy (copy on write), and once there is one the pencil opens that copy. A
 * retired one says so and can come back.
 */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const words = usePantryWords()
const route = useRoute()
const router = useRouter()
const qc = useQueryClient()

const id = computed(() => Number(props.id))
const query = useFoodQuery(id)
const food = computed(() => query.data.value)
const notFound = computed(() => query.isError.value && toApiError(query.error.value).status === 404)
const per = computed(() => food.value?.per_100g)
const macros = computed(() => macrosOf(per.value))

const editing = computed({
  // a catalogue row is edited into one's own copy - unless there is one already (then that is edited)
  get: () => route.query.edit === '1' && !!food.value && (food.value.own || !food.value.own_copy_id),
  set: (on: boolean) => void router.replace({ query: { ...route.query, edit: on ? '1' : undefined } }),
})

/** Back to the pantry as it was left (its filters live in its URL), else the plain pantry. */
const back = computed<RouteLocationRaw>(() => {
  const prev = typeof window !== 'undefined' ? (window.history.state?.back as string | null | undefined) : null
  return prev && beforeFood(prev) ? prev : { name: 'nutrition-foods' }
})
const sub = computed(() => {
  const f = food.value
  if (!f) return undefined
  return [f.brand, words.source(f.source)].filter(Boolean).join(' · ')
})

// ---- the star ---------------------------------------------------------------------------------------
const favourite = useFavouriteFoodMutation()
async function toggleFavourite(): Promise<void> {
  const f = food.value
  if (!f) return
  const next = !f.favourite
  setFavouriteInCache(qc, f.id, next)
  try {
    await favourite.mutateAsync({ id: f.id, favourite: next })
  } catch {
    setFavouriteInCache(qc, f.id, !next)
    toast({ title: t('nutrition.pantry.errors.failed'), tone: 'watch' })
  }
}

// ---- retire / restore (with undo) ----------------------------------------------------------------------
const menuOpen = ref(false)
const archive = useArchiveFoodMutation()
async function setArchived(archived: boolean, undo = true): Promise<void> {
  const f = food.value
  if (!f) return
  menuOpen.value = false
  try {
    const outcome = await archive.mutateAsync({ id: f.id, archived })
    if (outcome.status === 'sent') qc.setQueryData(nutritionKeys.food(f.id), outcome.data.food)
    if (archived) {
      void router.push(back.value)
      toast({
        title: t('nutrition.food.archived', { name: f.name }),
        tone: 'info',
        action: undo ? { label: t('nutrition.pantry.undo'), run: () => void archive.mutateAsync({ id: f.id, archived: false }) } : undefined,
      })
    } else {
      toast({ title: t('nutrition.food.restored', { name: f.name }), tone: 'ok' })
    }
  } catch {
    toast({ title: t('nutrition.pantry.errors.failed'), tone: 'watch' })
  }
}

// ---- edit -------------------------------------------------------------------------------------------
const formRef = ref<InstanceType<typeof FoodForm> | null>(null)
function saved(next: FoodDetail | null): void {
  if (next) qc.setQueryData(nutritionKeys.food(next.id), next)
  if (next && food.value && next.id !== food.value.id) {
    // copy on write: from now on the user's own copy stands for the catalogue row
    void router.replace({ name: 'nutrition-food', params: { id: next.id } })
    toast({ title: t('nutrition.food.copied', { name: next.name }), tone: 'ok' })
    return
  }
  editing.value = false
  toast(next ? { title: t('nutrition.food.saved'), tone: 'ok' } : { title: t('nutrition.pantry.queued'), tone: 'info' })
}
/** the pencil: one's own food is edited here; a catalogue row opens one's copy of it, or the form that makes one */
function edit(): void {
  const f = food.value
  if (f && !f.own && f.own_copy_id) void router.push({ name: 'nutrition-food', params: { id: f.own_copy_id }, query: { edit: '1' } })
  else editing.value = true
}
const copyLink = computed<RouteLocationRaw | null>(() => (food.value?.own_copy_id ? { name: 'nutrition-food', params: { id: food.value.own_copy_id } } : null))

// ---- log it -----------------------------------------------------------------------------------------
const logOpen = ref(false)
const amount = ref<number | null>(100)
const unit = ref('g')
const units = computed(() => (food.value ? unitsOf(food.value) : []))
watch(logOpen, (open) => {
  if (open && food.value) {
    const d = defaultAmount(food.value)
    amount.value = d.amount
    unit.value = d.unit
  }
})
const logGrams = computed(() => {
  const u = units.value.find((x) => x.unit === unit.value)
  return amount.value === null || Number.isNaN(amount.value) || !u ? null : amount.value * u.grams
})
const scale = (v: number | null | undefined) => (v === null || v === undefined || logGrams.value === null ? null : (v * logGrams.value) / 100)
const logKcal = computed(() => scale(per.value?.kcal))
const logMacros = computed(() => ({ protein: scale(per.value?.protein_g), carbs: scale(per.value?.carb_g), fat: scale(per.value?.fat_g) }))
const logInvalid = computed(() => logGrams.value === null || logGrams.value <= 0)
const add = useAddMealMutation()
const logError = ref<string | null>(null)
async function log(slot: MealSlot, date: string | undefined): Promise<void> {
  const f = food.value
  if (!f || amount.value === null) return
  logError.value = null
  const portion = units.value.find((u) => u.unit === unit.value)
  try {
    const outcome = await add.mutateAsync({
      body: { kind: 'food', food_id: f.id, amount: amount.value, ...(portion?.portionId ? { portion_id: portion.portionId } : { unit: unit.value }), slot, ...(date ? { date } : {}) },
      preview: { name: f.name, amount: amount.value, unit: unit.value, grams: logGrams.value, kcal: logKcal.value },
    })
    logOpen.value = false
    const day = outcome.status === 'sent' ? outcome.data.meal.local_date : date
    toast({
      title: t('nutrition.pantry.log.done', { slot: words.slot(slot) }),
      text: outcome.status === 'sent' ? `${f.name} · ${fmtKcal(outcome.data.meal.totals.kcal)} kcal` : t('nutrition.pantry.queued'),
      tone: 'ok',
      action: { label: t('nutrition.pantry.log.open'), run: () => void router.push(day ? { name: 'nutrition-day', params: { date: day } } : { name: 'nutrition' }) },
    })
  } catch (error) {
    logError.value = words.error(Object.values(fieldCodes(error))[0] ?? refusal(error).code ?? 'failed')
  }
}

// ---- words ------------------------------------------------------------------------------------------
const OTHER = ['saturated_fat_g', 'fiber_g', 'sugar_g', 'salt_g'] as const
const others = computed(() => {
  const p = per.value
  if (!p) return []
  const rows: Array<{ key: string; label: string; value: number | null }> = OTHER.map((k) => ({ key: k, label: t(`nutrition.food.fields.${k}`), value: p[k] }))
  if (p.ethanol_g !== null && p.ethanol_g > 0) rows.push({ key: 'ethanol_g', label: t('nutrition.food.fields.ethanol_g'), value: p.ethanol_g })
  return rows
})
function portionKcal(grams: number): string | undefined {
  const k = per.value?.kcal
  return k === null || k === undefined ? undefined : t('nutrition.food.portionKcal', { kcal: fmtKcal((k * grams) / 100) })
}
const tone = computed(() => dominantMacro(macros.value))
const lastUsed = computed(() => food.value?.recent_uses?.[0]?.date ?? food.value?.last_used?.date ?? null)
</script>

<template>
  <PageDetail :title="food?.name ?? t('nutrition.food.title')" :sub="sub" :back="back">
    <template v-if="food" #actions>
      <template v-if="!editing">
        <MpTopbarButton
          :icon="food.favourite ? 'fill-star' : 'regular-star'"
          :tone="food.favourite ? 'accent' : undefined"
          :label="food.favourite ? t('nutrition.food.unfavourite') : t('nutrition.food.favourite')"
          @click="toggleFavourite"
        />
        <MpTopbarButton v-if="!food.archived" icon="regular-pencil-simple" :label="food.own ? t('nutrition.food.edit') : t('nutrition.food.editCopy')" @click="edit" />
        <MpTopbarButton v-if="food.own" icon="regular-dots-three-vertical" :label="t('nutrition.pantry.more')" @click="menuOpen = true" />
      </template>
      <MpTopbarButton v-else icon="regular-check" tone="accent" :label="t('nutrition.pantry.save')" @click="formRef?.save()" />
    </template>

    <template #hero>
      <template v-if="query.isPending.value">
        <MpSkeleton shape="card" />
        <MpSkeleton shape="row" />
      </template>
      <MpEmpty v-else-if="notFound" variant="card" tone="kcal" icon="duotone-bowl-food" :title="t('nutrition.food.notFound.title')" :text="t('nutrition.food.notFound.text')">
        <template #actions><MpButton variant="secondary" :to="{ name: 'nutrition-foods' }">{{ t('nutrition.food.notFound.back') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty v-else-if="query.isError.value" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('nutrition.error.title')" :text="t('nutrition.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('nutrition.pantry.retry') }}</MpButton></template>
      </MpEmpty>
      <FoodForm v-else-if="food && editing" ref="formRef" :food="food" @saved="saved" @cancel="editing = false" />
      <template v-else-if="food">
        <MpAlert v-if="food.archived" tone="info" :text="t('nutrition.food.isArchived')">
          <template #end><MpButton variant="ghost" size="sm" @click="setArchived(false)">{{ t('nutrition.food.restore') }}</MpButton></template>
        </MpAlert>
        <MpAlert v-else-if="!food.own && copyLink" tone="info" variant="compact" :text="t('nutrition.food.hasCopy')">
          <template #end><MpButton variant="ghost" size="sm" :to="copyLink">{{ t('nutrition.food.openCopy') }}</MpButton></template>
        </MpAlert>
        <MpAlert v-else-if="!food.own" tone="info" variant="compact" :text="t('nutrition.food.sharedNote')" />
        <MpCard :title="t('nutrition.food.per100')" icon="duotone-fire" tone="kcal">
          <template #header-end>
            <MpBadge :tone="food.source ? SOURCE_TONE[food.source] : undefined" size="sm">{{ words.source(food.source) }}</MpBadge>
          </template>
          <div class="flex flex-col gap-4">
          <div class="grid gap-4 lg:grid-cols-2 lg:gap-8 items-center">
            <div class="flex flex-col gap-4 min-w-0">
              <MpBignum :value="per?.kcal === null || per?.kcal === undefined ? null : fmtKcal(per.kcal)" unit="kcal" variant="tone" :base="(userNote(food) ?? words.provenance(food.provenance)) || undefined" />
              <MpKpiGrid :cols="3">
                <MpKpi v-for="m in MACROS" :key="m" size="sm" :tone="m" :label="words.macroTile(m)" :value="macros[m] === null ? null : gramsText(macros[m])" unit="g" />
              </MpKpiGrid>
            </div>
            <MacroSplit :macros="macros" />
          </div>
          <MpCardNote v-if="food.energy_check" tone="info">
            {{ t('nutrition.food.energyCheck', { stated: fmtKcal(food.energy_check.stated_kcal), implied: fmtKcal(food.energy_check.implied_kcal), pct: num(food.energy_check.off_by_pct) }) }}
          </MpCardNote>
          </div>
        </MpCard>
      </template>
    </template>

    <template v-if="food && !editing && !food.archived" #headline>
      <div class="grid grid-cols-1 lg:grid-cols-[auto_minmax(0,1fr)]">
        <MpButton variant="primary" size="lg" icon="bold-plus" block @click="logOpen = true">{{ t('nutrition.pantry.log.action') }}</MpButton>
      </div>
    </template>

    <template v-if="food && !editing">
      <MpCard :title="t('nutrition.food.portions')" icon="duotone-scales" tone="weight">
        <MpList v-if="food.portions.length">
          <MpRow
            v-for="p in food.portions"
            :key="p.id"
            size="sm"
            :title="words.amount(1, p.unit)"
            :sub="p.note ?? (p.source && p.source !== food.source ? words.source(p.source) : undefined)"
            :trailing="gramsText(p.grams)"
            trailing-unit="g"
            :trailing-sub="portionKcal(p.grams)"
          />
        </MpList>
        <MpEmpty v-else size="sm" icon="duotone-scales" tone="weight" :title="t('nutrition.food.noPortions.title')" :text="t('nutrition.food.noPortions.text')">
          <template v-if="food.own" #actions><MpButton variant="secondary" size="sm" icon="regular-plus" @click="editing = true">{{ t('nutrition.food.form.addPortion') }}</MpButton></template>
        </MpEmpty>
      </MpCard>
      <MpCard :title="t('nutrition.food.other')" icon="duotone-chart-bar-horizontal" tone="kcal" size="sm">
        <MpList>
          <MpRow v-for="r in others" :key="r.key" size="sm" :title="r.label" :trailing="r.value === null ? null : gramsText(r.value)" :trailing-unit="r.value === null ? undefined : 'g'" />
        </MpList>
        <MpCardNote>{{ t('nutrition.food.dashIsUnknown') }}</MpCardNote>
      </MpCard>
    </template>

    <template v-if="food && !editing" #aside>
      <MpCard v-if="food.provenance" :title="t('nutrition.provenance.title')" icon="duotone-books" tone="info">
        <div class="flex flex-col gap-3">
          <MpList>
            <MpRow size="sm" :title="words.provenance(food.provenance)" :sub="food.provenance.licence ? t(`nutrition.provenance.licence.${food.provenance.dataset}`) : undefined" />
            <MpRow v-if="food.provenance.version" size="sm" :title="t('nutrition.provenance.version')" :trailing="words.release(food.provenance)" />
            <MpRow size="sm" :title="t(`nutrition.provenance.id.${food.provenance.dataset}`)" :trailing="food.provenance.external_id" />
            <MpRow v-if="food.name_original && food.name_original !== food.name" size="sm" :title="t('nutrition.provenance.original')" :sub="food.name_original" />
          </MpList>
          <MpCardNote v-if="food.provenance.withdrawn" tone="info">{{ t('nutrition.provenance.withdrawn') }}</MpCardNote>
          <MpCardNote v-if="food.own">{{ t('nutrition.provenance.copyNote') }}</MpCardNote>
          <MpButton v-if="food.provenance.url" variant="ghost" size="sm" icon-end="regular-arrow-square-out" :href="food.provenance.url" target="_blank" rel="noopener noreferrer">
            {{ t('nutrition.provenance.open') }}
          </MpButton>
        </div>
      </MpCard>
      <MpCard :title="t('nutrition.food.used.title')" icon="duotone-clock" :tone="tone ?? 'kcal'" :window="t('nutrition.food.used.window')">
        <div class="flex flex-col gap-3">
          <MpKpiGrid :cols="2">
            <MpKpi size="sm" :label="t('nutrition.food.used.uses90')" :value="num(food.uses_90d)" />
            <MpKpi size="sm" :label="t('nutrition.food.used.last')" :value="lastUsed ? dateWeekday(lastUsed) : null" />
          </MpKpiGrid>
          <MpList v-if="food.recent_uses?.length">
            <MpRow
              v-for="u in food.recent_uses"
              :key="u.meal_id"
              size="sm"
              :to="{ name: 'nutrition-day', params: { date: u.date } }"
              :title="`${dateWeekday(u.date)} · ${words.slot(u.slot)}`"
              :sub="u.unit && u.unit !== 'g' && u.grams !== null ? `${words.amount(u.amount, u.unit)} · ${gramsText(u.grams)} g` : words.amount(u.amount ?? u.grams, 'g')"
              :trailing="u.kcal === null ? null : fmtKcal(u.kcal)"
              trailing-unit="kcal"
            />
          </MpList>
          <MpCardNote v-else>{{ t('nutrition.food.used.never') }}</MpCardNote>
        </div>
      </MpCard>
      <MpCard v-if="food.recipes.length" :title="t('nutrition.food.inRecipes')" icon="duotone-cooking-pot" tone="kcal">
        <MpList>
          <MpRow v-for="r in food.recipes" :key="r.id" size="sm" :title="r.name" :to="{ name: 'nutrition-recipe', params: { id: r.id } }" />
        </MpList>
      </MpCard>
      <MpCard v-if="food.aliases.length" :title="t('nutrition.food.form.aliases')" icon="duotone-magnifying-glass" tone="info" size="sm">
        <MpCardNote>{{ food.aliases.join(', ') }}</MpCardNote>
      </MpCard>
    </template>
  </PageDetail>

  <LogSheet
    v-if="food"
    v-model:open="logOpen"
    :title="t('nutrition.pantry.log.title')"
    :subtitle="food.name"
    icon="duotone-bowl-food"
    :kcal="logKcal"
    :macros="logMacros"
    :invalid="logInvalid"
    :busy="add.isPending.value"
    :error="logError"
    @log="log"
  >
    <FoodAmount v-model:amount="amount" v-model:unit="unit" :units="units" />
  </LogSheet>

  <MpSheet v-if="food" v-model:open="menuOpen" :title="food.name" variant="menu">
    <div role="menu" :aria-label="t('nutrition.pantry.more')">
      <MpMenuItem v-if="!food.archived" icon="regular-pencil-simple" :label="t('nutrition.food.edit')" @click="(menuOpen = false), (editing = true)" />
      <MpMenuItem v-if="!food.archived" icon="regular-archive" :label="t('nutrition.food.archive')" :sub="t('nutrition.food.archiveSub')" variant="danger" @click="setArchived(true)" />
      <MpMenuItem v-else icon="regular-arrow-counter-clockwise" :label="t('nutrition.food.restore')" @click="setArchived(false)" />
    </div>
  </MpSheet>
</template>
