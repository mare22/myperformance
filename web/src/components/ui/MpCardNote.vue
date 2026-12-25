<script setup lang="ts">
import type { Tone } from './types'

/**
 * theme: `.mp-card__note` (cards.css) - one sentence inside a card; `tone` colours it; `mono`
 * (base.css `.mp-mono`) when the sentence is the user's own words, verbatim. `lead`: the sentence
 * is a question the card asks, with its buttons under it. `words`: what the athlete typed, to be read
 * (a session written as one sentence), with its own line breaks.
 */
defineProps<{ tone?: Tone; mono?: boolean; lead?: boolean; words?: boolean }>()
</script>

<template>
  <p class="mp-card__note" :class="{ 'mp-mono': mono }" :data-tone="tone" :data-variant="lead ? 'lead' : words ? 'words' : undefined"><slot /></p>
</template>
