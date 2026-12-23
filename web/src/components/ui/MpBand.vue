<script setup lang="ts">
import type { Tone } from './types'

/**
 * theme: `.mp-band` (charts.css) - a value against its normal range: HRV, resting HR, sleep, weight.
 * `low`/`high` light the range and `value` places the marker (all 0-1 along the track between the
 * `start` and `end` labels); `note` says where the value is in words ("2 iznad tvog opsega"), never
 * a colour change. `value` null = no marker, the note in the disabled tier.
 */
defineProps<{
  low: number
  high: number
  value: number | null
  start: string
  end: string
  note?: string
  label: string
  tone?: Tone
  size?: 'sm' | 'lg'
}>()
</script>

<template>
  <div
    class="mp-band"
    :data-tone="tone"
    :data-size="size"
    :data-state="value === null ? 'empty' : undefined"
    :style="{ '--mp-band-lo': low, '--mp-band-hi': high, '--mp-progress': value ?? 0 }"
    role="img"
    :aria-label="label"
  >
    <span class="mp-band__track"><span class="mp-band__range" /><span v-if="value !== null" class="mp-band__marker" /></span>
    <span class="mp-band__scale"><span>{{ start }}</span><span v-if="note && size !== 'sm'" class="mp-band__note">{{ note }}</span><span>{{ end }}</span></span>
  </div>
</template>
