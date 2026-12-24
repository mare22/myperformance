<script setup lang="ts" generic="T">
import { useI18n } from 'vue-i18n'
import { MpButton, MpEmpty, MpSkeleton } from '../../components/ui'

/**
 * What a step of the first-run setup works on, once it is here: a placeholder while it loads,
 * a way to ask again when it did not arrive, and then the step itself (the slot) with the data.
 */
defineProps<{ data: T | undefined; pending: boolean }>()
defineEmits<{ retry: [] }>()
defineSlots<{ default(props: { data: T }): unknown }>()
const { t } = useI18n()
</script>

<template>
  <div v-if="data === undefined && pending" aria-busy="true"><MpSkeleton shape="card" /></div>
  <MpEmpty v-else-if="data === undefined" variant="card" tone="info" icon="duotone-wifi-slash" :title="t('common.network')">
    <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="$emit('retry')">{{ t('common.retry') }}</MpButton></template>
  </MpEmpty>
  <slot v-else :data="data" />
</template>
