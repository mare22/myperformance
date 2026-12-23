<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useThreadsQuery } from '../../api/ai'
import { MpBadge, MpButton, MpEmpty, MpList, MpRow, MpSkeletonRow } from '../../components/ui'
import { useCoachWords } from './coach'

/**
 * The coach's conversations, newest activity first: the side column on desktop, the drawer on a
 * phone. One row per thread (its title, when it last moved, a plan change waiting for a decision,
 * an answer being written), the current one selected; "Arhivirani" switches to the archived ones.
 * Emits `pick` when a row is followed (the drawer closes).
 */
const props = defineProps<{ current: number | null; today: string }>()
const emit = defineEmits<{ pick: [] }>()
const { t } = useI18n()
const words = useCoachWords()
const archived = ref(false)
const query = useThreadsQuery(archived)
const threads = computed(() => query.data.value?.threads ?? [])

function sub(at: string | null): string | undefined {
  return words.when(at, props.today)
}
</script>

<template>
  <div class="flex flex-col gap-3 min-w-0">
    <MpButton v-if="!archived" variant="secondary" icon="regular-note-pencil" block :to="{ name: 'coach' }" @click="emit('pick')">{{ t('coach.newThread') }}</MpButton>
    <MpList :title="archived ? t('coach.archived') : t('coach.threads')" variant="plain">
      <template v-if="query.isPending.value">
        <MpSkeletonRow />
        <MpSkeletonRow />
      </template>
      <MpEmpty v-else-if="query.isError.value" size="sm" icon="duotone-wifi-slash" tone="coach" :title="t('coach.threadsFailed')">
        <template #actions><MpButton variant="ghost" size="sm" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('coach.retry') }}</MpButton></template>
      </MpEmpty>
      <MpEmpty v-else-if="!threads.length" size="sm" icon="duotone-chats" tone="coach" :title="archived ? t('coach.noArchived') : t('coach.noThreads')" />
      <MpRow
        v-for="th in threads"
        :key="th.id"
        :title="th.title ?? t('coach.untitled')"
        :sub="th.active_run_id ? t('coach.answering') : sub(th.last_message_at ?? th.created_at)"
        size="sm"
        :selected="th.id === current"
        :to="{ name: 'coach-thread', params: { id: String(th.id) } }"
        @click="emit('pick')"
      >
        <template v-if="th.pending_proposals" #trailing>
          <MpBadge tone="coach" size="sm">{{ t('coach.pendingShort', { n: th.pending_proposals }, th.pending_proposals) }}</MpBadge>
        </template>
      </MpRow>
    </MpList>
    <MpButton variant="ghost" size="sm" :icon="archived ? 'regular-caret-left' : 'regular-archive'" @click="archived = !archived">{{ archived ? t('coach.backToThreads') : t('coach.showArchived') }}</MpButton>
  </div>
</template>
