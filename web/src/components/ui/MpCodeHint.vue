<script setup lang="ts">
/** theme: `.mp-code__hint` (auth.css) - the line under the code: validity, a link to the recovery code. */
defineProps<{ tone?: 'worse' | 'better' }>()
</script>

<template>
  <div class="mp-code__hint" :data-tone="tone"><slot /></div>
</template>
