<script setup lang="ts">
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { Tone } from './types'

/**
 * theme: `.mp-empty` (feedback.css) - a list or screen with nothing yet, or a missing day (say it is
 * missing, not zero). `variant`: `card` (own surface) or `dashed` ("add first" inside a list);
 * `size="sm"` inside a card. Slot `actions` holds the one button.
 */
defineProps<{
  title: string
  text?: string
  icon?: IconName
  tone?: Tone
  variant?: 'card' | 'dashed'
  size?: 'sm'
}>()
</script>

<template>
  <div class="mp-empty" :data-variant="variant" :data-tone="tone" :data-size="size">
    <MpIconTile v-if="icon" :icon="icon" :tone="tone" :size="size === 'sm' ? 'md' : 'xl'" />
    <span class="mp-empty__title">{{ title }}</span>
    <span v-if="text || $slots.default" class="mp-empty__text"><slot>{{ text }}</slot></span>
    <div v-if="$slots.actions" class="mp-empty__actions"><slot name="actions" /></div>
  </div>
</template>
