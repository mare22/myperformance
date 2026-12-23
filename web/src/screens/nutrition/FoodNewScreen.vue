<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { useRoute, useRouter } from 'vue-router'
import { MpTopbarButton } from '../../components/ui'
import { nutritionKeys, type FoodDetail } from '../../api/nutrition'
import { PageDetail } from '../../layouts/templates'
import { toast } from '../../lib/toast'
import FoodForm from './pantry/FoodForm.vue'

/**
 * Nova namirnica (`/ishrana/namirnice/nova?name=&barcode=`): the food form, empty or with the name
 * the search (or the barcode the catalogue) did not find. Saved, it opens the food it made (replacing this page in the history, so
 * back returns to the pantry); kept offline, it goes back to the pantry with a toast.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const qc = useQueryClient()
const initialName = computed(() => (typeof route.query.name === 'string' ? route.query.name.slice(0, 255) : ''))
/** a barcode nothing had ("Barkod" -> "Nova namirnica"): the new food carries it */
const initialBarcode = computed(() => (typeof route.query.barcode === 'string' && /^\d{4,14}$/.test(route.query.barcode) ? route.query.barcode : ''))
const formRef = ref<InstanceType<typeof FoodForm> | null>(null)

function saved(food: FoodDetail | null): void {
  if (food) {
    qc.setQueryData(nutritionKeys.food(food.id), food)
    toast({ title: t('nutrition.food.created', { name: food.name }), tone: 'ok' })
    void router.replace({ name: 'nutrition-food', params: { id: food.id } })
  } else {
    toast({ title: t('nutrition.pantry.queued'), tone: 'info' })
    void router.replace({ name: 'nutrition-foods' })
  }
}
function cancel(): void {
  if (window.history.state?.back) router.back()
  else void router.replace({ name: 'nutrition-foods' })
}
</script>

<template>
  <PageDetail :title="t('nutrition.food.new')" :back="{ name: 'nutrition-foods' }">
    <template #actions>
      <MpTopbarButton icon="regular-check" tone="accent" :label="t('nutrition.food.form.create')" @click="formRef?.save()" />
    </template>
    <template #hero>
      <FoodForm ref="formRef" :initial-name="initialName" :initial-barcode="initialBarcode" @saved="saved" @cancel="cancel" />
    </template>
  </PageDetail>
</template>
