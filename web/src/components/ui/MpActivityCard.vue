<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { isMissing } from '../../lib/format'
import MpBadge from './MpBadge.vue'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import MpZonebar from './MpZonebar.vue'
import type { IconName } from './icons'
import type { RouteShape, Tone } from './types'

/**
 * theme: `.mp-activity` (sport.css) - the feed card: sport tile, title and when, an optional badge,
 * the route shape (`route`; none -> `routeEmpty` text in a dashed placeholder, or `layout="compact"`
 * for no route slot at all), 3-4 KPIs (`kpis`: values already formatted, null = dash; a figure the
 * sport cannot have is left out by the screen - blank, not a dash), the zone bar (`zones` 0-1) and
 * the foot line. `medal` puts a disc medal on the route (a span: the card is already a link).
 */
defineProps<{
  to: RouteLocationRaw
  title: string
  subtitle: string
  icon: IconName
  tone: Tone
  badge?: { text: string; tone?: Tone }
  route?: RouteShape | null
  routeEmpty?: string
  kpis: Array<{ label: string; value: string | null; unit?: string; tone?: Tone }>
  zones?: Array<number | null>
  footStart?: string
  footEnd?: string
  layout?: 'wide' | 'compact'
  medal?: { tone: 'gold' | 'silver' | 'bronze'; label: string }
}>()
</script>

<template>
  <RouterLink v-slot="{ href, navigate }" :to="to" custom>
    <a class="mp-activity mp-card" data-variant="interactive" :data-layout="layout" :href="href" @click="navigate">
      <header class="mp-card__header">
        <MpIconTile :icon="icon" :tone="tone" size="md" />
        <div class="mp-card__heading"><h3 class="mp-card__title">{{ title }}</h3><span class="mp-card__subtitle">{{ subtitle }}</span></div>
        <MpBadge v-if="badge" :tone="badge.tone" size="sm">{{ badge.text }}</MpBadge>
      </header>
      <div v-if="layout !== 'compact'" class="mp-activity__route" :data-state="route ? undefined : 'empty'">
        <svg v-if="route" :viewBox="route.viewBox ?? '0 0 200 120'" preserveAspectRatio="xMidYMid meet" aria-hidden="true">
          <path class="mp-activity__path-shadow" :d="route.d" />
          <path class="mp-activity__path" :d="route.d" />
          <circle v-if="route.start" class="mp-activity__start" :cx="route.start[0]" :cy="route.start[1]" />
          <circle v-if="route.end" class="mp-activity__end" :cx="route.end[0]" :cy="route.end[1]" />
        </svg>
        <template v-else>{{ routeEmpty }}</template>
        <span v-if="medal" class="mp-activity__badge mp-medal" :data-tone="medal.tone" data-variant="disc" data-size="sm" role="img" :aria-label="medal.label">
          <span class="mp-medal__disc"><MpIcon name="fill-medal" /></span>
        </span>
      </div>
      <div class="mp-activity__kpis">
        <span v-for="kpi in kpis" :key="kpi.label" class="mp-activity__kpi" :data-tone="kpi.tone">
          <span class="mp-activity__kpi-label">{{ kpi.label }}</span>
          <span class="mp-activity__kpi-value mp-num"><span v-if="isMissing(kpi.value)" class="mp-dash">—</span><template v-else>{{ kpi.value }}<span v-if="kpi.unit" class="mp-num__unit">{{ kpi.unit }}</span></template></span>
        </span>
      </div>
      <MpZonebar v-if="zones" :zones="zones" size="sm" />
      <div v-if="footStart || footEnd" class="mp-activity__foot"><span>{{ footStart }}</span><span>{{ footEnd }}</span></div>
    </a>
  </RouterLink>
</template>
