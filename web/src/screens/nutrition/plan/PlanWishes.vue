<script setup lang="ts">
import { computed, ref } from 'vue'
import { useAddWishMutation, useDeleteWishMutation, writeErrorFields, type MealPlanPayload, type RecipeView, type Wish } from '../../../api/nutrition'
import { MpButton, MpCard, MpCardNote, MpEmpty, MpField, MpInput, MpList, MpRow, MpStepper } from '../../../components/ui'
import { kcal } from '../../../lib/format'
import { toast } from '../../../lib/toast'
import RecipePickerSheet from './RecipePickerSheet.vue'
import { usePlanWords } from './plan'

/**
 * Želje za sledeću nedelju: the dishes the user wants in the next plan, each with its servings and what
 * it comes to (costed on the server from a recipe or from the pantry; "nije obračunato" otherwise).
 * Two ways to add one - a sentence in their own words, or a recipe from the book (the heart on a
 * recipe does the same). A removed wish comes back with "Vrati". The notes they left for the planner
 * are listed under it.
 */
const props = defineProps<{ plan: MealPlanPayload }>()
const { t, servings, macroLine } = usePlanWords()

const add = useAddWishMutation()
const del = useDeleteWishMutation()

const text = ref('')
const count = ref<number | null>(1)
const pickerOpen = ref(false)
const error = ref<string | null>(null)

const open = computed(() => props.plan.wishes.filter((w) => !w.used_in_week))
const used = computed(() => props.plan.wishes.filter((w) => !!w.used_in_week))
const wishedRecipes = computed(() => open.value.map((w) => w.recipe?.id).filter((id): id is number => typeof id === 'number'))

function sub(w: Wish): string {
  const parts: string[] = [servings(w.servings)]
  if (w.kcal === null) parts.push(t('nutrition.plan.wishes.notCosted'))
  else {
    parts.push(`${kcal(w.kcal)} kcal`)
    if (w.macros) parts.push(macroLine(w.macros))
  }
  if (w.recipe && w.recipe.name && w.recipe.name !== w.text) parts.push(w.recipe.name)
  else if (w.basis === 'recipe') parts.push(t('nutrition.plan.wishes.recipe'))
  if (w.used_in_week) parts.push(t('nutrition.plan.wishes.used'))
  return parts.join(' · ')
}

async function send(body: { text?: string; recipe_id?: number; servings: number }, label: string): Promise<boolean> {
  error.value = null
  try {
    const r = await add.mutateAsync(body)
    if (r.status === 'queued') toast({ title: t('nutrition.plan.queued'), text: label, tone: 'info' })
    return true
  } catch (e) {
    const fields = writeErrorFields(e)
    error.value = Object.keys(fields).length ? t('nutrition.plan.wishes.invalid') : t('nutrition.plan.writeFailed')
    return false
  }
}

async function addText(): Promise<void> {
  const value = text.value.trim()
  if (!value || add.isPending.value) return
  const n = count.value && count.value > 0 ? count.value : 1
  if (await send({ text: value, servings: n }, value)) {
    text.value = ''
    count.value = 1
  }
}

function addRecipe(r: RecipeView): void {
  const n = count.value && count.value > 0 ? count.value : 1
  void send({ recipe_id: r.id, servings: n }, r.name).then((ok) => {
    if (ok) count.value = 1
  })
}

async function remove(w: Wish): Promise<void> {
  try {
    await del.mutateAsync({ id: w.id })
  } catch {
    toast({ title: t('nutrition.plan.writeFailed'), tone: 'watch' })
    return
  }
  toast({
    title: t('nutrition.plan.wishes.removed'),
    text: w.text,
    action: { label: t('nutrition.plan.undo'), run: () => void send(w.recipe ? { recipe_id: w.recipe.id, servings: w.servings } : { text: w.text, servings: w.servings }, w.text) },
  })
}
</script>

<template>
  <MpCard :title="t('nutrition.plan.wishes.title')" icon="duotone-heart" tone="kcal">
    <MpCardNote>{{ t('nutrition.plan.wishes.lede') }}</MpCardNote>
    <MpList v-if="plan.wishes.length" variant="plain">
      <MpRow v-for="w in [...open, ...used]" :key="w.id" size="sm" :title="w.text" :sub="sub(w)" :state="w.used_in_week ? 'done' : undefined">
        <template #trailing>
          <MpButton variant="ghost" size="sm" icon="regular-x" :label="t('nutrition.plan.wishes.remove', { name: w.text })" :disabled="del.isPending.value" @click="remove(w)" />
        </template>
      </MpRow>
    </MpList>
    <MpEmpty v-else size="sm" icon="duotone-heart" tone="kcal" :title="t('nutrition.plan.wishes.empty')" />

    <MpField :label="t('nutrition.plan.wishes.new')" :error="error ?? undefined">
      <MpInput v-model="text" :placeholder="t('nutrition.plan.wishes.placeholder')" enterkeyhint="done" autocomplete="off" @keydown.enter.prevent="addText" />
    </MpField>
    <div class="flex flex-wrap items-center gap-2">
      <MpStepper v-model="count" :label="t('nutrition.plan.wishes.servings')" :min="1" :max="14" :step="1" :unit="t('nutrition.plan.wishes.servingsUnit')" />
      <MpButton variant="primary" icon="regular-plus" :disabled="!text.trim()" :loading="add.isPending.value" @click="addText">{{ t('nutrition.plan.wishes.add') }}</MpButton>
      <MpButton variant="secondary" icon="regular-book-open" @click="pickerOpen = true">{{ t('nutrition.plan.wishes.fromRecipes') }}</MpButton>
    </div>

    <MpList v-if="plan.notes.length" :title="t('nutrition.plan.wishes.notes')" variant="plain">
      <MpRow v-for="n in plan.notes" :key="n.id" size="sm" :title="n.text" :sub="n.used_in_week ? t('nutrition.plan.wishes.used') : undefined" />
    </MpList>
  </MpCard>

  <RecipePickerSheet v-model:open="pickerOpen" :title="t('nutrition.plan.wishes.pickTitle')" :subtitle="servings(count ?? 1)" :exclude="wishedRecipes" @pick="addRecipe" />
</template>
