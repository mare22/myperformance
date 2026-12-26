<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpTabs } from '../../components/ui'

/**
 * The Nutrition module's sections (routed tabs): Diary · Plan · Foods · Recipes. Shopping is
 * reached from the meal plan, a food from Foods, a recipe from Recipes; their screens mark the
 * section they belong to. Every nutrition screen puts this at the top of its template.
 */
export type NutritionSection = 'diary' | 'plan' | 'foods' | 'recipes'

const props = defineProps<{ current: NutritionSection }>()
const { t } = useI18n()

const ROUTES: Record<NutritionSection, string> = { diary: 'nutrition', plan: 'nutrition-plan', foods: 'nutrition-foods', recipes: 'nutrition-recipes' }
const items = computed(() =>
  (Object.keys(ROUTES) as NutritionSection[]).map((s) => ({ value: s, label: t(`nutrition.tab.${s}`), to: { name: ROUTES[s] } })),
)
const model = computed(() => props.current)
</script>

<template>
  <MpTabs :label="t('nutrition.tabs')" :items="items" :model-value="model" />
</template>
