<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { toApiError } from '../../../api/errors'
import { useJournalEntryQuery, type JournalFollowup } from '../../../api/wellness'
import { MpButton, MpEmpty, MpPage, MpSkeleton, MpTopbarButton } from '../../../components/ui'
import { PageTopbar } from '../../../layouts/templates'
import { formLink, formSteps, useLeave } from './leave'
import LogForm from './LogForm.vue'
import { bodyIcon, bodyTone, useBodyWords } from './words'

/**
 * A row of a record as a full page (/telo/:id/zapis): a new one (`?date=` starts it on that day),
 * the edit of one (`?log=<row id>`), or "Vratilo se" (`?reopen=1`, also what a closed record gets
 * when asked for a new row). The page reads the record with its thread and hands it to the form,
 * which is made anew for each record and row. A note has no rows: its page is its own form.
 */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const words = useBodyWords()
const entryId = computed(() => Number(props.id))
const leave = useLeave(() => ({ name: 'body-entry', params: { id: props.id } }))
const query = useJournalEntryQuery(entryId)
const detail = computed(() => (query.data.value && query.data.value.entry.id === entryId.value ? query.data.value : null))
const notFound = computed(() => query.isError.value && toApiError(query.error.value).status === 404)

const rowId = computed(() => (typeof route.query.log === 'string' && /^\d+$/.test(route.query.log) ? Number(route.query.log) : null))
const day = computed(() => (typeof route.query.date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(route.query.date) ? route.query.date : null))
/**
 * What the form was opened with, fixed while it is on screen: the answer that follows a save (the
 * row gone, the record open again) must not put another form under the athlete's hands.
 */
const formKey = computed(() => `${props.id}:${rowId.value ?? 'new'}`)
const frozen = ref<{ key: string; row: JournalFollowup | null; reopen: boolean } | null>(null)
watch(
  [formKey, detail],
  ([key, d]) => {
    if (frozen.value?.key === key) return
    frozen.value = null
    if (!d) return
    const row = rowId.value === null ? null : d.thread.find((r) => r.id === rowId.value) ?? null
    if (rowId.value !== null && !row) return
    frozen.value = { key, row, reopen: rowId.value === null && (route.query.reopen === '1' || d.entry.resolved) }
  },
  { immediate: true },
)
/** the record is gone, or the row asked for is */
const missing = computed(() => !frozen.value && (notFound.value || (!!detail.value && rowId.value !== null)))

// a note has no thread: its own form is the place
watch(
  () => detail.value?.entry.type,
  (type) => {
    if (type === 'note') void router.replace(formLink({ name: 'body-entry-edit', params: { id: props.id } }, formSteps()))
  },
  { immediate: true },
)

const tracked = computed(() => detail.value?.entry.type === 'injury' || detail.value?.entry.type === 'illness')
const title = computed(() => (detail.value ? words.title(detail.value.entry) : t('wellness.body.title')))
const sub = computed(() => {
  const f = frozen.value
  if (!f) return undefined
  if (f.row?.kind === 'closed') return t('wellness.body.entry.closedOn')
  if (f.row?.kind === 'reopened' || f.reopen) return t('wellness.body.log.reopen')
  return undefined
})
const form = ref<InstanceType<typeof LogForm> | null>(null)
</script>

<template>
  <PageTopbar :title="title" :sub="sub">
    <template #lead><MpTopbarButton icon="regular-caret-left" :label="t('ui.back')" @click="leave.back()" /></template>
    <template v-if="frozen && detail && tracked" #actions>
      <MpButton variant="ghost" tone="accent" size="sm" :loading="form?.saving" @click="form?.save()">{{ t('wellness.save') }}</MpButton>
    </template>
  </PageTopbar>
  <MpPage class="min-h-[calc(100dvh-56px)]">
    <div class="flex flex-col gap-4 w-full max-w-[640px] mx-auto">
      <MpEmpty v-if="missing || (detail && detail.entry.type === 'weight')" variant="card" :tone="bodyTone('injury')" :icon="bodyIcon('injury')" :title="t('wellness.body.entry.notFound')">
        <template #actions><MpButton variant="secondary" :to="{ name: 'body' }">{{ t('wellness.body.entry.toBody') }}</MpButton></template>
      </MpEmpty>
      <LogForm v-else-if="frozen && detail && tracked" ref="form" :key="frozen.key" :detail="detail" :row="frozen.row" :reopen="frozen.reopen" :day="day" />
      <template v-else-if="query.isPending.value || detail">
        <MpSkeleton shape="card" />
        <MpSkeleton shape="card" />
      </template>
      <MpEmpty v-else variant="card" :tone="bodyTone('injury')" icon="duotone-wifi-slash" :title="t('wellness.error')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
    </div>
  </MpPage>
</template>
