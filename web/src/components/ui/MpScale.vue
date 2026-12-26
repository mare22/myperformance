<script setup lang="ts">
import { computed } from 'vue'
import { bool, flag } from './types'
import type { Tone } from './types'

/**
 * theme: `.mp-scale` (forms.css) - session RPE (count 11: 0-10, Borg CR10) or a 1-5 Likert row
 * (count 5: 5 is always good). v-model is the number or null (not entered: a dash in the reading).
 * `previous` marks the answer of the day before with a faint dot (`data-previous`) and
 * `previousText` names it at the end of the reading ("yesterday 4 · Fresh").
 * `zeroLabel` (count 11 only) makes 0 a full-width button with those words above 1-10 in two rows of
 * five, for a rating whose 0 is an answer of its own ("0 No pain"). Under it stands one caption: both
 * ends of the legend, then `previousText`; the reading line is drawn only when `reading` is given.
 */
const props = withDefaults(
  defineProps<{
    label: string
    count?: 11 | 5
    /** the two ends of the legend ("Rest", "Maximal") */
    legend?: [string, string]
    /** the words for the chosen value, shown in the reading line */
    reading?: (value: number) => string
    size?: 'lg'
    tone?: Tone
    /** the answer of the day before (a faint dot on its button) */
    previous?: number | null
    /** its words at the end of the reading */
    previousText?: string
    /** the words of a full-width 0 ("No pain"); only with count 11 */
    zeroLabel?: string
  }>(),
  { count: 11 },
)
const model = defineModel<number | null>({ default: null })
const values = computed(() => (props.count === 11 ? Array.from({ length: 11 }, (_, i) => i) : [1, 2, 3, 4, 5]))
const wideZero = computed(() => props.count === 11 && !!props.zeroLabel)
</script>

<template>
  <div class="mp-scale" :data-count="count" :data-size="size" :data-tone="tone" :data-zero="flag(wideZero)">
    <div class="mp-scale__row" role="radiogroup" :aria-label="label">
      <button
        v-for="value in values"
        :key="value"
        type="button"
        class="mp-scale__btn"
        :data-variant="wideZero && value === 0 ? 'zero' : undefined"
        :aria-pressed="bool(model === value)"
        :data-previous="flag(previous === value)"
        @click="model = model === value ? null : value"
      >
        {{ value }} <span v-if="wideZero && value === 0" class="mp-scale__word">{{ zeroLabel }}</span>
      </button>
    </div>
    <div v-if="wideZero && (legend || previousText)" class="mp-scale__legend">
      <span v-if="legend">{{ legend.join(' · ') }}</span><span v-if="previousText" class="mp-scale__prev">{{ previousText }}</span>
    </div>
    <div v-else-if="legend" class="mp-scale__legend"><span>{{ legend[0] }}</span><span>{{ legend[1] }}</span></div>
    <div v-if="!wideZero || reading" class="mp-scale__reading">
      <template v-if="model === null"><span class="mp-dash">—</span></template>
      <template v-else><span class="mp-num">{{ model }}</span> {{ reading?.(model) }}</template>
      <span v-if="previousText && !wideZero" class="mp-scale__prev">{{ previousText }}</span>
    </div>
  </div>
</template>
