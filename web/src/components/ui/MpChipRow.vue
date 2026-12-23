<script setup lang="ts" generic="T extends string | number">
import MpChip from './MpChip.vue'
import { flag, type Tone } from './types'

/**
 * theme: `.mp-chip-row` (chips.css) - a row of chips that scrolls sideways (`wrap` wraps). With
 * `options` it is a choice: v-model is one value, or an array with `multiple`. A single choice stays
 * chosen unless `clearable`: then a tap on it un-chooses it (the model becomes null). Or put MpChips
 * in the slot.
 */
const props = defineProps<{
  label: string
  options?: Array<{ value: T; label: string; tone?: Tone; dot?: boolean; disabled?: boolean }>
  multiple?: boolean
  clearable?: boolean
  wrap?: boolean
  size?: 'sm'
  variant?: 'outline'
}>()
const model = defineModel<T | T[] | null>()

function selected(value: T): boolean {
  return Array.isArray(model.value) ? model.value.includes(value) : model.value === value
}
function toggle(value: T): void {
  if (props.multiple) {
    const list = Array.isArray(model.value) ? model.value : []
    model.value = list.includes(value) ? list.filter((v) => v !== value) : [...list, value]
  } else {
    model.value = props.clearable && model.value === value ? null : value
  }
}
</script>

<template>
  <div class="mp-chip-row" role="group" :aria-label="label" :data-wrap="flag(wrap)">
    <slot>
      <MpChip
        v-for="option in options"
        :key="option.value"
        :pressed="selected(option.value)"
        :tone="option.tone"
        :dot="option.dot"
        :size="size"
        :variant="variant"
        :disabled="option.disabled"
        @click="toggle(option.value)"
      >
        {{ option.label }}
      </MpChip>
    </slot>
  </div>
</template>
