<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpButton } from '../../../components/ui'
import { useActivitiesQuery } from '../../../api/training/queries'
import type { TrainingFilters } from '../../../api/training/filters'
import { num } from '../../../lib/format'

/**
 * The sheet's primary button, saying how many sessions the draft would show ("Prikaži 42
 * treninga"). It lives only while the sheet is open (it is in the sheet's footer), asks for one
 * row without route shapes, and waits for the typing to settle before it asks.
 */
const props = defineProps<{ filters: TrainingFilters; disabled?: boolean }>()
const emit = defineEmits<{ apply: [] }>()
const { t } = useI18n()

const settled = ref<TrainingFilters>(props.filters)
let timer: ReturnType<typeof setTimeout> | undefined
watch(
  () => props.filters,
  (next) => {
    clearTimeout(timer)
    timer = setTimeout(() => (settled.value = next), 300)
  },
  { deep: true },
)
const count = useActivitiesQuery(() => ({ ...settled.value, limit: 1, shapes: false }))
const total = computed(() => count.data.value?.total)
</script>

<template>
  <MpButton variant="primary" :disabled="disabled" :loading="count.isFetching.value && total === undefined" @click="emit('apply')">
    {{ total === undefined ? t('screens.feed.sheet.applyPlain') : t('screens.feed.sheet.apply', { n: num(total) }, total) }}
  </MpButton>
</template>
