<script setup lang="ts">
import MpDelta from './MpDelta.vue'
import type { DeltaProps } from './types'

/** theme: `.mp-weekstrip-head` (sport.css) - the week's total, its goal, a delta and the progress bar. */
defineProps<{
  total: string
  unit?: string
  goal?: string
  /** 0-1 of the goal */
  progress?: number
  delta?: DeltaProps
}>()
</script>

<template>
  <div class="mp-weekstrip-head" :style="progress !== undefined ? { '--mp-progress': progress } : undefined">
    <div class="mp-weekstrip-head__row">
      <span class="mp-weekstrip-head__total mp-num">{{ total }}<span v-if="unit" class="mp-num__unit">{{ unit }}</span><span v-if="goal" class="mp-weekstrip-head__goal">{{ goal }}</span></span>
      <MpDelta v-if="delta" v-bind="delta" size="sm" />
    </div>
    <span class="mp-weekstrip-head__bar" />
  </div>
</template>
