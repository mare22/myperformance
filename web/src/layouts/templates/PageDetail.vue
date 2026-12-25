<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { MpPage } from '../../components/ui'
import PageTopbar from './PageTopbar.vue'

/**
 * Page template "Detail" (theme tpl-aktivnost): a top bar with the back arrow, title and when
 * (`title`, `sub`, `back` or a control of the screen's own in slot `lead`, slot `actions`), the
 * hero (slot `hero`: the MpMap route), the headline numbers (slot `headline`: an MpKpiGrid), then
 * two equal columns from 1024 px: default slot (splits, laps, pace) and `aside` (zones, medals,
 * RPE). Phone: one column in that order.
 */
defineProps<{ title: string; sub?: string; back?: RouteLocationRaw }>()
</script>

<template>
  <PageTopbar :title="title" :sub="sub" :back="back">
    <template v-if="$slots.lead" #lead><slot name="lead" /></template>
    <template v-if="$slots.actions" #actions><slot name="actions" /></template>
  </PageTopbar>
  <MpPage>
    <slot name="hero" />
    <slot name="headline" />
    <div class="grid gap-3 lg:gap-4 lg:grid-cols-2 items-start">
      <div class="flex flex-col gap-3 lg:gap-4 min-w-0"><slot /></div>
      <div v-if="$slots.aside" class="flex flex-col gap-3 lg:gap-4 min-w-0"><slot name="aside" /></div>
    </div>
  </MpPage>
</template>
