<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useFavouriteFoodMutation, type FoodRow, type MealSlot, type RecipeView } from '../../../api/nutrition'
import { MpButton, MpCardNote, MpChipRow, MpField, MpInput, MpInputGroup, MpKpi, MpKpiGrid, MpRow, MpSegmented, MpStepper } from '../../../components/ui'
import { grams as fmtGrams, kcal, num, parseDecimal } from '../../../lib/format'
import { usePantryWords } from '../pantry/pantry'
import { defaultServing, foodPreview, recipePreview, servingsChoice, unitChoices } from './diary'
import { useDiaryWrites } from './useDiaryWrites'

/**
 * The portion step of the add flow: one food (or one recipe) picked, its amount prefilled from the
 * last time it was eaten in this slot (else one counted portion, else 100 g), the unit and portion
 * chips, and the serving's kcal and macros live as the amount changes - then one tap (or Enter)
 * logs it. A recipe is counted in servings from its exact per-serving figures - or, when its cooked
 * mass is known, in grams (that share of a serving: 100 g of a 580 g loaf); a recipe made as one
 * whole serving opens in grams, prefilled with all of it. A recipe that cannot be logged without
 * inventing something says why.
 */
/** `compact`: the desktop side column (~270-380 px), where four tiles in a row would clip their labels */
const props = defineProps<{ food?: FoodRow | null; recipe?: RecipeView | null; slot: MealSlot | null; date: string; addLabel: string; autofocus?: boolean; compact?: boolean }>()
const emit = defineEmits<{ back: []; added: [] }>()
const { t } = useI18n()
const words = usePantryWords()
const writes = useDiaryWrites()
const favourite = useFavouriteFoodMutation()

const choices = computed(() => (props.food ? unitChoices(props.food) : []))
const amountText = ref('')
const choiceKey = ref('g')
const servings = ref<number | null>(1)
/** a recipe by weight: only when its cooked mass, so the mass of one serving, is known */
type RecipeMode = 'servings' | 'g'
const recipeMode = ref<RecipeMode>('servings')
const servingG = computed(() => (props.recipe && props.recipe.serving_g !== null && props.recipe.serving_g > 0 ? props.recipe.serving_g : null))
const byGrams = computed(() => !!props.recipe && servingG.value !== null && recipeMode.value === 'g')
const starred = ref(false)
const busy = ref(false)
const amountEl = ref<HTMLElement | null>(null)

function reset(): void {
  if (props.food) {
    const d = defaultServing(props.food, choices.value)
    amountText.value = num(d.amount, Number.isInteger(d.amount) ? 0 : 1)
    choiceKey.value = d.choice.key
    starred.value = props.food.favourite
  }
  servings.value = 1
  if (props.recipe) {
    recipeMode.value = servingG.value !== null && props.recipe.servings === 1 ? 'g' : 'servings'
    amountText.value = servingG.value !== null ? num(servingG.value, 0) : ''
  }
}
watch(() => [props.food?.id, props.recipe?.id], reset, { immediate: true })

onMounted(async () => {
  if (!props.autofocus) return
  await nextTick()
  const input = amountEl.value?.querySelector('input')
  input?.focus({ preventScroll: true })
  input?.select()
})

const choice = computed(() => choices.value.find((c) => c.key === choiceKey.value) ?? choices.value[0] ?? null)
const amount = computed(() => parseDecimal(amountText.value))
const amountValid = computed(() => amount.value !== null && !Number.isNaN(amount.value) && amount.value > 0 && amount.value <= 100000)
const unitOptions = computed(() => choices.value.map((c) => ({ value: c.key, label: c.mass ? words.unit(c.unit) : `${words.unit(c.unit)} · ${fmtGrams(c.gramsEach)} g` })))
const choiceModel = computed({
  get: () => choiceKey.value,
  set: (v: string | string[] | null | undefined) => {
    if (typeof v === 'string') {
      // a counted portion starts at one; back to grams starts at that many grams
      const next = choices.value.find((c) => c.key === v)
      const prev = choice.value
      if (next && prev && next.key !== prev.key && amountValid.value) {
        const g = amount.value! * prev.gramsEach
        const n = next.mass ? g / next.gramsEach : 1
        amountText.value = num(n, Number.isInteger(n) ? 0 : 1)
      }
      choiceKey.value = v
    }
  },
})

const recipeModes = computed(() => [
  { value: 'servings' as const, label: t('nutrition.diary.add.recipeByServings') },
  { value: 'g' as const, label: t('nutrition.diary.add.recipeByGrams') },
])
const recipeModeModel = computed({
  get: () => recipeMode.value,
  set: (v: RecipeMode | undefined) => {
    if (!v || v === recipeMode.value || servingG.value === null) return
    // the same amount in the other measure: grams of these servings, or the nearest half serving
    if (v === 'g') amountText.value = num((servings.value ?? 1) * servingG.value, 0)
    else if (amountValid.value) servings.value = Math.min(60, Math.max(0.5, Math.round((amount.value! / servingG.value) * 2) / 2))
    recipeMode.value = v
  },
})
/** the servings a recipe is logged in: grams over the serving's mass when by weight */
const recipeServings = computed(() => (byGrams.value ? (amountValid.value ? amount.value! / servingG.value! : null) : servings.value))

const preview = computed(() => {
  if (props.recipe) return recipeServings.value && recipeServings.value > 0 ? recipePreview(props.recipe, recipeServings.value) : null
  if (!props.food || !choice.value || !amountValid.value) return null
  return foodPreview(props.food, amount.value! * choice.value.gramsEach)
})

const tiles = computed(() => {
  const p = preview.value
  return [
    { key: 'kcal', label: t('nutrition.diary.preview.kcal'), tone: 'kcal' as const, value: p?.kcal == null ? null : kcal(p.kcal) },
    { key: 'p', label: t('nutrition.diary.preview.protein'), tone: 'protein' as const, value: p?.protein_g == null ? null : fmtGrams(p.protein_g), unit: 'g' },
    { key: 'c', label: t('nutrition.diary.preview.carbs'), tone: 'carbs' as const, value: p?.carb_g == null ? null : fmtGrams(p.carb_g), unit: 'g' },
    { key: 'f', label: t('nutrition.diary.preview.fat'), tone: 'fat' as const, value: p?.fat_g == null ? null : fmtGrams(p.fat_g), unit: 'g' },
  ]
})

const head = computed(() => {
  if (props.food) {
    const f = props.food
    const parts = [t('nutrition.diary.add.per100', { kcal: kcal(f.per_100g.kcal) })]
    if (f.brand) parts.unshift(f.brand)
    if (f.source) parts.push(t(`nutrition.diary.source.${f.source}`))
    if (!f.own) parts.push(t('nutrition.diary.add.shared'))
    return { title: f.name, sub: parts.join(' · ') }
  }
  const r = props.recipe!
  const parts = [t('nutrition.diary.add.perServing', { kcal: kcal(r.per_serving?.kcal ?? null) })]
  if (r.serving_g !== null) parts.push(`${fmtGrams(r.serving_g)} g`)
  return { title: r.name, sub: parts.join(' · ') }
})

const servingsDigits = computed(() => (servings.value !== null && !Number.isInteger(servings.value) ? 1 : 0))
/** the slot is the user's choice (never derived from the clock): until one is picked the button says so */
const canAdd = computed(() => !busy.value && !!props.slot && (props.recipe ? props.recipe.loggable && !!recipeServings.value && recipeServings.value > 0 : amountValid.value && !!choice.value))

function servingText(): string {
  if (props.recipe && byGrams.value) return `${num(amount.value!, Number.isInteger(amount.value!) ? 0 : 1)} g`
  if (props.recipe) return t('nutrition.diary.servings', { n: num(servings.value ?? 1, servingsDigits.value) }, servingsChoice(servings.value ?? 1))
  return `${num(amount.value!, Number.isInteger(amount.value!) ? 0 : 1)} ${words.unit(choice.value!.unit)}`
}

async function add(): Promise<void> {
  if (!canAdd.value) return
  busy.value = true
  const p = preview.value
  try {
    let ok: boolean
    if (props.recipe) {
      const r = props.recipe
      ok = byGrams.value
        ? await writes.log(
            { kind: 'recipe', recipe_id: r.id, grams: amount.value!, date: props.date, slot: props.slot },
            { name: r.name, amount: recipeServings.value, unit: 'porcija', servings: recipeServings.value, grams: amount.value!, kcal: p?.kcal ?? null },
            `${r.name} · ${servingText()}`,
          )
        : await writes.log(
            { kind: 'recipe', recipe_id: r.id, servings: servings.value ?? 1, date: props.date, slot: props.slot },
            { name: r.name, amount: servings.value ?? 1, unit: 'porcija', kcal: p?.kcal ?? null },
            `${r.name} · ${servingText()}`,
          )
    } else {
      const f = props.food!
      const c = choice.value!
      ok = await writes.log(
        {
          kind: 'food',
          food_id: f.id,
          amount: amount.value!,
          ...(c.portionId !== null ? { portion_id: c.portionId } : { unit: c.unit }),
          date: props.date,
          slot: props.slot,
        },
        { name: f.name, amount: amount.value!, unit: c.unit, grams: p?.grams ?? null, kcal: p?.kcal ?? null },
        `${f.name} · ${servingText()}`,
      )
    }
    if (ok) emit('added')
  } finally {
    busy.value = false
  }
}

function toggleStar(): void {
  if (!props.food) return
  starred.value = !starred.value
  favourite.mutate({ id: props.food.id, favourite: starred.value })
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <MpRow :title="head.title" :sub="head.sub">
      <template #leading><MpButton variant="ghost" icon="regular-caret-left" :label="t('nutrition.diary.add.back')" @click="emit('back')" /></template>
      <template v-if="food" #trailing>
        <MpButton
          variant="ghost"
          :icon="starred ? 'fill-star' : 'regular-star'"
          :tone="starred ? 'kcal' : undefined"
          :pressed="starred"
          :label="t(starred ? 'nutrition.diary.add.unstar' : 'nutrition.diary.add.star')"
          @click="toggleStar"
        />
      </template>
    </MpRow>

    <template v-if="food">
      <div ref="amountEl">
        <MpField :label="t('nutrition.diary.add.amount')">
          <MpInputGroup size="lg" :unit="words.unit(choice?.unit)" tone="kcal">
            <MpInput v-model="amountText" num inputmode="decimal" enterkeyhint="done" autocomplete="off" size="lg" :invalid="amountText !== '' && !amountValid" @keydown.enter.prevent="add" />
          </MpInputGroup>
        </MpField>
      </div>
      <MpChipRow v-if="unitOptions.length > 1" v-model="choiceModel" :label="t('nutrition.diary.add.unit')" :options="unitOptions" wrap />
    </template>
    <template v-else-if="recipe">
      <MpSegmented v-if="servingG !== null" v-model="recipeModeModel" :label="t('nutrition.diary.add.recipeBy')" :options="recipeModes" size="sm" block />
      <div v-if="byGrams" ref="amountEl">
        <MpField :label="t('nutrition.diary.add.amount')">
          <MpInputGroup size="lg" :unit="words.unit('g')" tone="kcal">
            <MpInput v-model="amountText" num inputmode="decimal" enterkeyhint="done" autocomplete="off" size="lg" :invalid="amountText !== '' && !amountValid" @keydown.enter.prevent="add" />
          </MpInputGroup>
        </MpField>
      </div>
      <MpField v-else :label="t('nutrition.diary.edit.servings')" label-tag="span">
        <MpStepper v-model="servings" :label="t('nutrition.diary.edit.servings')" :step="0.5" :min="0.5" :max="60" :digits="servingsDigits" size="lg" block tone="kcal" />
      </MpField>
      <MpCardNote v-if="!recipe.loggable" tone="watch">{{ t('nutrition.diary.add.recipeNotLoggable') }}</MpCardNote>
    </template>

    <MpKpiGrid :cols="compact ? 2 : 4">
      <MpKpi v-for="tile in tiles" :key="tile.key" size="sm" :label="tile.label" :value="tile.value" :unit="tile.unit" :tone="tile.tone" />
    </MpKpiGrid>

    <MpButton variant="primary" size="lg" block icon="bold-plus" :disabled="!canAdd" :loading="busy" @click="add">{{ addLabel }}</MpButton>
  </div>
</template>
