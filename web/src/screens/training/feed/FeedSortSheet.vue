<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpCardNote, MpMenuItem, MpSegmented, MpSheet, type IconName } from '../../../components/ui'
import type { ActivitySort } from '../../../api/training/types'
import { SORTS } from './feedQuery'

/**
 * Sorting the feed: one key (the server's `sorts`), and which way. The server sorts and pages;
 * a session without the figure always comes last, whichever way (absent is not small) - the note
 * says so.
 */
defineProps<{ sort: ActivitySort; dir: 'asc' | 'desc' }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ change: [sort: ActivitySort, dir: 'asc' | 'desc'] }>()
const { t } = useI18n()

const ICONS: Record<ActivitySort, IconName> = {
  date: 'regular-calendar-blank',
  distance: 'regular-path',
  time: 'regular-timer',
  pace: 'regular-gauge',
  climb: 'regular-mountains',
  hr: 'regular-heartbeat',
  load: 'regular-fire',
  if: 'regular-trend-up',
  decoupling: 'regular-arrows-down-up',
  span: 'regular-arrows-horizontal',
}
const dirOptions = computed(() => [
  { value: 'desc' as const, label: t('screens.feed.dir.desc') },
  { value: 'asc' as const, label: t('screens.feed.dir.asc') },
])
</script>

<template>
  <MpSheet v-model:open="open" :title="t('screens.feed.sort')" variant="menu">
    <div role="menu" :aria-label="t('screens.feed.sort')">
      <MpMenuItem
        v-for="key in SORTS"
        :key="key"
        :label="t(`screens.feed.sorts.${key}`)"
        :sub="key === 'date' ? t(dir === 'desc' ? 'screens.feed.dir.newest' : 'screens.feed.dir.oldest') : undefined"
        :icon="ICONS[key]"
        :checked="sort === key"
        @click="emit('change', key, dir)"
      />
    </div>
    <MpCardNote>{{ t('screens.feed.missingLast') }}</MpCardNote>
    <template #footer>
      <MpSegmented :model-value="dir" :label="t('screens.feed.dir.label')" :options="dirOptions" block @update:model-value="(d) => d && emit('change', sort, d)" />
    </template>
  </MpSheet>
</template>
