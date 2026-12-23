<script setup lang="ts">
import { MpAlert } from '../../components/ui'

/** What a payload says it does not know, in one compact line each (stale data, unreadable keys...). */
defineProps<{ notes: Array<{ key: string; text: string; tone?: 'info' | 'watch' }> }>()
</script>

<template>
  <MpAlert v-for="note in notes" :key="note.key" :tone="note.tone ?? 'info'" variant="compact" :text="note.text" />
</template>
