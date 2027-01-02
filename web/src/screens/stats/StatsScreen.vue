<script lang="ts">
import { defineAsyncComponent, type Component } from 'vue'
import type { StatsTab } from '../../router/links'

/**
 * Made once, not for each time the screen is opened: a tab whose file has been loaded is drawn
 * at once the next time. A step back to the screen then finds the page at its full height, so the
 * router can put it where it was left.
 */
const TABS: Record<StatsTab, Component> = {
  running: defineAsyncComponent(() => import('./RunningTab.vue')),
  load: defineAsyncComponent(() => import('./LoadTab.vue')),
  zones: defineAsyncComponent(() => import('./ZonesTab.vue')),
  efficiency: defineAsyncComponent(() => import('./EfficiencyTab.vue')),
  strength: defineAsyncComponent(() => import('./StrengthTab.vue')),
  nutrition: defineAsyncComponent(() => import('./NutritionTab.vue')),
}
</script>

<script setup lang="ts">
/**
 * `/stats/:tab` - picks the tab's own screen file (each is lazy and self-contained: it renders
 * PageAnalytics with StatsTabs). One file per tab, so the tabs can be built independently.
 */
defineProps<{ tab: StatsTab }>()
</script>

<template>
  <component :is="TABS[tab]" />
</template>
