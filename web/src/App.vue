<script setup lang="ts">
import { computed } from 'vue'
import { RouterView, useRoute } from 'vue-router'
import AppLayout from './layouts/AppLayout.vue'

/**
 * Signed-in screens live in the app frame (AppLayout: sidebar, tab bar); the sign-in steps
 * (route meta layout 'bare') draw their own MpAuth screen. Nothing renders before the first
 * navigation has resolved (the guard waits for the session).
 */
const route = useRoute()
const bare = computed(() => route.meta.layout === 'bare')
const ready = computed(() => route.matched.length > 0)
</script>

<template>
  <template v-if="ready">
    <RouterView v-if="bare" />
    <AppLayout v-else />
  </template>
</template>
