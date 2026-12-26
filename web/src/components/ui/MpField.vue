<script setup lang="ts">
import { computed, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import MpIcon from './MpIcon.vue'
import MpInfo from './MpInfo.vue'
import { provideField } from './field'

/**
 * theme: `.mp-field` (forms.css) - every labelled control. The control in the slot (MpInput,
 * MpSelect, MpInputGroup > MpInput, MpSearch...) takes its id, aria-describedby and aria-invalid from
 * here. `error` replaces the hint and marks the control invalid. `info` puts the "i" at the end of
 * the label's line (it emits `info`; the explanation is the screen's sheet) and slot `badge` a small
 * MpBadge beside the label, saying what kind of value the field holds ("estimate").
 * `aside` is a value read off the field ("34 yrs"), at the end of that line too.
 */
const props = defineProps<{
  label: string
  /** the control's id; generated when absent */
  id?: string
  hint?: string
  error?: string
  /** prints "(optional)" after the label */
  optional?: boolean
  /** `span` for a value that is not a form control (a key to copy): it is then labelled by id */
  labelTag?: 'label' | 'span'
  /** the "i" button's accessible name ("What the maximum heart rate is"); emits `info` */
  info?: string
  infoOpen?: boolean
  aside?: string
}>()
const emit = defineEmits<{ info: [] }>()

const { t } = useI18n()
const generated = useId()
const id = computed(() => props.id ?? `f-${generated}`)
const hintId = computed(() => `${id.value}-hint`)
const errorId = computed(() => `${id.value}-error`)

provideField({
  id,
  describedBy: computed(() => (props.error ? errorId.value : props.hint ? hintId.value : undefined)),
  invalid: computed(() => !!props.error),
})
</script>

<template>
  <div class="mp-field">
    <div v-if="info || aside || $slots.badge" class="mp-field__head">
      <component :is="labelTag ?? 'label'" :id="`${id}-label`" class="mp-field__label" :for="labelTag === 'span' ? undefined : id">
        {{ label }}<template v-if="optional">&nbsp;<span class="mp-field__optional">({{ t('ui.optional') }})</span></template>
      </component>
      <slot name="badge" />
      <span v-if="aside" class="mp-field__aside">{{ aside }}</span>
      <MpInfo v-if="info" :label="info" :expanded="infoOpen" @click="emit('info')" />
    </div>
    <component :is="labelTag ?? 'label'" v-else :id="`${id}-label`" class="mp-field__label" :for="labelTag === 'span' ? undefined : id">
      {{ label }}<template v-if="optional">&nbsp;<span class="mp-field__optional">({{ t('ui.optional') }})</span></template>
    </component>
    <slot :id="id" :labelId="`${id}-label`" />
    <span v-if="error" :id="errorId" class="mp-field__error" role="alert"><MpIcon name="fill-warning-circle" />{{ error }}</span>
    <span v-else-if="hint" :id="hintId" class="mp-field__hint">{{ hint }}</span>
    <slot name="after" />
  </div>
</template>
