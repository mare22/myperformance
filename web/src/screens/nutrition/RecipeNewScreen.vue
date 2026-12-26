<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { useRouter } from 'vue-router'
import { MpTopbarButton } from '../../components/ui'
import { nutritionKeys, type RecipeView } from '../../api/nutrition'
import { PageDetail } from '../../layouts/templates'
import { toast } from '../../lib/toast'
import RecipeForm from './pantry/RecipeForm.vue'

/**
 * Novi recept (`/nutrition/recipes/new`): the builder, empty. Saved, it opens the recipe it made
 * (replacing this page in the history); kept offline, it returns to the book with a toast.
 */
const { t } = useI18n()
const router = useRouter()
const qc = useQueryClient()
const formRef = ref<InstanceType<typeof RecipeForm> | null>(null)

function saved(recipe: RecipeView | null): void {
  if (recipe) {
    qc.setQueryData(nutritionKeys.recipe(recipe.id), recipe)
    toast({ title: t('nutrition.recipe.created', { name: recipe.name }), tone: 'ok' })
    void router.replace({ name: 'nutrition-recipe', params: { id: recipe.id } })
  } else {
    toast({ title: t('nutrition.pantry.queued'), tone: 'info' })
    void router.replace({ name: 'nutrition-recipes' })
  }
}
function cancel(): void {
  if (window.history.state?.back) router.back()
  else void router.replace({ name: 'nutrition-recipes' })
}
</script>

<template>
  <PageDetail :title="t('nutrition.recipe.new')" :back="{ name: 'nutrition-recipes' }">
    <template #actions>
      <MpTopbarButton icon="regular-check" tone="accent" :label="t('nutrition.recipe.form.create')" @click="formRef?.save()" />
    </template>
    <template #hero>
      <RecipeForm ref="formRef" @saved="saved" @cancel="cancel" />
    </template>
  </PageDetail>
</template>
