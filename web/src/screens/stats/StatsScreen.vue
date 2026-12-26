<script setup lang="ts">
import { defineAsyncComponent, type Component } from 'vue'
import type { StatsTab } from '../../router/links'

/**
 * `/stats/:tab` - picks the tab's own screen file (each is lazy and self-contained: it renders
 * PageAnalytics with StatsTabs). One file per tab, so the tabs can be built independently.
 */
defineProps<{ tab: StatsTab }>()
const TABS: Record<StatsTab, Component> = {
  running: defineAsyncComponent(() => import('./RunningTab.vue')),
  load: defineAsyncComponent(() => import('./LoadTab.vue')),
  zones: defineAsyncComponent(() => import('./ZonesTab.vue')),
  efficiency: defineAsyncComponent(() => import('./EfficiencyTab.vue')),
  strength: defineAsyncComponent(() => import('./StrengthTab.vue')),
  nutrition: defineAsyncComponent(() => import('./NutritionTab.vue')),
}
</script>

<template>
  <component :is="TABS[tab]" />
</template>
