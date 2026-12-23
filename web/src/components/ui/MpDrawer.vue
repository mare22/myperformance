<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import MpButton from './MpButton.vue'
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useOverlay } from './useOverlay'

/**
 * theme: `.mp-drawer` (overlays.css) - account menu, filters on desktop; fixed right (`side="start"` left), 360 px (`size="lg"` 480). The body holds what the slot gives it.
 * v-model:open. Slots: default (the body, scrolls), `footer` (buttons stretch; `footerAlign="end"`
 * keeps them natural, `footerStack` stacks them), `header` (replaces the title row).
 */
const props = defineProps<{
  title: string
  subtitle?: string
  icon?: IconName
  tone?: Tone
  side?: 'start'
  size?: 'lg'
  footerAlign?: 'end'
  footerStack?: boolean
}>()
const open = defineModel<boolean>('open', { default: false })
const { t } = useI18n()
const titleId = `drawer-${useId()}`
const panel = ref<HTMLElement | null>(null)
const confirm = computed(() => (props as { variant?: string }).variant === 'confirm')
useOverlay(open, panel, () => (open.value = false), () => !confirm.value)
</script>

<template>
  <Teleport to="body">
    <template v-if="open">
      <div class="mp-scrim" @click="!confirm && (open = false)" />
      <div
        ref="panel"
        class="mp-drawer"
        :role="confirm ? 'alertdialog' : 'dialog'"
        aria-modal="true"
        :aria-labelledby="titleId"
        tabindex="-1"
        :data-side="side"
        :data-size="size"
      >
        <slot name="header">
          <header class="mp-drawer__header">
            <MpIconTile v-if="icon" :icon="icon" :tone="tone" :size="confirm ? 'lg' : 'sm'" />
            <h3 :id="titleId" class="mp-drawer__title">{{ title }}<span v-if="subtitle" class="mp-drawer__subtitle">{{ subtitle }}</span></h3>
            <MpButton v-if="!confirm" variant="ghost" icon="regular-x" :label="t('ui.close')" @click="open = false" />
          </header>
        </slot>
        <div class="mp-drawer__body"><slot /></div>
        <footer v-if="$slots.footer" class="mp-drawer__footer" :data-align="footerAlign" :data-stack="footerStack ? '' : undefined"><slot name="footer" /></footer>
      </div>
    </template>
  </Teleport>
</template>
