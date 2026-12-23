<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpBadge, MpBignum, MpButton, MpCard } from '../../../components/ui'
import type { RecipeView } from '../../../api/nutrition'
import { dateWeekday, kcal as fmtKcal, num } from '../../../lib/format'
import { dominantMacro, gramsText, macrosOf, MACROS, usePantryWords } from './pantry'

/**
 * One recipe in the book: per serving kcal (exact) and protein, the servings it makes, the heart
 * (a wish for next week's plan) and "Upiši" one tap away. A recipe with an uncosted line has no
 * per-serving number - it says so instead of guessing, and cannot be logged yet.
 */
const props = defineProps<{ recipe: RecipeView }>()
const emit = defineEmits<{ wish: []; log: [] }>()
const { t } = useI18n()
const words = usePantryWords()

const per = computed(() => props.recipe.per_serving)
const tone = computed(() => dominantMacro(macrosOf(per.value)) ?? 'kcal')
const subtitle = computed(() => {
  const r = props.recipe
  const parts = [words.servings(r.servings)]
  if (r.serving_g !== null) parts.push(t('nutrition.recipe.servingMass', { g: num(r.serving_g) }))
  return parts.join(' · ')
})
const foot = computed(() => {
  const r = props.recipe
  if (!r.loggable) return r.lines_costed < r.lines ? t('nutrition.recipe.notCosted', { n: r.lines - r.lines_costed }, r.lines - r.lines_costed) : t('nutrition.recipe.notLoggable')
  return r.last_logged ? t('nutrition.recipes.lastLogged', { date: dateWeekday(r.last_logged) }) : t('nutrition.recipes.neverLogged')
})
</script>

<template>
  <MpCard
    size="sm"
    :title="recipe.name"
    :subtitle="subtitle"
    icon="duotone-cooking-pot"
    :tone="tone"
    :action-label="t('nutrition.recipes.open', { name: recipe.name })"
    :action-to="{ name: 'nutrition-recipe', params: { id: recipe.id } }"
  >
    <template #header-end>
      <MpButton
        variant="ghost"
        size="sm"
        :tone="recipe.wished ? 'accent' : undefined"
        :icon="recipe.wished ? 'fill-heart' : 'regular-heart'"
        :pressed="recipe.wished"
        :label="recipe.wished ? t('nutrition.recipe.unwish') : t('nutrition.recipe.wish')"
        @click="emit('wish')"
      />
    </template>
    <div class="flex flex-wrap items-end justify-between gap-2">
      <MpBignum
        size="sm"
        :label="t('nutrition.recipe.perServing')"
        :value="per?.kcal === null || per?.kcal === undefined ? null : fmtKcal(per.kcal)"
        unit="kcal"
      />
      <div class="flex flex-wrap gap-1">
        <template v-if="per">
          <MpBadge v-for="m in MACROS" :key="m" :tone="m" size="sm">{{ words.macroShort(m) }} {{ gramsText(macrosOf(per)[m]) }}</MpBadge>
        </template>
      </div>
    </div>
    <template #footer>
      <span>{{ foot }}</span>
      <MpButton variant="soft" size="sm" tone="accent" icon="bold-plus" :disabled="!recipe.loggable" @click="emit('log')">{{ t('nutrition.recipes.log') }}</MpButton>
    </template>
  </MpCard>
</template>
