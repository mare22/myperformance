<script setup lang="ts">
/** theme: `.mp-loading` (feedback.css) - a centred spinner with a word ("Učitavam treninge…"). */
defineProps<{ text: string }>()
</script>

<template>
  <div class="mp-loading" role="status"><span class="mp-spinner" aria-hidden="true" />{{ text }}</div>
</template>
