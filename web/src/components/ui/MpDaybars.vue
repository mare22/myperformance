<script setup lang="ts">
import { computed } from 'vue'
import { num } from '../../lib/format'
import { flag } from './types'
import type { DayBar, Tone } from './types'

/**
 * theme: `.mp-daybars` (charts.css) - one vertical bar a day on a fixed scale (0 to `max`), plain CSS.
 * A day without a value is a dot, a recorded 0 a thin line, a `pending` day a dashed slot. `sm` is
 * 40 px high with narrow slots (inside a card), `lg` 120 px with slots that share the width, the
 * `numbers` above the bars (its default) and the day labels under them. `muted` is a closed record.
 * It is one image to a screen reader: `label` says in words what the bars show.
 */
const props = withDefaults(
  defineProps<{
    days: DayBar[]
    /** the spoken summary of the whole row */
    label: string
    max?: number
    size?: 'sm' | 'lg'
    /** the value above each bar; default on for `lg`. Over 14 days they show only where they fit */
    numbers?: boolean
    muted?: boolean
    tone?: Tone
  }>(),
  { max: 10, size: 'sm', numbers: undefined },
)
const showNumbers = computed(() => props.numbers ?? props.size === 'lg')
const labelled = computed(() => props.days.some((day) => day.label))

function state(day: DayBar): 'empty' | 'zero' | 'pending' | undefined {
  if (day.value === null) return day.pending ? 'pending' : 'empty'
  return day.value === 0 ? 'zero' : undefined
}
</script>

<template>
  <div
    class="mp-daybars"
    :data-tone="tone"
    :data-size="size"
    :data-numbers="flag(showNumbers)"
    :data-dense="flag(days.length > 14)"
    :data-muted="flag(muted)"
    role="img"
    :aria-label="label"
  >
    <span
      v-for="day in days"
      :key="day.key"
      class="mp-daybars__day"
      :data-state="state(day)"
      :style="{ '--mp-progress': (day.value ?? 0) / max }"
      aria-hidden="true"
    >
      <span class="mp-daybars__track">
        <span v-if="showNumbers && day.value !== null" class="mp-daybars__value">{{ num(day.value) }}</span>
        <span class="mp-daybars__bar" />
      </span>
      <span v-if="labelled" class="mp-daybars__key">{{ day.label }}</span>
    </span>
  </div>
</template>
