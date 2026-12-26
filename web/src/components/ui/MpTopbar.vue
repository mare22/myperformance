<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import MpTopbarButton from './MpTopbarButton.vue'

/**
 * theme: `.mp-topbar` (shell.css) - the 56 px glass bar with the screen's one h1. `back` puts the
 * back arrow in the lead; slot `actions` holds MpTopbarButtons. `variant="greeting"` (Today): the
 * date `eyebrow`, the h1 with the name in slot `title` (wrap the accent part in <em>), the avatar
 * in `actions`. `variant="plain"`: not sticky, no glass (a screen that opens with a hero).
 * `variant="edit"`: a screen being edited: slot `lead` holds a ghost MpButton with a word ("Cancel")
 * and the title stays in the middle of the screen.
 */
defineProps<{
  title?: string
  sub?: string
  back?: RouteLocationRaw
  variant?: 'plain' | 'greeting' | 'edit'
  eyebrow?: string
}>()
const { t } = useI18n()
</script>

<template>
  <header v-if="variant === 'greeting'" class="mp-topbar" data-variant="greeting">
    <div class="mp-topbar__greeting">
      <span v-if="eyebrow" class="mp-eyebrow">{{ eyebrow }}</span>
      <h1 class="mp-topbar__name"><slot name="title">{{ title }}</slot></h1>
    </div>
    <slot name="actions" />
  </header>
  <header v-else class="mp-topbar" :data-variant="variant">
    <div class="mp-topbar__lead">
      <slot name="lead"><MpTopbarButton v-if="back" :to="back" icon="regular-caret-left" :label="t('ui.back')" /></slot>
    </div>
    <h1 class="mp-topbar__title"><slot name="title">{{ title }}</slot><span v-if="sub" class="mp-topbar__sub">{{ sub }}</span></h1>
    <div class="mp-topbar__actions"><slot name="actions" /></div>
  </header>
</template>
