<script setup lang="ts">
import MpIcon from './MpIcon.vue'

/**
 * theme: `.mp-disclosure` (cards.css) - "More options": one line of a card that unfolds the fields few
 * people change, in place, so they are saved with the rest of the card. A native `<details>`
 * (keyboard and screen reader for free); v-model:open follows it and can open it from outside,
 * for a field inside that has an error to show.
 */
defineProps<{ label: string }>()
const open = defineModel<boolean>('open', { default: false })

function toggled(event: Event): void {
  open.value = (event.currentTarget as HTMLDetailsElement).open
}
</script>

<template>
  <details class="mp-disclosure" :open="open" @toggle="toggled">
    <summary class="mp-disclosure__summary">{{ label }}<MpIcon name="regular-caret-down" /></summary>
    <div class="mp-disclosure__body"><slot /></div>
  </details>
</template>
