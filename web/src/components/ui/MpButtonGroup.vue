<script setup lang="ts" generic="T extends string | number">
import { bool, flag } from './types'

/**
 * theme: `.mp-btn-group` (actions.css) - joined buttons for a small set of exclusive choices in a
 * toolbar (period, prev/label/next). Give `options` + v-model for a choice (aria-pressed), or put
 * `MpButton`s in the slot. For a view switch inside a card use `MpSegmented`.
 */
defineProps<{
  label: string
  options?: Array<{ value: T; label: string; disabled?: boolean }>
  size?: 'sm' | 'md' | 'lg'
  block?: boolean
}>()
const model = defineModel<T>()
</script>

<template>
  <div class="mp-btn-group" role="group" :aria-label="label" :data-block="flag(block)">
    <slot>
      <button
        v-for="option in options"
        :key="option.value"
        type="button"
        class="mp-btn"
        :data-size="size ?? 'sm'"
        :aria-pressed="bool(option.value === model)"
        :disabled="option.disabled"
        @click="model = option.value"
      >
        <span class="mp-btn__label">{{ option.label }}</span>
      </button>
    </slot>
  </div>
</template>
