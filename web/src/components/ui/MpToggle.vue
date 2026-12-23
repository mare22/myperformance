<script setup lang="ts">
import type { Tone } from './types'

/** theme: `.mp-toggle` (forms.css) - an on/off setting. `layout="row"`: full width, switch right. */
defineOptions({ inheritAttrs: false })
defineProps<{
  label: string
  hint?: string
  layout?: 'row'
  size?: 'sm'
  tone?: Tone
  disabled?: boolean
}>()
const model = defineModel<boolean>({ default: false })
</script>

<template>
  <label class="mp-toggle" :data-layout="layout" :data-size="size" :data-tone="tone">
    <input v-bind="$attrs" v-model="model" type="checkbox" role="switch" :disabled="disabled" />
    <span class="mp-toggle__track" />
    <span class="mp-toggle__label">{{ label }}<span v-if="hint" class="mp-toggle__hint">{{ hint }}</span></span>
  </label>
</template>
