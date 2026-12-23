<script setup lang="ts">
/**
 * theme: `.mp-auth__qr` (auth.css) - the QR code on its white quiet zone. `svg` is markup our own API
 * made (Fortify / BaconQrCode), never user input - that is the only reason v-html is acceptable here.
 */
defineProps<{ svg: string; label: string }>()
</script>

<template>
  <!-- eslint-disable-next-line vue/no-v-html -->
  <div class="mp-auth__qr" role="img" :aria-label="label" v-html="svg" />
</template>
