<script setup lang="ts">
import type { Tone } from './types'

/**
 * theme: `.mp-legend` (charts.css) - a static key (zone colours in a card footer). Interactive
 * legends for multi-series charts are made by the presets themselves; never a legend for one series
 * (the card title is the legend).
 */
defineProps<{
  items: Array<{ label: string; tone: Tone; shape?: 'dot' | 'line' | 'dash' | 'bar' | 'diamond'; value?: string }>
  size?: 'sm'
  label?: string
}>()
</script>

<template>
  <div class="mp-legend" :data-size="size" role="group" :aria-label="label">
    <span v-for="item in items" :key="item.label" class="mp-legend__item" :data-tone="item.tone" :data-shape="item.shape">
      <span class="mp-legend__dot" /><span class="mp-legend__label">{{ item.label }}</span><span v-if="item.value" class="mp-legend__value mp-num">{{ item.value }}</span>
    </span>
  </div>
</template>
