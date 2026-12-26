<script setup lang="ts">
import { useId } from 'vue'

/**
 * theme: `.mp-wizard__command` (wizard.css) - a line to run in a terminal: `label` says where
 * ("In a terminal, run"), the slot is the command, mono and selected as a whole.
 */
defineProps<{ label: string }>()
const id = `cmd-${useId()}`
</script>

<template>
  <div class="mp-wizard__command">
    <span :id="id" class="mp-wizard__command-label">{{ label }}</span>
    <code :aria-labelledby="id"><slot /></code>
  </div>
</template>
