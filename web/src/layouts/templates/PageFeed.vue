<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { MpPage, MpPageHeader, type Tone } from '../../components/ui'
import PageTopbar from './PageTopbar.vue'

/**
 * Page template "List / Feed" (theme tpl-trening): the top bar (`title`, slot `actions`: search,
 * filters; slot `lead` in place of `back`: a week's ‹), the page header from 1024 px (`eyebrow`, `heading`, `window`, slot `header-actions`),
 * the sticky filter row (slot `filters`: an MpSubbar), then the list (default slot: MpActivityCards
 * or an MpList) beside a summary column from 1024 px (slot `aside`).
 */
defineProps<{
  title: string
  /** the top bar's second line (a week: "9.–15. nov") */
  sub?: string
  back?: RouteLocationRaw
  eyebrow?: string
  eyebrowTone?: Tone
  heading?: string
  window?: string
}>()
</script>

<template>
  <PageTopbar :title="title" :sub="sub" :back="back">
    <template v-if="$slots.lead" #lead><slot name="lead" /></template>
    <template v-if="$slots.actions" #actions><slot name="actions" /></template>
  </PageTopbar>
  <MpPage>
    <MpPageHeader v-if="heading" class="hidden lg:flex" :eyebrow="eyebrow" :eyebrow-tone="eyebrowTone" :title="heading" :window="window">
      <template v-if="$slots['header-actions']" #actions><slot name="header-actions" /></template>
    </MpPageHeader>
    <slot name="filters" />
    <div class="grid gap-3 lg:gap-4 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)] items-start">
      <div class="flex flex-col gap-3 min-w-0"><slot /></div>
      <div v-if="$slots.aside" class="flex flex-col gap-3 lg:gap-4 min-w-0"><slot name="aside" /></div>
    </div>
  </MpPage>
</template>
