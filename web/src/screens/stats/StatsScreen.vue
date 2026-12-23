<script setup lang="ts">
import { defineAsyncComponent, type Component } from 'vue'
import type { StatsTab } from '../../router'

/**
 * `/statistika/:tab` - picks the tab's own screen file (each is lazy and self-contained: it renders
 * PageAnalytics with StatsTabs). One file per tab, so the tabs can be built independently.
 */
defineProps<{ tab: StatsTab }>()
const TABS: Record<StatsTab, Component> = {
  trcanje: defineAsyncComponent(() => import('./RunningTab.vue')),
  opterecenje: defineAsyncComponent(() => import('./LoadTab.vue')),
  zone: defineAsyncComponent(() => import('./ZonesTab.vue')),
  efikasnost: defineAsyncComponent(() => import('./EfficiencyTab.vue')),
  ishrana: defineAsyncComponent(() => import('./NutritionTab.vue')),
  snaga: defineAsyncComponent(() => import('./StrengthTab.vue')),
}
</script>

<template>
  <component :is="TABS[tab]" />
</template>
