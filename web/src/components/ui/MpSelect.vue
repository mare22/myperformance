<script setup lang="ts" generic="T extends string | number">
import MpIcon from './MpIcon.vue'
import { useFieldControl } from './field'

/** theme: `.mp-select` (forms.css) - a short fixed list. For anything searchable use MpSearch. */
defineOptions({ inheritAttrs: false })
const props = defineProps<{
  options: Array<{ value: T; label: string; disabled?: boolean }>
  id?: string
  size?: 'sm' | 'lg'
  invalid?: boolean
}>()
const model = defineModel<T>()
const field = useFieldControl(props)
</script>

<template>
  <div class="mp-select">
    <select
      v-bind="$attrs"
      :id="field.id.value"
      v-model="model"
      class="mp-input"
      :data-size="size"
      :aria-invalid="field.invalid.value ? 'true' : undefined"
      :aria-describedby="field.describedBy.value"
    >
      <option v-for="option in options" :key="option.value" :value="option.value" :disabled="option.disabled">{{ option.label }}</option>
    </select>
    <MpIcon name="bold-caret-down" class="mp-select__caret" />
  </div>
</template>
