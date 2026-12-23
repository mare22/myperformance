<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import type { Tone } from './types'

/**
 * theme: `.mp-success` (feedback.css) - the one success flash (set complete, meal saved). Remove it
 * after ~2 s or on the next interaction. `block` for a sheet footer, `hero` for a PB / finished workout.
 */
defineProps<{
  text: string
  sub?: string
  variant?: 'block' | 'hero'
  tone?: Tone
}>()
</script>

<template>
  <span class="mp-success" role="status" :data-variant="variant" :data-tone="tone">
    <span class="mp-success__mark"><MpIcon name="bold-check" /></span>
    <span class="mp-success__text">{{ text }}<span v-if="sub" class="mp-success__sub">{{ sub }}</span></span>
  </span>
</template>
