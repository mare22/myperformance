<script setup lang="ts">
/** theme: `.mp-auth__codes` (auth.css) - the recovery codes, shown once: a well of mono codes. */
defineProps<{ codes: string[]; label: string }>()
</script>

<template>
  <ul class="mp-auth__codes" :aria-label="label">
    <li v-for="code in codes" :key="code">{{ code }}</li>
  </ul>
</template>
