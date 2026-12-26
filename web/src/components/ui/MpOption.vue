<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { Tone } from './types'

/**
 * theme: `.mp-option` (forms.css) - a choice as a card row, one of a few rich options: a radio whose
 * v-model is the chosen value, or with `multi` a checkbox with its own v-model:checked.
 */
defineOptions({ inheritAttrs: false })
const props = defineProps<{
  value: string | number
  title: string
  sub?: string
  /** one short figure the option stands for, already formatted ("2,367 kcal") */
  note?: string
  icon?: IconName
  tone?: Tone
  disabled?: boolean
  multi?: boolean
}>()
const model = defineModel<string | number | null>()
const checked = defineModel<boolean>('checked', { default: false })

const isOn = () => (props.multi ? checked.value : model.value === props.value)
function change(event: Event): void {
  const on = (event.target as HTMLInputElement).checked
  if (props.multi) checked.value = on
  else if (on) model.value = props.value
}
</script>

<template>
  <label class="mp-option" :data-tone="tone">
    <input v-bind="$attrs" :type="multi ? 'checkbox' : 'radio'" :value="value" :checked="isOn()" :disabled="disabled" @change="change" />
    <MpIconTile v-if="icon" :icon="icon" :tone="tone" size="sm" />
    <span class="mp-option__main"><span class="mp-option__title">{{ title }}</span><span v-if="sub" class="mp-option__sub">{{ sub }}</span></span>
    <span v-if="note" class="mp-option__note">{{ note }}</span>
    <span class="mp-option__mark"><MpIcon name="bold-check" /></span>
  </label>
</template>
