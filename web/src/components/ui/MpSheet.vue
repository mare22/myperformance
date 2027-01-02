<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import MpButton from './MpButton.vue'
import MpIconTile from './MpIconTile.vue'
import MpInfo from './MpInfo.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useToastHost } from './toastHost'
import { useOverlay } from './useOverlay'

/**
 * theme: `.mp-sheet` (overlays.css) - every secondary flow on phone: logging, the "i" explanation, "more options". Bottom sheet on phone, a centred 520 px dialog from 1024 px. `variant`: `info` (holds MpInfoSheet) or `menu` (MpMenuItem rows); `size="full"`.
 * v-model:open. `info` puts the "i" beside the title (its accessible name; emits `info`). Slots: default (the body, scrolls), `footer` (buttons stretch; `footerAlign="end"`
 * keeps them natural, `footerStack` stacks them), `header` (replaces the title row). Toasts shown while
 * it is open stand in it, between the body and the footer (`.mp-sheet__toasts`, toastHost.ts).
 */
const props = defineProps<{
  title: string
  subtitle?: string
  icon?: IconName
  tone?: Tone
  info?: string
  infoOpen?: boolean
  variant?: 'info' | 'menu'
  size?: 'full'
  footerAlign?: 'end'
  footerStack?: boolean
}>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ info: [] }>()
const { t } = useI18n()
const titleId = `sheet-${useId()}`
const panel = ref<HTMLElement | null>(null)
const toastSlot = ref<HTMLElement | null>(null)
const confirm = computed(() => (props as { variant?: string }).variant === 'confirm')
useOverlay(open, panel, () => (open.value = false), () => !confirm.value)
useToastHost(toastSlot)
</script>

<template>
  <Teleport to="body">
    <template v-if="open">
      <div class="mp-scrim" @click="!confirm && (open = false)" />
      <div
        ref="panel"
        class="mp-sheet"
        :role="confirm ? 'alertdialog' : 'dialog'"
        aria-modal="true"
        :aria-labelledby="titleId"
        tabindex="-1"
        :data-variant="variant"
        :data-size="size"
      >
        <div class="mp-sheet__handle" aria-hidden="true" />
        <slot name="header">
          <header class="mp-sheet__header">
            <MpIconTile v-if="icon" :icon="icon" :tone="tone" :size="confirm ? 'lg' : 'sm'" />
            <h3 :id="titleId" class="mp-sheet__title">{{ title }}<span v-if="subtitle" class="mp-sheet__subtitle">{{ subtitle }}</span></h3>
            <MpInfo v-if="info" :label="info" :expanded="infoOpen" @click="emit('info')" />
            <MpButton v-if="!confirm" variant="ghost" icon="regular-x" :label="t('ui.close')" @click="open = false" />
          </header>
        </slot>
        <div class="mp-sheet__body"><slot /></div>
        <div ref="toastSlot" class="mp-sheet__toasts" />
        <footer v-if="$slots.footer" class="mp-sheet__footer" :data-align="footerAlign" :data-stack="footerStack ? '' : undefined"><slot name="footer" /></footer>
      </div>
    </template>
  </Teleport>
</template>
