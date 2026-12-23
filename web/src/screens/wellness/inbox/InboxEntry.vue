<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useInboxQuery } from '../../../api/wellness'
import { MpAlert, MpButton } from '../../../components/ui'
import { openInbox, queuedKeys, waiting } from '../../../lib/inbox'
import { useOutbox } from '../../../lib/useOutbox'

/**
 * "Za upis: N" on Danas (theme tpl-danas: a compact alert with one button): how many things wait
 * for the athlete, in a few words (a rating, the gym's exercises, the morning), and the tap that
 * opens the sheet. Nothing waiting: nothing drawn. What this device already closed while offline
 * does not count (the outbox holds its mark).
 */
const { t } = useI18n()
const box = useOutbox()
const inbox = useInboxQuery()
const items = computed(() => {
  void box.pending.value // the outbox's entries are not reactive; its count is
  return inbox.data.value ? waiting(inbox.data.value, queuedKeys(box.entries())) : []
})
const what = computed(() => {
  const kinds = new Set(items.value.flatMap((i) => i.needs))
  return (['checkin', 'rpe', 'strength'] as const).filter((k) => kinds.has(k)).map((k) => t(`wellness.inbox.needs.${k}`)).join(', ')
})
</script>

<template>
  <MpAlert v-if="items.length" tone="info" variant="compact" icon="regular-note-pencil">
    {{ t('wellness.inbox.entry', { n: items.length, what }, items.length) }}
    <template #end>
      <MpButton variant="ghost" size="sm" @click="openInbox()">{{ t('wellness.inbox.entryAction') }}</MpButton>
    </template>
  </MpAlert>
</template>
