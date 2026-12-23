<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import type { ToolChip } from './types'

/**
 * theme: `.mp-bubble__tools` / `.mp-bubble__tool` and `.mp-bubble__used` (chat.css) - what the coach
 * reads while it answers: one chip per tool call (running with a spinner, ok, error, refused - a
 * tool the model asked for and was not given). With `summary` the chips fold into a `<details>`
 * line ("Korišćeno: 3 alata"), the quiet form once the answer has ended. Put it in an MpBubble's
 * `tools` slot.
 */
defineProps<{
  items: ToolChip[]
  summary?: string
  label?: string
}>()

const ICON = { ok: 'regular-check', error: 'regular-warning-circle', refused: 'regular-prohibit' } as const
</script>

<template>
  <details v-if="summary" class="mp-bubble__used">
    <summary><MpIcon name="regular-wrench" />{{ summary }}<MpIcon name="regular-caret-right" /></summary>
    <div class="mp-bubble__tools" role="list" :aria-label="label">
      <span v-for="item in items" :key="item.key" class="mp-bubble__tool" role="listitem" :data-state="item.state">
        <span v-if="item.state === 'running'" class="mp-spinner" aria-hidden="true" />
        <MpIcon v-else :name="ICON[item.state]" />{{ item.label }}<span v-if="item.meta" class="mp-bubble__tool-ms">{{ item.meta }}</span>
      </span>
    </div>
  </details>
  <div v-else class="mp-bubble__tools" role="list" :aria-label="label">
    <span v-for="item in items" :key="item.key" class="mp-bubble__tool" role="listitem" :data-state="item.state">
      <span v-if="item.state === 'running'" class="mp-spinner" aria-hidden="true" />
      <MpIcon v-else :name="ICON[item.state]" />{{ item.label }}<span v-if="item.meta" class="mp-bubble__tool-ms">{{ item.meta }}</span>
    </span>
  </div>
</template>
