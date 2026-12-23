<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { MpCardGrid, MpPage, MpPageHeader, type Tone } from '../../components/ui'
import PageTopbar from './PageTopbar.vue'

/**
 * Page template "Analytics" (theme tpl-statistika): the top bar (`title`, `back`), the page header
 * from 1024 px (`eyebrow`, `heading`, `window`; slot `header-actions` holds the window presets
 * there), the section tabs (slot `tabs`), the filters (slot `filters`: on phone the window presets
 * sit here, in thumb reach), the averages (slot `kpis`: an MpKpiGrid), the one chart that owns the
 * screen (slot `hero`), then the other cards in an auto-fit grid (default slot).
 */
defineProps<{
  title: string
  back?: RouteLocationRaw
  eyebrow?: string
  eyebrowTone?: Tone
  heading?: string
  window?: string
  /** `min="360"` cells for the card grid */
  wide?: boolean
  /** cards keep their own height instead of stretching to the row's tallest (cards whose height
   *  depends on the data, such as max cards with and without a table) */
  alignStart?: boolean
}>()
</script>

<template>
  <PageTopbar :title="title" :back="back">
    <template v-if="$slots.actions" #actions><slot name="actions" /></template>
  </PageTopbar>
  <MpPage>
    <MpPageHeader v-if="heading" class="hidden lg:flex" :eyebrow="eyebrow" :eyebrow-tone="eyebrowTone" :title="heading" :window="window">
      <template v-if="$slots['header-actions']" #actions><slot name="header-actions" /></template>
    </MpPageHeader>
    <slot name="tabs" />
    <slot name="filters" />
    <slot name="kpis" />
    <slot name="hero" />
    <MpCardGrid v-if="$slots.default" :class="{ 'items-start': alignStart }" :min="wide ? '360' : undefined"><slot /></MpCardGrid>
  </MpPage>
</template>
