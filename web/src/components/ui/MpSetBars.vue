<script setup lang="ts">
import { computed } from 'vue'
import { setBars } from './strengthLayout'
import type { Tone } from './types'

/**
 * theme: `.mp-setbars` (strength.css) - the sets of one session as small bars, in a history row:
 * one bar per set in the order done, taller is heavier, the heaviest of the session in the full
 * tone. `values` are numbers in one unit (kg, seconds or repetitions; null = a set without one);
 * `max` is what the heights are measured against, so that the rows of a list compare (the heaviest
 * set of every session shown) - without it each session is measured against itself. `label` is the
 * accessible reading ("3 serije").
 */
const props = withDefaults(
  defineProps<{
    values: ReadonlyArray<number | null>
    label: string
    max?: number | null
    tone?: Tone
  }>(),
  { tone: 'strength' },
)
const bars = computed(() => setBars(props.values, props.max))
</script>

<template>
  <span class="mp-setbars" :data-tone="tone" role="img" :aria-label="label">
    <i v-for="(bar, index) in bars" :key="index" :data-top="bar.top ? '' : undefined" :style="{ '--mp-progress': bar.progress }" />
  </span>
</template>
