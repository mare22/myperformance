<script setup lang="ts">
import { computed, useId } from 'vue'
import { isMissing } from '../../lib/format'
import MpIcon from './MpIcon.vue'
import { provideField } from './field'

/**
 * theme: `.mp-amount` (forms.css) - one line of a small calculation: its name, a short field (the
 * slot: MpInputGroup > MpInput, which takes its id and error state from here) and what it comes to
 * (`result`, already formatted; null = dash). Without a field the line is only a name and a result.
 */
const props = defineProps<{
  label: string
  result: string | null
  /** the control's id; generated when absent */
  id?: string
  error?: string
}>()
const generated = useId()
const id = computed(() => props.id ?? `a-${generated}`)
const errorId = computed(() => `${id.value}-error`)

provideField({
  id,
  describedBy: computed(() => (props.error ? errorId.value : undefined)),
  invalid: computed(() => !!props.error),
})
</script>

<template>
  <div class="mp-amount">
    <label v-if="$slots.default" class="mp-amount__label" :for="id">{{ label }}</label>
    <span v-else class="mp-amount__label">{{ label }}</span>
    <slot />
    <span class="mp-amount__result mp-num"><span v-if="isMissing(result)" class="mp-dash">—</span><template v-else>{{ result }}</template></span>
    <span v-if="error" :id="errorId" class="mp-field__error" role="alert"><MpIcon name="fill-warning-circle" />{{ error }}</span>
  </div>
</template>
