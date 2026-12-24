<script setup lang="ts">
import { useId } from 'vue'
import MpIcon from './MpIcon.vue'
import MpInfo from './MpInfo.vue'
import { bool } from './types'

/**
 * theme: `.mp-fold` (lists.css) - a setting few people change, as a row of an MpList: its `title` and
 * what it is set to (`value`, already in words). A tap opens its fields (the slot) in place, so they
 * are saved with the rest of the card; the value gives way to the "i" (`info`, emits `info`).
 * v-model:open, so a field inside that has an error can be shown.
 */
defineProps<{
  title: string
  value?: string
  /** the "i" button's accessible name; emits `info` */
  info?: string
  infoOpen?: boolean
}>()
const emit = defineEmits<{ info: [] }>()
const open = defineModel<boolean>('open', { default: false })
const bodyId = `fold-${useId()}`
</script>

<template>
  <div class="mp-fold" :data-state="open ? 'open' : undefined">
    <div class="mp-fold__head">
      <button type="button" class="mp-fold__toggle" :aria-expanded="bool(open)" :aria-controls="open ? bodyId : undefined" @click="open = !open">
        <span class="mp-fold__title">{{ title }}</span>
        <span v-if="value && !open" class="mp-fold__value">{{ value }}</span>
        <MpIcon name="regular-caret-down" />
      </button>
      <MpInfo v-if="info && open" :label="info" :expanded="infoOpen" @click="emit('info')" />
    </div>
    <div v-if="open" :id="bodyId" class="mp-fold__body"><slot /></div>
  </div>
</template>
