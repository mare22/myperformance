<script setup lang="ts">
import { computed, ref, watchEffect } from 'vue'
import MpIcon from './MpIcon.vue'
import type { Tone } from './types'

/**
 * theme: `.mp-check` (forms.css) - checkbox (v-model boolean) or radio (`type="radio"`, v-model is
 * the group's value, `value` this option's). `layout="row"` puts the box on the right; stack rows
 * in MpCheckList. Attributes (name, id, required) go to the input.
 */
defineOptions({ inheritAttrs: false })
const props = defineProps<{
  label: string
  hint?: string
  type?: 'checkbox' | 'radio'
  value?: string | number
  indeterminate?: boolean
  layout?: 'row'
  tone?: Tone
  disabled?: boolean
}>()
const model = defineModel<boolean | string | number | null>()

const input = ref<HTMLInputElement | null>(null)
const isRadio = computed(() => props.type === 'radio')
const checked = computed(() => (isRadio.value ? model.value === props.value : model.value === true))

watchEffect(() => {
  if (input.value) input.value.indeterminate = !!props.indeterminate
})

function change(event: Event): void {
  const target = event.target as HTMLInputElement
  if (isRadio.value) {
    if (target.checked && props.value !== undefined) model.value = props.value
  } else {
    model.value = target.checked
  }
}
</script>

<template>
  <label class="mp-check" :data-layout="layout" :data-tone="tone">
    <input
      v-bind="$attrs"
      ref="input"
      :type="isRadio ? 'radio' : 'checkbox'"
      :value="value"
      :checked="checked"
      :disabled="disabled"
      @change="change"
    />
    <span class="mp-check__box"><MpIcon v-if="!isRadio" name="bold-check" /></span>
    <span class="mp-check__label">{{ label }}<template v-if="hint">&nbsp;<span class="mp-check__hint">{{ hint }}</span></template></span>
  </label>
</template>
