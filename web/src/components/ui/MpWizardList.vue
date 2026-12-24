<script setup lang="ts">
import MpProgress from './MpProgress.vue'
import MpRow from './MpRow.vue'
import MpStatus from './MpStatus.vue'
import type { IconName } from './icons'
import type { Tone } from './types'

/**
 * theme: `.mp-wizard__list` (wizard.css) - a wizard's steps as rows in a card: an icon tile and
 * the step's name; after the run also what became of it (`status`: a word and its tone, grey
 * without one), a line under the name (`sub`) and, for a step still under way, a thin bar
 * (`progress` 0-1; null = known to be running, share unknown).
 */
defineProps<{
  items: Array<{
    key: string
    title: string
    icon: IconName
    tone?: Tone
    sub?: string
    status?: { label: string; tone?: 'ok' | 'watch' | 'info' }
    progress?: number | null
  }>
}>()
</script>

<template>
  <ul class="mp-wizard__list">
    <li v-for="item in items" :key="item.key">
      <MpRow :title="item.title" :sub="item.sub" :icon="item.icon" :tone="item.tone">
        <template v-if="item.status" #trailing><MpStatus :tone="item.status.tone" size="sm">{{ item.status.label }}</MpStatus></template>
      </MpRow>
      <MpProgress v-if="item.progress !== undefined" variant="bare" size="sm" :tone="item.status?.tone" :value="item.progress" :indeterminate="item.progress === null" />
    </li>
  </ul>
</template>
