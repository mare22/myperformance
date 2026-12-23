<script setup lang="ts">
import { isMissing } from '../../lib/format'
import type { Tone } from './types'

/**
 * theme: `.mp-chart__averages` (charts.css) - the averages row above a chart ("Prosek 28 dana
 * 5:12 /km"); every label names its baseline. Values already formatted; null = the dash. Put it in
 * MpChart's `head` slot.
 */
defineProps<{ items: Array<{ label: string; value: string | null; unit?: string; tone?: Tone }> }>()
</script>

<template>
  <div class="mp-chart__averages">
    <span v-for="item in items" :key="item.label" class="mp-chart__avg" :data-tone="item.tone">
      <span class="mp-chart__avg-label">{{ item.label }}</span>
      <span class="mp-chart__avg-value mp-num"><span v-if="isMissing(item.value)" class="mp-dash">—</span><template v-else>{{ item.value }}<span v-if="item.unit" class="mp-num__unit">{{ item.unit }}</span></template></span>
    </span>
  </div>
</template>
