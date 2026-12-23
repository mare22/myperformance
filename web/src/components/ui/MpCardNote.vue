<script setup lang="ts">
import type { Tone } from './types'

/**
 * theme: `.mp-card__note` (cards.css) - one sentence inside a card; `tone` colours it; `mono`
 * (base.css `.mp-mono`) when the sentence is the user's own words, verbatim.
 */
defineProps<{ tone?: Tone; mono?: boolean }>()
</script>

<template>
  <p class="mp-card__note" :class="{ 'mp-mono': mono }" :data-tone="tone"><slot /></p>
</template>
