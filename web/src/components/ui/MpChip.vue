<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import MpIcon from './MpIcon.vue'
import { bool } from './types'
import type { Tone } from './types'

/**
 * theme: `.mp-chip` (chips.css) - filters and quick presets. Selectable: a button with
 * `pressed` (v-model:pressed). `removable`: a span with a remove button (emits `remove`).
 * `dot` shows the tone's dot (sport filters).
 */
const props = withDefaults(
  defineProps<{
    tone?: Tone
    dot?: boolean
    variant?: 'outline'
    size?: 'sm'
    disabled?: boolean
    removable?: boolean
    /** remove button's name; default "Remove filter <text>" needs `text` */
    removeLabel?: string
    /** the chip's words when the slot is not used (also used in the remove label) */
    text?: string
  }>(),
  {},
)
const pressed = defineModel<boolean | undefined>('pressed', { default: undefined })
const emit = defineEmits<{ remove: []; click: [event: MouseEvent] }>()
const { t } = useI18n()

function click(event: MouseEvent): void {
  if (pressed.value !== undefined) pressed.value = !pressed.value
  emit('click', event)
}
const removeName = () => props.removeLabel ?? t('ui.removeFilter', { name: props.text ?? '' })
</script>

<template>
  <span v-if="removable" class="mp-chip" :data-tone="tone" :data-variant="variant" :data-size="size">
    <span v-if="dot" class="mp-chip__dot" /><slot>{{ text }}</slot>
    <button class="mp-chip__remove" type="button" :aria-label="removeName()" :disabled="disabled" @click="emit('remove')"><MpIcon name="bold-x" /></button>
  </span>
  <button
    v-else
    class="mp-chip"
    type="button"
    :aria-pressed="pressed === undefined ? undefined : bool(pressed)"
    :data-tone="tone"
    :data-variant="variant"
    :data-size="size"
    :disabled="disabled"
    @click="click"
  >
    <span v-if="dot" class="mp-chip__dot" /><slot>{{ text }}</slot>
  </button>
</template>
