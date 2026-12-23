<script setup lang="ts" generic="T extends string | number">
import { bool } from './types'
/**
 * theme: `.mp-range` (charts.css) - the window presets of a chart (7 d · 28 d · 90 d · 1 g), under the
 * chart on phone, in its head on a wide frame. It stores nothing: v-model, the screen re-fetches.
 * The chosen window is also written in the card header and the tooltip note.
 */
defineProps<{
  label: string
  options: Array<{ value: T; label: string; disabled?: boolean }>
  size?: 'sm'
}>()
const model = defineModel<T>()
</script>

<template>
  <div class="mp-range" role="group" :aria-label="label" :data-size="size">
    <button
      v-for="option in options"
      :key="option.value"
      type="button"
      class="mp-range__item"
      :aria-pressed="bool(option.value === model)"
      :disabled="option.disabled"
      @click="model = option.value"
    >
      {{ option.label }}
    </button>
  </div>
</template>
