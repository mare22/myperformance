<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { Tone } from './types'

/** theme: `.mp-option` (forms.css) - a radio as a card row: one of a few rich options. */
defineOptions({ inheritAttrs: false })
const props = defineProps<{
  value: string | number
  title: string
  sub?: string
  icon?: IconName
  tone?: Tone
  disabled?: boolean
}>()
const model = defineModel<string | number | null>()

function change(event: Event): void {
  if ((event.target as HTMLInputElement).checked) model.value = props.value
}
</script>

<template>
  <label class="mp-option" :data-tone="tone">
    <input v-bind="$attrs" type="radio" :value="value" :checked="model === value" :disabled="disabled" @change="change" />
    <MpIconTile v-if="icon" :icon="icon" :tone="tone" size="sm" />
    <span class="mp-option__main"><span class="mp-option__title">{{ title }}</span><span v-if="sub" class="mp-option__sub">{{ sub }}</span></span>
    <span class="mp-option__mark"><MpIcon name="bold-check" /></span>
  </label>
</template>
