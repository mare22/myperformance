<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import type { Tone } from './types'

/**
 * theme: `.mp-page-header` (shell.css) - the title block of a list or analytics screen (not Danas).
 * The top bar holds the h1, so this title is an h2 unless `level` says otherwise. `window` is the
 * period ("14. okt – 12. nov · 28 dana"). Slot `actions`.
 */
defineProps<{
  title: string
  eyebrow?: string
  eyebrowTone?: Tone
  window?: string
  level?: 1 | 2
}>()
</script>

<template>
  <div class="mp-page-header">
    <div class="mp-page-header__text">
      <span v-if="eyebrow" class="mp-eyebrow" :data-tone="eyebrowTone">{{ eyebrow }}</span>
      <component :is="level === 1 ? 'h1' : 'h2'" class="mp-page-header__title">{{ title }}</component>
      <span v-if="window" class="mp-page-header__window"><MpIcon name="regular-calendar-blank" size="sm" />{{ window }}</span>
    </div>
    <div v-if="$slots.actions" class="mp-page-header__actions"><slot name="actions" /></div>
  </div>
</template>
