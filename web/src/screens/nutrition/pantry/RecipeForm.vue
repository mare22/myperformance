<script setup lang="ts">
import { computed, nextTick, reactive, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import {
  MpAlert,
  MpBignum,
  MpButton,
  MpCard,
  MpCardNote,
  MpDivider,
  MpEmpty,
  MpField,
  MpInput,
  MpInputGroup,
  MpKpi,
  MpKpiGrid,
  MpList,
  MpRow,
  MpStepper,
} from '../../../components/ui'
import {
  nutritionKeys,
  staleCurrent,
  useCreateRecipeMutation,
  usePatchRecipeMutation,
  type FoodRow,
  type RecipeBody,
  type RecipeView,
} from '../../../api/nutrition'
import { newClientId } from '../../../lib/outbox'
import { kcal as fmtKcal, num, parseDecimal, pct } from '../../../lib/format'
import FoodAmount from './FoodAmount.vue'
import FoodPickerSheet from './FoodPickerSheet.vue'
import MacroSplit from './MacroSplit.vue'
import { defaultAmount, dominantMacro, fieldCodes, gramsText, inputText, MACROS, refusal, unitsOf, usePantryWords, type CountUnit } from './pantry'

/**
 * The recipe builder and editor: a name, how many servings the pot makes, the cooked weight when it
 * was weighed, and the ingredients - each a pantry food (picked with the add flow's search) in an
 * amount and a unit. The totals are worked out live the way the server costs them (grams x
 * composition per 100 g): exact per serving, per 100 g only with the cooked weight. Saving sends
 * the whole ingredient list only when it changed (the server costs it again and freezes the items);
 * an edit sends only the changed fields with `updated_at`, and a 409 takes the current recipe.
 */
const props = defineProps<{ recipe?: RecipeView | null }>()
const emit = defineEmits<{ saved: [recipe: RecipeView | null]; cancel: [] }>()
const { t } = useI18n()
const words = usePantryWords()
const uid = useId()
const qc = useQueryClient()

interface Per100 {
  kcal: number | null
  protein_g: number | null
  carb_g: number | null
  fat_g: number | null
}
interface DraftItem {
  key: string
  id?: number
  foodId: number | null
  name: string
  /** the ingredient's own words, kept while it is not touched */
  line: string | null
  amount: number | null
  unit: string
  units: CountUnit[]
  per100: Per100 | null
  original?: { foodId: number | null; amount: number | null; unit: string }
}

const isNew = computed(() => !props.recipe)
const clientId = newClientId()
let rowKey = 0
const form = reactive({
  name: '',
  servings: 4 as number | null,
  cooked: '',
  note: '',
  items: [] as DraftItem[],
})
const submitted = ref(false)
const serverErrors = ref<Record<string, string>>({})
const notice = ref<'stale' | 'failed' | null>(null)
const top = ref<HTMLElement | null>(null)
/** Bring the notices into view under the sticky top bar (a save answered with something to say). */
function showNotices(): void {
  const el = top.value
  if (el) window.scrollTo({ top: Math.max(0, el.getBoundingClientRect().top + window.scrollY - 88) })
}

function draftOf(i: NonNullable<RecipeView['items']>[number]): DraftItem {
  const unit = i.unit || 'g'
  const perUnit = unit === 'g' ? 1 : i.qty && i.grams ? i.grams / i.qty : null
  const units: CountUnit[] = perUnit === null ? [{ unit: 'g', grams: 1 }] : unit === 'g' ? [{ unit: 'g', grams: 1 }] : [{ unit, grams: perUnit }, { unit: 'g', grams: 1 }]
  const amount = perUnit === null ? i.grams : i.qty
  const shown = perUnit === null ? 'g' : unit
  const per100 = i.grams && i.grams > 0 && i.kcal !== null
    ? {
        kcal: (i.kcal * 100) / i.grams,
        protein_g: i.protein_g === null ? null : (i.protein_g * 100) / i.grams,
        carb_g: i.carb_g === null ? null : (i.carb_g * 100) / i.grams,
        fat_g: i.fat_g === null ? null : (i.fat_g * 100) / i.grams,
      }
    : null
  return {
    key: `i${rowKey++}`,
    id: i.id,
    foodId: i.food_id,
    name: i.name ?? i.line,
    line: i.line,
    amount,
    unit: shown,
    units,
    per100,
    original: { foodId: i.food_id, amount, unit: shown },
  }
}

function fill(recipe: RecipeView | null | undefined): void {
  form.name = recipe?.name ?? ''
  form.servings = recipe ? recipe.servings : 4
  form.cooked = inputText(recipe?.cooked_g ?? null)
  form.note = recipe?.note ?? ''
  form.items = (recipe?.items ?? []).map(draftOf)
  serverErrors.value = {}
  submitted.value = false
}
watch(() => props.recipe?.id, () => fill(props.recipe), { immediate: true })

// ---- ingredients ------------------------------------------------------------------------------------
const pickerOpen = ref(false)
const replacing = ref<number | null>(null)
function openPicker(index: number | null = null): void {
  replacing.value = index
  pickerOpen.value = true
}
function picked(food: FoodRow): void {
  const d = defaultAmount(food)
  const item: DraftItem = {
    key: `i${rowKey++}`,
    foodId: food.id,
    name: food.name,
    line: null,
    amount: d.amount,
    unit: d.unit,
    units: unitsOf(food),
    per100: { kcal: food.per_100g.kcal, protein_g: food.per_100g.protein_g, carb_g: food.per_100g.carb_g, fat_g: food.per_100g.fat_g },
  }
  const at = replacing.value
  if (at !== null && form.items[at]) {
    const old = form.items[at]!
    item.key = old.key
    item.id = old.id
    item.original = old.original
    form.items.splice(at, 1, item)
  } else {
    form.items.push(item)
  }
  replacing.value = null
  void nextTick(() => setTimeout(() => {
    const el = document.getElementById(`${item.key}-amount`) as HTMLInputElement | null
    el?.focus()
    el?.select()
  }, 60))
}
function remove(index: number): void {
  form.items.splice(index, 1)
}
function focusAdd(): void {
  document.getElementById(`${uid}-add`)?.focus()
}

// ---- live totals ------------------------------------------------------------------------------------
function gramsOf(item: DraftItem): number | null {
  const u = item.units.find((x) => x.unit === item.unit)
  return item.amount === null || Number.isNaN(item.amount) || !u ? null : item.amount * u.grams
}
function figures(item: DraftItem): Per100 | null {
  const g = gramsOf(item)
  if (g === null || !item.per100 || item.per100.kcal === null) return null
  const f = (v: number | null) => (v === null ? null : (v * g) / 100)
  return { kcal: f(item.per100.kcal), protein_g: f(item.per100.protein_g), carb_g: f(item.per100.carb_g), fat_g: f(item.per100.fat_g) }
}
const totals = computed(() => {
  let kcal = 0
  const m = { protein_g: 0 as number | null, carb_g: 0 as number | null, fat_g: 0 as number | null }
  let missing = 0
  for (const item of form.items) {
    const f = figures(item)
    if (!f || f.kcal === null) {
      missing++
      continue
    }
    kcal += f.kcal
    for (const k of ['protein_g', 'carb_g', 'fat_g'] as const) m[k] = m[k] === null || f[k] === null ? null : m[k]! + f[k]!
  }
  const costed = form.items.length - missing
  // nothing costed yet is unknown, never 0 g
  if (!costed) return { kcal: null, protein_g: null, carb_g: null, fat_g: null, floor: false, missing }
  return { kcal, ...m, floor: missing > 0, missing }
})
const servings = computed(() => (form.servings !== null && !Number.isNaN(form.servings) && form.servings > 0 ? form.servings : null))
const cooked = computed(() => {
  const v = parseDecimal(form.cooked)
  return v === null || Number.isNaN(v) || v <= 0 ? null : v
})
/** One decimal, as the server rounds a serving: the preview and the saved recipe print one number. */
const round1 = (v: number) => Math.round(v * 10) / 10
const share = (v: number | null) => (v === null || servings.value === null ? null : round1(v / servings.value))
const perServing = computed(() => ({
  kcal: share(totals.value.kcal),
  protein: totals.value.floor ? null : share(totals.value.protein_g),
  carbs: totals.value.floor ? null : share(totals.value.carb_g),
  fat: totals.value.floor ? null : share(totals.value.fat_g),
}))
const rawG = computed(() => {
  let sum = 0
  for (const item of form.items) {
    const g = gramsOf(item)
    if (g === null) return null
    sum += g
  }
  return form.items.length ? sum : null
})
const per100 = computed(() => (cooked.value === null || totals.value.kcal === null || totals.value.floor ? null : (totals.value.kcal * 100) / cooked.value))
const servingG = computed(() => (cooked.value === null || servings.value === null ? null : cooked.value / servings.value))
function itemSub(item: DraftItem): string {
  if (item.foodId === null) return t('nutrition.recipe.form.unresolved')
  const f = figures(item)
  const g = gramsOf(item)
  const parts: string[] = []
  if (g !== null && item.unit !== 'g') parts.push(`${gramsText(g)} g`)
  if (f?.kcal !== null && f?.kcal !== undefined) {
    parts.push(`${fmtKcal(f.kcal)} kcal`)
    if (totals.value.kcal) parts.push(pct(f.kcal / totals.value.kcal))
  }
  return parts.join(' · ') || '—'
}

// ---- validation and the body -----------------------------------------------------------------------
const clientErrors = computed(() => {
  const out: Record<string, string> = {}
  if (!form.name.trim()) out.name = 'required'
  if (servings.value === null) out.servings = 'required'
  else if (servings.value > 60) out.servings = 'between'
  const c = parseDecimal(form.cooked)
  if (c !== null && (Number.isNaN(c) || c <= 0 || c > 100000)) out.cooked_g = Number.isNaN(c) ? 'numeric' : 'between'
  if (!form.items.length) out.items = 'items_required'
  form.items.forEach((item, i) => {
    if (item.foodId === null) out[`items.${i}.food_id`] = 'pick_food'
    else if (item.amount === null) out[`items.${i}.grams`] = 'required'
    else if (Number.isNaN(item.amount) || item.amount <= 0) out[`items.${i}.grams`] = 'positive'
  })
  return out
})
function errorOf(field: string): string | undefined {
  const code = serverErrors.value[field] ?? (submitted.value ? clientErrors.value[field] : undefined)
  return code ? words.error(code) : undefined
}
function itemError(i: number): string | undefined {
  return errorOf(`items.${i}.food_id`) ?? errorOf(`items.${i}.grams`) ?? errorOf(`items.${i}.amount`) ?? errorOf(`items.${i}.unit`)
}

const itemsChanged = computed(() => {
  const orig = props.recipe?.items ?? []
  if (orig.length !== form.items.length) return true
  return form.items.some((item, i) => {
    const o = item.original
    return !o || item.id !== orig[i]?.id || o.foodId !== item.foodId || o.amount !== item.amount || o.unit !== item.unit
  })
})
function itemRows(): NonNullable<RecipeBody['items']> {
  return form.items.map((item) => {
    const untouched = item.original && item.original.foodId === item.foodId && item.original.amount === item.amount && item.original.unit === item.unit
    return {
      ...(item.id ? { id: item.id } : {}),
      food_id: item.foodId as number,
      amount: item.amount as number,
      unit: item.unit,
      ...(untouched && item.line ? { line: item.line } : {}),
    }
  })
}
function text(v: string): string | null {
  return v.trim() === '' ? null : v.trim()
}

const create = useCreateRecipeMutation()
const patchMutation = usePatchRecipeMutation()
const busy = computed(() => create.isPending.value || patchMutation.isPending.value)

async function save(): Promise<void> {
  submitted.value = true
  serverErrors.value = {}
  notice.value = null
  if (Object.keys(clientErrors.value).length) {
    await nextTick()
    document.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
    return
  }
  try {
    if (!props.recipe) {
      const body: RecipeBody = { client_id: clientId, name: form.name.trim(), servings: servings.value!, items: itemRows() }
      if (cooked.value !== null) body.cooked_g = cooked.value
      if (text(form.note)) body.note = text(form.note)
      const outcome = await create.mutateAsync(body)
      emit('saved', outcome.status === 'sent' ? outcome.data.recipe : null)
      return
    }
    const r = props.recipe
    const patch: RecipeBody = {}
    if (form.name.trim() !== r.name) patch.name = form.name.trim()
    if (servings.value !== r.servings) patch.servings = servings.value!
    if (cooked.value !== r.cooked_g) patch.cooked_g = cooked.value
    if (text(form.note) !== (r.note ?? null)) patch.note = text(form.note)
    if (itemsChanged.value) patch.items = itemRows()
    if (!Object.keys(patch).length) {
      emit('cancel')
      return
    }
    patch.updated_at = r.updated_at ?? undefined
    const outcome = await patchMutation.mutateAsync({ id: r.id, patch })
    emit('saved', outcome.status === 'sent' ? outcome.data.recipe : null)
  } catch (error) {
    const st = refusal(error).status
    if (st === 409) {
      const current = staleCurrent<RecipeView>(error)
      if (current) {
        qc.setQueryData(nutritionKeys.recipe(current.id), current)
        fill(current)
      }
      notice.value = 'stale'
    } else if (st === 422) {
      serverErrors.value = fieldCodes(error)
      await nextTick()
      document.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
    } else {
      notice.value = 'failed'
    }
    if (notice.value) {
      await nextTick()
      showNotices()
    }
  }
}
defineExpose({ save, busy })

const servingsDigits = computed(() => (form.servings !== null && !Number.isInteger(form.servings) ? 1 : 0))
const value = (v: number | null) => (v === null ? null : (totals.value.floor ? '≥ ' : '') + fmtKcal(v))
</script>

<template>
  <form class="grid gap-3 lg:gap-4 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)] items-start" novalidate @submit.prevent="save">
    <div class="flex flex-col gap-3 lg:gap-4 min-w-0">
      <div v-if="notice" ref="top" class="flex flex-col">
        <MpAlert v-if="notice === 'stale'" tone="info" :text="t('nutrition.recipe.form.stale')" />
        <MpAlert v-else tone="watch" :text="t('nutrition.pantry.errors.failed')" />
      </div>

      <MpCard :title="t('nutrition.recipe.form.what')" icon="duotone-cooking-pot" tone="kcal">
        <div class="flex flex-col gap-3">
          <MpField :label="t('nutrition.recipe.fields.name')" :error="errorOf('name')">
            <MpInput v-model="form.name" size="lg" autocomplete="off" enterkeyhint="next" :autofocus="isNew || undefined" />
          </MpField>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <MpField :label="t('nutrition.recipe.fields.servings')" :error="errorOf('servings')" label-tag="span">
              <MpStepper v-model="form.servings" :label="t('nutrition.recipe.fields.servings')" :step="1" :min="1" :max="60" :digits="servingsDigits" block />
            </MpField>
            <MpField :label="t('nutrition.recipe.fields.cooked')" optional :error="errorOf('cooked_g')">
              <MpInputGroup unit="g">
                <MpInput v-model="form.cooked" num align="end" inputmode="decimal" autocomplete="off" placeholder="—" />
              </MpInputGroup>
            </MpField>
          </div>
          <MpCardNote>{{ t('nutrition.recipe.form.cookedHint') }}</MpCardNote>
          <MpField :label="t('nutrition.recipe.fields.note')" optional>
            <MpInput v-model="form.note" multiline mono :rows="2" />
          </MpField>
        </div>
      </MpCard>

      <MpCard :title="t('nutrition.recipe.items')" icon="duotone-list-plus" tone="kcal" :window="form.items.length ? t('nutrition.recipe.form.itemCount', { n: form.items.length }, form.items.length) : undefined">
        <div class="flex flex-col gap-3">
          <MpEmpty v-if="!form.items.length" size="sm" variant="dashed" icon="duotone-bowl-food" tone="kcal" :title="t('nutrition.recipe.form.noItems')" :text="t('nutrition.recipe.form.noItemsText')" />
          <template v-for="(item, i) in form.items" :key="item.key">
            <MpDivider v-if="i > 0" />
            <div class="grid gap-2 lg:grid-cols-[minmax(0,1fr)_minmax(0,20rem)] lg:items-center">
              <MpRow size="sm" :title="item.name" :sub="itemSub(item)" :dot="dominantMacro({ protein: item.per100?.protein_g ?? null, carbs: item.per100?.carb_g ?? null, fat: item.per100?.fat_g ?? null }) ?? 'kcal'">
                <template #trailing>
                  <span class="flex items-center">
                    <MpButton v-if="item.foodId === null" variant="secondary" size="sm" @click="openPicker(i)">{{ t('nutrition.recipe.form.pick') }}</MpButton>
                    <MpButton variant="ghost" icon="regular-trash" :label="t('nutrition.recipe.form.remove', { name: item.name })" @click="remove(i)" />
                  </span>
                </template>
              </MpRow>
              <FoodAmount
                v-if="item.foodId !== null"
                v-model:amount="item.amount"
                v-model:unit="item.unit"
                :units="item.units"
                :input-id="`${item.key}-amount`"
                :invalid="!!itemError(i)"
                :label="t('nutrition.recipe.form.amountOf', { name: item.name })"
                @enter="focusAdd"
              />
              <MpCardNote v-if="itemError(i)" class="lg:col-span-2" tone="watch">{{ itemError(i) }}</MpCardNote>
            </div>
          </template>
          <MpCardNote v-if="errorOf('items')" tone="watch">{{ errorOf('items') }}</MpCardNote>
          <div>
            <MpButton :id="`${uid}-add`" variant="secondary" icon="regular-plus" @click="openPicker()">{{ t('nutrition.recipe.form.add') }}</MpButton>
          </div>
        </div>
      </MpCard>

    </div>

    <div class="flex flex-col gap-3 lg:gap-4 min-w-0 lg:sticky lg:top-[72px]">
      <MpCard :title="t('nutrition.recipe.form.totals')" icon="duotone-fire" tone="kcal" :window="t('nutrition.recipe.form.live')">
        <div class="flex flex-col gap-4">
          <MpBignum :label="t('nutrition.recipe.perServing')" :value="value(perServing.kcal)" unit="kcal" variant="tone" />
          <MpKpiGrid :cols="3">
            <MpKpi v-for="m in MACROS" :key="m" size="sm" :tone="m" :label="words.macroTile(m)" :value="perServing[m] === null ? null : gramsText(perServing[m])" unit="g" />
          </MpKpiGrid>
          <MacroSplit :macros="perServing" size="sm" />
          <MpList>
            <MpRow size="sm" :title="t('nutrition.recipe.form.potKcal')" :trailing="value(totals.kcal)" trailing-unit="kcal" />
            <MpRow size="sm" :title="t('nutrition.recipe.rawMass')" :trailing="rawG === null ? null : num(rawG)" trailing-unit="g" />
            <MpRow size="sm" :title="t('nutrition.recipe.servingMassLabel')" :sub="servingG === null ? t('nutrition.recipe.massUnknownShort') : undefined" :trailing="servingG === null ? null : num(servingG)" trailing-unit="g" />
            <MpRow size="sm" :title="t('nutrition.recipe.per100')" :sub="per100 === null ? t('nutrition.recipe.per100Needs') : undefined" :trailing="per100 === null ? null : fmtKcal(per100)" trailing-unit="kcal" />
          </MpList>
          <MpCardNote v-if="totals.floor" tone="watch">{{ t('nutrition.recipe.form.floor', { n: totals.missing }, totals.missing) }}</MpCardNote>
        </div>
      </MpCard>
      <div class="flex flex-wrap justify-end gap-2">
        <MpButton variant="ghost" @click="emit('cancel')">{{ t('nutrition.pantry.cancel') }}</MpButton>
        <MpButton variant="primary" type="submit" icon="bold-check" :loading="busy">{{ busy ? t('nutrition.pantry.saving') : isNew ? t('nutrition.recipe.form.create') : t('nutrition.pantry.save') }}</MpButton>
      </div>
    </div>
  </form>

  <FoodPickerSheet
    v-model:open="pickerOpen"
    :title="replacing === null ? t('nutrition.recipe.form.add') : t('nutrition.recipe.form.pick')"
    :subtitle="form.name || undefined"
    @pick="picked"
  />
</template>
