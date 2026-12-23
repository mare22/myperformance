<script setup lang="ts">
/** theme: `.mp-auth__key` (auth.css) - a secret key or code typed by hand: mono, selected as a whole. */
defineProps<{ labelledby?: string }>()
</script>

<template>
  <code class="mp-auth__key" :aria-labelledby="labelledby"><slot /></code>
</template>
