<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'
import type { Tone } from './types'

/** theme: `.mp-badge` (chips.css) - sport, zone, PB, source, "Today". Not interactive. */
defineProps<{
  tone?: Tone
  variant?: 'solid' | 'outline' | 'eyebrow'
  size?: 'sm' | 'md' | 'lg'
  icon?: IconName
}>()
</script>

<template>
  <span class="mp-badge" :data-tone="tone" :data-variant="variant" :data-size="size"><MpIcon v-if="icon" :name="icon" /><slot /></span>
</template>
