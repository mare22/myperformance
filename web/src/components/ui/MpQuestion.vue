<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import MpIcon from './MpIcon.vue'

/**
 * theme: `.mp-question` (chat.css) - the coach asks: a form inside its answer, one question at a
 * time under a row of `steps` (a check on the answered ones, a tap goes there; none for a single
 * question). Slot default: the choices (MpOption rows, a text field); slot `foot`: skip and next.
 * `folded` draws the one line it becomes once answered. Moving to another question moves focus to
 * its words, so a screen reader reads it. Emits `step` (an index) and `submit`.
 */
const props = defineProps<{
  label: string
  question: string
  hint?: string
  steps: Array<{ key: string; label: string; aria: string; done?: boolean }>
  current: number
  folded?: string
}>()
const emit = defineEmits<{ step: [index: number]; submit: [] }>()
const legend = ref<HTMLElement | null>(null)
watch(
  () => props.current,
  async () => {
    await nextTick()
    legend.value?.focus({ preventScroll: true })
  },
)
</script>

<template>
  <p v-if="folded" class="mp-question__done"><MpIcon name="bold-check" />{{ folded }}</p>
  <form v-else class="mp-question" :aria-label="label" aria-live="off" @submit.prevent="emit('submit')">
    <div v-if="steps.length > 1" class="mp-question__steps">
      <button v-for="(s, i) in steps" :key="s.key" class="mp-question__step" type="button" :aria-label="s.aria" :aria-current="i === current ? 'step' : undefined" @click="emit('step', i)">
        <MpIcon v-if="s.done && i !== current" name="bold-check" />{{ s.label }}
      </button>
    </div>
    <fieldset class="mp-question__set">
      <legend ref="legend" class="mp-question__legend" tabindex="-1">{{ question }}</legend>
      <p v-if="hint" class="mp-question__hint">{{ hint }}</p>
      <slot />
    </fieldset>
    <div class="mp-question__foot"><slot name="foot" /></div>
  </form>
</template>
