<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import { useAction } from './useAction'

/**
 * theme: `.mp-medal` (sport.css) - a best effort as a tappable medal (Strava). `tone` gold · silver ·
 * bronze; `isNew` glows and `newText` ("Novo") leads the date line in the tone, as the theme's
 * templates draw it ("NOVO · 10. nov"; the newText alone without a date); `variant="disc"` is
 * the disc only (feed cards: then `label` is its accessible name). MpMedalRow lays several out.
 */
const props = defineProps<{
  tone: 'gold' | 'silver' | 'bronze'
  label: string
  value?: string
  date?: string
  isNew?: boolean
  newText?: string
  size?: 'sm'
  variant?: 'disc'
  to?: RouteLocationRaw
  href?: string
}>()
const action = useAction(props, 'button')
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-medal"
    :href="action.href.value"
    :type="action.isLink.value ? undefined : 'button'"
    :data-tone="tone"
    :data-state="isNew ? 'new' : undefined"
    :data-size="size"
    :data-variant="variant"
    :aria-label="variant === 'disc' ? label : undefined"
    @click="action.navigate"
  >
    <span class="mp-medal__disc"><MpIcon name="fill-medal" /></span>
    <span v-if="variant !== 'disc'" class="mp-medal__text">
      <span class="mp-medal__label">{{ label }}</span>
      <span v-if="value" class="mp-medal__value mp-num">{{ value }}</span>
      <span v-if="isNew && newText && date" class="mp-medal__date"><span class="mp-medal__new">{{ newText }}</span> · {{ date }}</span>
      <span v-else-if="isNew && newText" class="mp-medal__new">{{ newText }}</span>
      <span v-else-if="date" class="mp-medal__date">{{ date }}</span>
    </span>
  </component>
</template>
