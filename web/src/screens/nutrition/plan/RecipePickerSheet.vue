<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRecipesQuery, type RecipeView } from '../../../api/nutrition'
import { MpButton, MpEmpty, MpInput, MpInputGroup, MpList, MpRow, MpSheet, MpSkeletonRow } from '../../../components/ui'
import { kcal } from '../../../lib/format'
import { usePlanWords } from './plan'

/**
 * Pick a recipe from the user's book (a wish for next week, a dish for a day of the plan). The search folds
 * diacritics on the server (đ = dj); the user picks - nothing is resolved by a guess. A recipe
 * that is not costed yet says so and can still be picked: the plan then carries it without kcal.
 */
const props = defineProps<{ title: string; subtitle?: string; exclude?: number[] }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ pick: [recipe: RecipeView] }>()
const { t } = usePlanWords()

const q = ref('')
const query = useRecipesQuery(() => ({ q: q.value.trim() || undefined }))
const recipes = computed(() => (query.data.value?.recipes ?? []).filter((r) => !r.archived && !(props.exclude ?? []).includes(r.id)))
const field = ref<HTMLElement | null>(null)

watch(open, async (o) => {
  if (!o) return
  q.value = ''
  await nextTick()
  field.value?.querySelector('input')?.focus()
})

function sub(r: RecipeView): string {
  const per = r.per_serving?.kcal
  const parts = [per === null || per === undefined ? t('nutrition.plan.picker.notCosted') : t('nutrition.plan.picker.perServing', { kcal: kcal(per) })]
  if (r.wished) parts.push(t('nutrition.plan.picker.wished'))
  return parts.join(' · ')
}
function pick(r: RecipeView): void {
  emit('pick', r)
  open.value = false
}
function first(): void {
  const r = recipes.value[0]
  if (r) pick(r)
}
</script>

<template>
  <MpSheet v-model:open="open" :title="title" :subtitle="subtitle" icon="duotone-books" tone="kcal" size="full">
    <div class="flex flex-col gap-3">
      <div ref="field">
        <MpInputGroup icon="regular-magnifying-glass" size="lg">
          <MpInput v-model="q" type="search" :placeholder="t('nutrition.plan.picker.search')" :aria-label="t('nutrition.plan.picker.search')" enterkeyhint="go" @keydown.enter.prevent="first" />
        </MpInputGroup>
      </div>
      <MpSkeletonRow v-if="query.isPending.value" />
      <MpEmpty v-else-if="query.isError.value" size="sm" icon="duotone-wifi-slash" tone="kcal" :title="t('nutrition.error.title')">
        <template #actions><MpButton variant="secondary" size="sm" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty v-else-if="!recipes.length" size="sm" icon="duotone-books" tone="kcal" :title="q.trim() ? t('nutrition.plan.picker.noMatch') : t('nutrition.plan.picker.empty')" />
      <MpList v-else variant="plain">
        <MpRow v-for="r in recipes" :key="r.id" as="button" size="sm" :title="r.name" :sub="sub(r)" @click="pick(r)" />
      </MpList>
    </div>
  </MpSheet>
</template>
