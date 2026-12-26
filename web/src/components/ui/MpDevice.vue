<script setup lang="ts">
import MpIconTile from './MpIconTile.vue'

/**
 * theme: `.mp-device` (auth.css) - a signed-in device: icon (`kind`), name, place and time, the
 * "this device" badge (`current` + `badge`), or an action in the slot (a ghost sm "Sign out").
 */
defineProps<{
  name: string
  sub?: string
  kind?: 'mobile' | 'laptop' | 'tablet' | 'other'
  current?: boolean
  stale?: boolean
  badge?: string
}>()
const ICON = { mobile: 'duotone-device-mobile', laptop: 'duotone-laptop', tablet: 'duotone-device-tablet', other: 'duotone-devices' } as const
</script>

<template>
  <div class="mp-device" :data-state="current ? 'current' : stale ? 'stale' : undefined">
    <MpIconTile :icon="ICON[kind ?? 'other']" tone="neutral" size="md" />
    <span class="mp-device__main"><span class="mp-device__name">{{ name }}</span><span v-if="sub" class="mp-device__sub">{{ sub }}</span></span>
    <span v-if="current && badge" class="mp-device__badge">{{ badge }}</span>
    <slot />
  </div>
</template>
