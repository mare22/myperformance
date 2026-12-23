<script setup lang="ts">
import { MpCard, MpCardNote, MpSheet } from '../../components/ui'

/**
 * The plan's own prose behind a tap: a week's notes, or the plan's sections (goal, what it gives
 * up, notes). Prose stays prose - conditionals included - and is never parsed into numbers here.
 */
defineProps<{ title: string; subtitle?: string; parts: Array<{ key: string; title: string | null; text: string }> }>()
const open = defineModel<boolean>('open', { default: false })
/** one note per line: the prose keeps its own line breaks without a style of its own */
const lines = (text: string) => text.split('\n').map((l) => l.trim()).filter(Boolean)
</script>

<template>
  <MpSheet v-model:open="open" :title="title" :subtitle="subtitle" icon="duotone-notebook" tone="fitness">
    <div class="flex flex-col gap-3">
      <MpCard v-for="p in parts" :key="p.key" :title="p.title ?? undefined" size="sm" variant="inset">
        <div class="flex flex-col gap-2">
          <MpCardNote v-for="(line, i) in lines(p.text)" :key="i">{{ line }}</MpCardNote>
        </div>
      </MpCard>
    </div>
  </MpSheet>
</template>
