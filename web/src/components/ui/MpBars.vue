<script setup lang="ts">
import { isMissing } from '../../lib/format'
import type { Tone } from './types'

/**
 * theme: `.mp-bars` (charts.css) - horizontal bar rows: days of the week, sets per muscle, the three
 * macros. Each row: label, `value` 0-1 of the track (null = no fill and a dash), `text` (the number,
 * formatted) + `unit`, optional `goal` tick (0-1), `today`, its own `tone`.
 */
defineProps<{
  rows: Array<{ key: string; label: string; value: number | null; text: string | null; unit?: string; goal?: number; today?: boolean; tone?: Tone }>
  label: string
  tone?: Tone
  size?: 'sm' | 'lg'
  wideLabels?: boolean
}>()
</script>

<template>
  <div class="mp-bars" :data-tone="tone" :data-size="size" :data-labels="wideLabels ? 'wide' : undefined" role="img" :aria-label="label">
    <div
      v-for="row in rows"
      :key="row.key"
      class="mp-bars__row"
      :data-tone="row.tone"
      :data-state="row.value === null ? 'empty' : row.today ? 'today' : undefined"
      :data-goal="row.goal !== undefined ? '' : undefined"
      :style="{ '--mp-progress': row.value ?? 0, ...(row.goal !== undefined ? { '--mp-goal': row.goal } : {}) }"
    >
      <span class="mp-bars__label">{{ row.label }}</span>
      <span class="mp-bars__track"><span class="mp-bars__fill" /></span>
      <span class="mp-bars__value" :class="{ 'mp-num': !isMissing(row.text) }"><span v-if="isMissing(row.text)" class="mp-dash">—</span><template v-else>{{ row.text }}<span v-if="row.unit" class="mp-num__unit">{{ row.unit }}</span></template></span>
    </div>
  </div>
</template>
