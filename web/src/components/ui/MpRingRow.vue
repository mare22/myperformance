<script setup lang="ts">
/** theme: `.mp-ring-row` + `.mp-ring-row__text` (sport.css) - a ring with text beside it (slot `text`). */
</script>

<template>
  <div class="mp-ring-row"><slot /><div class="mp-ring-row__text"><slot name="text" /></div></div>
</template>
