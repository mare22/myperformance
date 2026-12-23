<script setup lang="ts">
import { computed } from 'vue'
import MpIcon from './MpIcon.vue'
import type { IconName } from './icons'

/**
 * theme: `.mp-alert` (feedback.css) - a caveat the payload sent (`freshness`, `basis`, `caveats`) or
 * a system state; never a verdict on a number. `danger` only for irreversible actions.
 * Slots: default (text), `actions` (buttons under the text), `end` (one button on the right).
 */
const props = defineProps<{
  tone?: 'info' | 'watch' | 'ok' | 'danger' | 'coach'
  variant?: 'plain' | 'bar' | 'compact'
  title?: string
  text?: string
  icon?: IconName
}>()
const ICON: Record<string, IconName> = {
  info: 'fill-info',
  watch: 'fill-warning-circle',
  ok: 'fill-check-circle',
  danger: 'fill-warning',
  coach: 'fill-chat-circle',
}
const glyph = computed<IconName>(() => props.icon ?? ICON[props.tone ?? 'info'] ?? 'fill-info')
</script>

<template>
  <div class="mp-alert" :data-tone="tone" :data-variant="variant" :role="tone === 'danger' ? 'alert' : 'status'">
    <MpIcon :name="glyph" />
    <div class="mp-alert__main">
      <span v-if="title" class="mp-alert__title">{{ title }}</span>
      <span v-if="text || $slots.default" class="mp-alert__text"><slot>{{ text }}</slot></span>
      <div v-if="$slots.actions" class="mp-alert__actions"><slot name="actions" /></div>
    </div>
    <slot name="end" />
  </div>
</template>
