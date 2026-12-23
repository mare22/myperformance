<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import MpButton from './MpButton.vue'
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'

/**
 * theme: `.mp-toast` (feedback.css) - one confirmation. One action (`actionLabel`, emits `action`)
 * or a close button (`closable`, emits `close`). `progress` 0-1 draws the auto-dismiss bar.
 * Usually not used directly: call `toast()` from lib/toast.ts and MpToastStack draws it.
 */
const props = defineProps<{
  title: string
  text?: string
  tone?: 'ok' | 'info' | 'watch' | 'danger' | 'coach'
  icon?: IconName
  actionLabel?: string
  closable?: boolean
  progress?: number
}>()
const emit = defineEmits<{ action: []; close: [] }>()
const { t } = useI18n()

const ICON: Record<string, IconName> = {
  ok: 'duotone-check-circle',
  info: 'duotone-cloud-arrow-down',
  watch: 'duotone-wifi-slash',
  danger: 'duotone-trash',
  coach: 'duotone-chat-circle-dots',
}
const tileIcon = computed<IconName>(() => props.icon ?? ICON[props.tone ?? 'ok'] ?? 'duotone-check-circle')
</script>

<template>
  <div class="mp-toast" :data-tone="tone" :style="progress !== undefined ? { '--mp-progress': progress } : undefined">
    <MpIconTile :icon="tileIcon" :tone="tone" size="sm" />
    <div class="mp-toast__main">
      <span class="mp-toast__title">{{ title }}</span>
      <span v-if="text || $slots.default" class="mp-toast__text"><slot>{{ text }}</slot></span>
    </div>
    <MpButton v-if="actionLabel" variant="ghost" size="sm" @click="emit('action')">{{ actionLabel }}</MpButton>
    <MpButton v-else-if="closable" class="mp-toast__close" variant="ghost" size="sm" icon="regular-x" :label="t('ui.close')" @click="emit('close')" />
    <span v-if="progress !== undefined" class="mp-toast__progress" />
  </div>
</template>
