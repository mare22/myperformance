<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { MpStepper } from '../../../components/ui'
import { useAddMealMutation, type MealSlot, type RecipeView } from '../../../api/nutrition'
import { kcal as fmtKcal } from '../../../lib/format'
import { toast } from '../../../lib/toast'
import LogSheet from './LogSheet.vue'
import { fieldCodes, refusal, usePantryWords } from './pantry'

/**
 * A serving (or several) of a recipe into the diary: the stepper in half servings, the day, the
 * slot. The per-serving figures are frozen on the meal by the server; the preview multiplies the
 * same exact figures.
 */
const props = defineProps<{ recipe: RecipeView | null }>()
const open = defineModel<boolean>('open', { default: false })
const { t } = useI18n()
const words = usePantryWords()
const router = useRouter()

const servings = ref<number | null>(1)
watch(open, (o) => {
  if (o) servings.value = 1
})
const per = computed(() => props.recipe?.per_serving ?? null)
const times = (v: number | null | undefined) => (v === null || v === undefined || servings.value === null ? null : v * servings.value)
const kcal = computed(() => times(per.value?.kcal))
const macros = computed(() => ({ protein: times(per.value?.protein_g), carbs: times(per.value?.carb_g), fat: times(per.value?.fat_g) }))
const invalid = computed(() => !props.recipe?.loggable || servings.value === null || Number.isNaN(servings.value) || servings.value <= 0)

const add = useAddMealMutation()
const error = ref<string | null>(null)
async function log(slot: MealSlot, date: string | undefined): Promise<void> {
  const r = props.recipe
  if (!r || servings.value === null) return
  error.value = null
  try {
    const outcome = await add.mutateAsync({
      body: { kind: 'recipe', recipe_id: r.id, servings: servings.value, slot, ...(date ? { date } : {}) },
      preview: { name: r.name, amount: servings.value, unit: t('nutrition.pantry.servingUnit'), kcal: kcal.value },
    })
    open.value = false
    const day = outcome.status === 'sent' ? outcome.data.meal.local_date : date
    toast({
      title: t('nutrition.pantry.log.done', { slot: words.slot(slot) }),
      text: outcome.status === 'sent' ? `${r.name} · ${fmtKcal(outcome.data.meal.totals.kcal)} kcal` : t('nutrition.pantry.queued'),
      tone: 'ok',
      action: { label: t('nutrition.pantry.log.open'), run: () => void router.push(day ? { name: 'nutrition-day', params: { date: day } } : { name: 'nutrition' }) },
    })
  } catch (e) {
    error.value = words.error(Object.values(fieldCodes(e))[0] ?? refusal(e).code ?? 'failed')
  }
}
/** "porcija / porcije / porcija" by the number; a fraction takes the genitive (1,5 porcija). */
function servingsWord(n: number | null): string {
  const count = n !== null && Number.isInteger(n) ? n : 5
  return t('nutrition.recipe.servingsUnit', count)
}
const digits = computed(() => (servings.value !== null && !Number.isInteger(servings.value) ? 1 : 0))
</script>

<template>
  <LogSheet
    v-if="recipe"
    v-model:open="open"
    :title="t('nutrition.pantry.log.title')"
    :subtitle="recipe.name"
    icon="duotone-cooking-pot"
    :kcal="kcal"
    :macros="macros"
    :invalid="invalid"
    :busy="add.isPending.value"
    :error="error"
    @log="log"
  >
    <MpStepper v-model="servings" :label="t('nutrition.recipe.servings')" :unit="servingsWord(servings)" :step="0.5" :min="0.5" :max="20" :digits="digits" size="lg" block />
  </LogSheet>
</template>
