<script setup lang="ts">
import type { Tone } from './types'

/**
 * theme: `.mp-card__note` (cards.css) - one sentence inside a card; `tone` colours it; `mono`
 * (base.css `.mp-mono`) when the sentence is the user's own words, verbatim. `lead`: the sentence
 * is a question the card asks, with its buttons under it.
 */
defineProps<{ tone?: Tone; mono?: boolean; lead?: boolean }>()
</script>

<template>
  <p class="mp-card__note" :class="{ 'mp-mono': mono }" :data-tone="tone" :data-variant="lead ? 'lead' : undefined"><slot /></p>
</template>
