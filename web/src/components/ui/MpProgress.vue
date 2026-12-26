<script setup lang="ts">
import { computed } from 'vue'
import type { Tone } from './types'

/**
 * theme: `.mp-progress` (feedback.css) - kcal/macros against a goal, plan progress, weekly km against
 * a band. `value` 0-1 (null = unknown: empty track); `goal` 0-1 places the goal hairline; `over`
 * hatches the fill (said in words in the foot, never red). `segments` makes it stacked.
 * `display` + `displayUnit` print the number (slot `value` replaces them); slots `foot-start` / `foot-end`.
 */
const props = defineProps<{
  label?: string
  value?: number | null
  goal?: number
  over?: boolean
  tone?: Tone
  size?: 'sm' | 'lg'
  variant?: 'bare'
  indeterminate?: boolean
  segments?: Array<{ tone: Tone; value: number }>
  /** the number beside the label, already formatted ("1,486"), and its unit or goal ("/ 2,137") */
  display?: string
  displayUnit?: string
}>()
const style = computed(() => {
  const s: Record<string, number> = {}
  if (props.value !== undefined && props.value !== null) s['--mp-progress'] = props.value
  if (props.goal !== undefined) s['--mp-goal'] = props.goal
  return s
})
</script>

<template>
  <div
    class="mp-progress"
    :data-tone="tone"
    :data-size="size"
    :data-variant="variant"
    :data-over="over ? '' : undefined"
    :data-state="indeterminate ? 'indeterminate' : undefined"
    :style="style"
  >
    <span v-if="label" class="mp-progress__label">{{ label }}</span>
    <span v-if="display || $slots.value" class="mp-progress__value"><slot name="value">{{ display }}<span v-if="displayUnit" class="mp-num__unit">{{ displayUnit }}</span></slot></span>
    <span v-if="segments" class="mp-progress__track" data-variant="stacked">
      <span v-for="(segment, i) in segments" :key="i" class="mp-progress__fill" :data-tone="segment.tone" :style="{ '--mp-progress': segment.value }" />
    </span>
    <span v-else class="mp-progress__track">
      <span class="mp-progress__fill" /><span v-if="goal !== undefined" class="mp-progress__goal" aria-hidden="true" />
    </span>
    <span v-if="$slots['foot-start'] || $slots['foot-end']" class="mp-progress__foot"><span><slot name="foot-start" /></span><span><slot name="foot-end" /></span></span>
  </div>
</template>
