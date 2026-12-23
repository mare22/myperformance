<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { MEAL_SLOTS, useAddPlanEntryMutation, writeErrorFields, type MealSlot, type RecipeView } from '../../../api/nutrition'
import { MpButton, MpField, MpInput, MpRow, MpSegmented, MpSheet, MpStepper } from '../../../components/ui'
import { kcal } from '../../../lib/format'
import { toast } from '../../../lib/toast'
import RecipePickerSheet from './RecipePickerSheet.vue'
import { usePlanWords } from './plan'

/**
 * Add a dish to one meal of one day of the plan (a day that is not over): a recipe from the book or
 * a dish in words (read against the pantry on the server, or carried without kcal), with its
 * servings. The week's plan is made when there is none. Enter saves.
 */
const props = defineProps<{ date: string; dateLabel: string; slot: MealSlot | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ added: [] }>()
const { t, slotName } = usePlanWords()
const add = useAddPlanEntryMutation()

const slot = ref<MealSlot>('rucak')
const mode = ref<'recipe' | 'words'>('recipe')
const recipe = ref<RecipeView | null>(null)
const words = ref('')
const count = ref<number | null>(1)
const error = ref<string | null>(null)
const pickerOpen = ref(false)
const form = ref<HTMLElement | null>(null)

watch(open, async (o) => {
  if (!o) return
  slot.value = props.slot ?? 'rucak'
  recipe.value = null
  words.value = ''
  count.value = 1
  error.value = null
  await nextTick()
  if (mode.value === 'words') form.value?.querySelector('input')?.focus()
})
watch(mode, async (m) => {
  if (m !== 'words') return
  await nextTick()
  form.value?.querySelector('input')?.focus()
})

const slotOptions = computed(() => MEAL_SLOTS.map((s) => ({ value: s, label: slotName(s) })))
const modeOptions = computed(() => [
  { value: 'recipe' as const, label: t('nutrition.plan.entry.recipe') },
  { value: 'words' as const, label: t('nutrition.plan.entry.words') },
])
const ready = computed(() => (mode.value === 'recipe' ? !!recipe.value : words.value.trim().length > 0))

async function save(): Promise<void> {
  if (!ready.value || add.isPending.value) return
  error.value = null
  const servings = count.value && count.value > 0 ? count.value : 1
  const body = mode.value === 'recipe' && recipe.value
    ? { date: props.date, slot: slot.value, recipe_id: recipe.value.id, servings }
    : { date: props.date, slot: slot.value, sentence: words.value.trim(), servings }
  try {
    const r = await add.mutateAsync(body)
    if (r.status === 'queued') toast({ title: t('nutrition.plan.queued'), tone: 'info' })
    else toast({ title: t('nutrition.plan.entry.added', { slot: slotName(slot.value) }), tone: 'ok' })
    emit('added')
    open.value = false
  } catch (e) {
    const fields = writeErrorFields(e)
    const codes = Object.values(fields).flat()
    error.value = codes.includes('day_is_over') ? t('nutrition.plan.entry.dayOver') : codes.length ? t('nutrition.plan.entry.invalid') : t('nutrition.plan.writeFailed')
  }
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('nutrition.plan.entry.title')" :subtitle="dateLabel" icon="duotone-list-plus" tone="kcal">
    <form ref="form" class="flex flex-col gap-4" @submit.prevent="save">
      <MpSegmented v-model="slot" :label="t('nutrition.plan.entry.slot')" :options="slotOptions" variant="accent" block />
      <MpSegmented v-model="mode" :label="t('nutrition.plan.entry.kind')" :options="modeOptions" size="sm" block />
      <template v-if="mode === 'recipe'">
        <MpRow
          as="button"
          icon="duotone-books"
          tone="kcal"
          :title="recipe ? recipe.name : t('nutrition.plan.entry.pick')"
          :sub="recipe ? (recipe.per_serving?.kcal != null ? t('nutrition.plan.picker.perServing', { kcal: kcal(recipe.per_serving.kcal) }) : t('nutrition.plan.picker.notCosted')) : t('nutrition.plan.entry.pickHint')"
          @click="pickerOpen = true"
        />
      </template>
      <MpField v-else :label="t('nutrition.plan.entry.wordsLabel')" :hint="t('nutrition.plan.entry.wordsHint')">
        <MpInput v-model="words" :placeholder="t('nutrition.plan.entry.wordsPlaceholder')" enterkeyhint="done" autocomplete="off" />
      </MpField>
      <MpField :label="t('nutrition.plan.entry.servings')" :error="error ?? undefined">
        <MpStepper v-model="count" :label="t('nutrition.plan.entry.servings')" :min="0.5" :max="20" :step="0.5" :digits="1" trim size="lg" block tone="kcal" />
      </MpField>
      <button type="submit" hidden />
    </form>
    <template #footer>
      <MpButton variant="ghost" @click="open = false">{{ t('nutrition.plan.cancel') }}</MpButton>
      <MpButton variant="primary" icon="regular-plus" :disabled="!ready" :loading="add.isPending.value" @click="save">{{ t('nutrition.plan.entry.save', { slot: slotName(slot) }) }}</MpButton>
    </template>
  </MpSheet>
  <RecipePickerSheet v-model:open="pickerOpen" :title="t('nutrition.plan.entry.pickTitle')" :subtitle="dateLabel" @pick="(r) => (recipe = r)" />
</template>
