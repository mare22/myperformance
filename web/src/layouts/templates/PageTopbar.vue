<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { MpTopbar } from '../../components/ui'

/** The top bar every page template starts with (title + optional back, or a `lead` control, + actions slot). */
defineProps<{ title?: string; sub?: string; back?: RouteLocationRaw; variant?: 'plain' }>()
</script>

<template>
  <MpTopbar :title="title" :sub="sub" :back="back" :variant="variant">
    <template v-if="$slots.lead" #lead><slot name="lead" /></template>
    <template v-if="$slots.actions" #actions><slot name="actions" /></template>
  </MpTopbar>
</template>
