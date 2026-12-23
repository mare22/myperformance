<script setup lang="ts" generic="T extends string | number">
import { bool, flag, type Tone } from './types'

/**
 * theme: `.mp-segmented` (forms.css) - switching the view of one card or one value's unit.
 * `variant="accent"`: the selected item is filled (a choice that is itself an action, e.g. a meal slot).
 * `clearable`: a tap on the chosen item un-chooses it (the model becomes undefined), for an answer
 * that may be left out.
 */
const props = defineProps<{
  label: string
  options: Array<{ value: T; label: string; disabled?: boolean }>
  variant?: 'accent'
  shape?: 'square'
  size?: 'sm'
  block?: boolean
  tone?: Tone
  clearable?: boolean
}>()
const model = defineModel<T>()

function choose(value: T): void {
  model.value = props.clearable && model.value === value ? undefined : value
}
</script>

<template>
  <div class="mp-segmented" role="group" :aria-label="label" :data-variant="variant" :data-shape="shape" :data-size="size" :data-block="flag(block)" :data-tone="tone">
    <button
      v-for="option in options"
      :key="option.value"
      type="button"
      class="mp-segmented__item"
      :aria-pressed="bool(option.value === model)"
      :disabled="option.disabled"
      @click="choose(option.value)"
    >
      {{ option.label }}
    </button>
  </div>
</template>
