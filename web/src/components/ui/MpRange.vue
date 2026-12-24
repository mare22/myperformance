<script setup lang="ts" generic="T extends string | number">
import { bool, flag } from './types'
/**
 * theme: `.mp-range` (charts.css) - the window presets of a chart (7 d · 28 d · 90 d · 1 g), under the
 * chart on phone, in its head on a wide frame. It stores nothing: v-model, the screen re-fetches.
 * The chosen window is also written in the card header and the tooltip note. `block`: the presets
 * share the whole width (the range of a chart card that has nothing beside it).
 */
defineProps<{
  label: string
  options: Array<{ value: T; label: string; disabled?: boolean }>
  size?: 'sm'
  block?: boolean
}>()
const model = defineModel<T>()
</script>

<template>
  <div class="mp-range" role="group" :aria-label="label" :data-size="size" :data-block="flag(block)">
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
