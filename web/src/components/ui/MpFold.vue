<script setup lang="ts">
import { useId } from 'vue'
import MpIcon from './MpIcon.vue'
import MpInfo from './MpInfo.vue'
import type { IconName } from './icons'
import { bool } from './types'

/**
 * theme: `.mp-fold` (lists.css) - a setting few people change, as a row of an MpList: its `title` and
 * what it is set to (`value`, already in words). A tap opens its fields (the slot) in place, so they
 * are saved with the rest of the card; the value gives way to the "i" (`info`, emits `info`).
 * v-model:open, so a field inside that has an error can be shown.
 * `variant="rows"`: the fold closes the rest of a list of rows (the "Ostalo" of the exercise list):
 * a quiet title, and the slot is rows that continue the list's hairlines.
 * `variant="card"` with an `icon`: the fold stands among MpExercise cards, on their edges ("What you
 * wrote"); the slot is an MpCardNote with `words`.
 */
defineProps<{
  title: string
  value?: string
  /** the "i" button's accessible name; emits `info` */
  info?: string
  infoOpen?: boolean
  variant?: 'rows' | 'card'
  /** in front of the title, only with `variant="card"` */
  icon?: IconName
}>()
const emit = defineEmits<{ info: [] }>()
const open = defineModel<boolean>('open', { default: false })
const bodyId = `fold-${useId()}`
</script>

<template>
  <div class="mp-fold" :data-variant="variant" :data-state="open ? 'open' : undefined">
    <div class="mp-fold__head">
      <button type="button" class="mp-fold__toggle" :aria-expanded="bool(open)" :aria-controls="open ? bodyId : undefined" @click="open = !open">
        <span v-if="icon" class="mp-fold__mark"><MpIcon :name="icon" /></span>
        <span class="mp-fold__title">{{ title }}</span>
        <span v-if="value && !open" class="mp-fold__value">{{ value }}</span>
        <MpIcon :name="variant === 'card' ? 'bold-caret-down' : 'regular-caret-down'" />
      </button>
      <MpInfo v-if="info && open" :label="info" :expanded="infoOpen" @click="emit('info')" />
    </div>
    <div v-if="open" :id="bodyId" class="mp-fold__body"><slot /></div>
  </div>
</template>
