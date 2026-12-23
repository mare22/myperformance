<script setup lang="ts">
import { MpPage } from '../../components/ui'

/**
 * Page template "Dashboard" (theme tpl-danas): the greeting top bar (slot `topbar`: an MpTopbar
 * variant="greeting"), the hero (slot `hero`: MpReadiness), then two columns from 1024 px - the
 * day (default slot: today's session in the week, the doorways) and the side (slot `aside`:
 * recovery, quick log). On phone they stack in that order. Screens fill the slots; the template
 * owns the layout, the components own the look.
 */
</script>

<template>
  <slot name="topbar" />
  <MpPage>
    <slot name="hero" />
    <div class="grid gap-3 lg:gap-4 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] items-start">
      <div class="flex flex-col gap-3 lg:gap-4 min-w-0"><slot /></div>
      <div v-if="$slots.aside" class="flex flex-col gap-3 lg:gap-4 min-w-0"><slot name="aside" /></div>
    </div>
  </MpPage>
</template>
