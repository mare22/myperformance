<script setup lang="ts">
import { MpInfoSheet, MpSheet } from '../../components/ui'

/** The explanation behind an "i" of the first-run setup: what is asked (`term`) and why (`text`). */
defineProps<{ term: string; text: string }>()
const open = defineModel<boolean>('open', { default: false })
</script>

<template>
  <MpSheet v-model:open="open" variant="info" :title="term">
    <MpInfoSheet :term="term" :def="text" />
  </MpSheet>
</template>
