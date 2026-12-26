<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import { toApiError } from '../../../api/errors'
import { addJournalEntry, useDeleteJournalEntryMutation, useJournalEntryQuery, type JournalFollowup, type NewJournalEntry } from '../../../api/wellness'
import { MpButton, MpCard, MpCardNote, MpDaybars, MpEmpty, MpList, MpMenuItem, MpModal, MpPageHeader, MpSection, MpSheet, MpSkeleton, MpThread, MpThreadRow, MpTopbarButton } from '../../../components/ui'
import { PageDetail } from '../../../layouts/templates'
import { seriesBars, stretchStart, threadItems, type ThreadItem } from '../../../lib/body'
import { dateLong, dateWeekday, dayOfMonth, num } from '../../../lib/format'
import { newClientId } from '../../../lib/outbox'
import { toast } from '../../../lib/toast'
import { beforeBodyEntry } from '../../../router/previous'
import CloseSheet from './CloseSheet.vue'
import { cameFromApp, formLink } from './leave'
import { readRefusal } from './refusal'
import { bodyIcon, bodyTone, useBodyWords } from './words'

/**
 * An injury's or an illness's own page (/body/:id, GET /wellness/journal/{entry}): whether it is
 * still going on and which day it is on (or how long it lasted), the worst rating of each of the
 * last 28 days as bars (a dot for a day without a rating: unknown, never zero; no chart at all
 * while nothing was ever rated), and "Thread": every row newest first, with the days nobody wrote
 * about standing between them as what they are. The day count is the API's, of the stretch the
 * record is in (since it last came back), so the dates beside it are that stretch's too; the
 * thread below still shows the whole life. An open record offers a new row and "It is over" (the
 * closing sheet); a closed one "It came back", which continues the same thread. A row opens its own
 * form. The menu edits the record's own fields or deletes it: with rows under it that asks first,
 * because the thread goes with it and cannot be put back; without rows the toast can undo it.
 * The back arrow returns to the screen the page was opened from (the Body page, the closed
 * records, an activity), otherwise to the Body page.
 */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const words = useBodyWords()
const entryId = computed(() => Number(props.id))
/**
 * Where the page was opened from, when that is the Body page (as it was left: its filter is in
 * its URL), the closed list or an activity (its day block); the plain Body page otherwise.
 */
const back = computed<RouteLocationRaw>(() => {
  // read again for each record this page shows
  void route.fullPath
  const prev = typeof window !== 'undefined' ? (window.history.state?.back as string | null | undefined) : null
  return prev && beforeBodyEntry(prev) ? prev : { name: 'body' }
})
const query = useJournalEntryQuery(entryId)
const detail = computed(() => (query.data.value && query.data.value.entry.id === entryId.value ? query.data.value : null))
const entry = computed(() => detail.value?.entry ?? null)
const notFound = computed(() => (!detail.value && query.isError.value && toApiError(query.error.value).status === 404) || entry.value?.type === 'weight')

// a note has no page of its own: its form is the place
watch(
  () => entry.value?.type,
  (type) => {
    if (type === 'note') void router.replace({ name: 'body-entry-edit', params: { id: props.id } })
  },
  { immediate: true },
)
const tracked = computed(() => entry.value?.type === 'injury' || entry.value?.type === 'illness')

const title = computed(() => (entry.value ? words.title(entry.value) : t('wellness.body.title')))
const eyebrow = computed(() => {
  const e = entry.value
  if (!e) return undefined
  return [words.type(e.type), e.side ? t(`wellness.body.record.sides.${e.side}`) : null].filter(Boolean).join(' · ')
})
const status = computed(() => {
  const e = entry.value
  if (!e) return ''
  if (!e.resolved) return e.day !== null ? t('wellness.body.entry.ongoing', { day: t('wellness.body.record.day', { n: num(e.day) }) }) : t('wellness.body.open')
  return e.day !== null ? t('wellness.body.entry.overLasted', { lasted: t('wellness.body.record.lasted', { n: num(e.day) }, e.day) }) : t('wellness.body.entry.over')
})
/** a day of this year with its weekday, a day of another year with the year */
const day = (iso: string) => (detail.value && iso.slice(0, 4) === detail.value.today.slice(0, 4) ? dateWeekday(iso) : dateLong(iso))
/** the dates of the stretch the day count is about: since it last came back, or since it began */
const period = computed(() => {
  const e = entry.value
  if (!e || !detail.value) return undefined
  const from = day(stretchStart(e, detail.value.today))
  if (!e.resolved) return t('wellness.body.record.since', { date: from })
  return `${from} – ${e.resolved_on ? day(e.resolved_on) : t('wellness.body.closed.noDate')}`
})
/** it was over once and came back: the rows are of its whole life, the day count of the last stretch only */
const cameBack = computed(() => !!detail.value && detail.value.thread.some((r) => r.kind === 'reopened'))
/** the row that closed it, while it is closed: what the athlete wrote then is said under the heading */
const closing = computed(() => (entry.value?.resolved ? detail.value?.thread.find((r) => r.kind === 'closed') ?? null : null))
const closingNote = computed(() => closing.value?.note ?? null)

/** a record nobody rated has no chart: a row of dots would say nothing */
const rated = computed(() => !!detail.value && detail.value.series.some((d) => d.rating !== null))
const bars = computed(() => (detail.value ? seriesBars(detail.value.series, { today: entry.value?.resolved ? null : detail.value.today, label: dayOfMonth }) : []))
const summary = computed(() => {
  const d = detail.value
  if (!d) return ''
  const logs = t('wellness.body.entry.logs', { n: num(d.stats.logs) }, d.stats.logs)
  const parts: string[] = []
  // "9 entries in 14 days" only where both numbers are about the same days
  if (d.entry.resolved && d.entry.day !== null && !cameBack.value) parts.push(t('wellness.body.entry.logsIn', { logs, n: num(d.entry.day) }, d.entry.day))
  else parts.push(logs)
  // the days nobody wrote about are counted over the record's whole life too
  if (d.stats.empty_days > 0 && !cameBack.value) parts.push(t('wellness.body.entry.emptyDays', { n: num(d.stats.empty_days) }, d.stats.empty_days))
  if (d.entry.resolved && d.stats.peak !== null) parts.push(t('wellness.body.entry.peak', { n: num(d.stats.peak) }))
  return parts.join(' · ')
})

// ---- the thread
/** how many items "Thread" lists before it offers the rest; a few more than that are simply shown */
const SHOWN = 8
const whole = ref(false)
const items = computed<ThreadItem[]>(() => (detail.value ? threadItems(detail.value.thread, detail.value.entry.date) : []))
const listed = computed(() => (whole.value || items.value.length <= SHOWN + 2 ? items.value : items.value.slice(0, SHOWN)))
const hidden = computed(() => items.value.length - listed.value.length)
/** nothing was written on the day it began: that day is said as a slim row at the foot */
const bareStart = computed(() => !!detail.value && !detail.value.thread.some((r) => r.opens))
const startText = computed(() => {
  const e = entry.value
  if (!e) return ''
  return [e.severity !== null ? t('wellness.body.entry.severity', { n: num(e.severity) }) : null, e.note].filter(Boolean).join(' · ')
})
/** a row's own words; the closing's are already under the heading */
const rowText = (row: JournalFollowup) => (row.id === closing.value?.id ? null : row.note)
const editor = (row: JournalFollowup) => formLink({ name: 'body-log', params: { id: props.id }, query: { log: row.id } })
const rowMeta = (row: JournalFollowup) => [words.rowWord(row), words.rowMeta(row)].filter(Boolean).join(' · ') || undefined
function gapHead(item: Extract<ThreadItem, { kind: 'gap' }>): string {
  return item.days === 1 ? day(item.from) : `${day(item.from)} – ${day(item.to)}`
}
function gapMeta(item: Extract<ThreadItem, { kind: 'gap' }>): string {
  return item.days === 1 ? t('wellness.body.entry.gap') : t('wellness.body.entry.emptyDays', { n: num(item.days) }, item.days)
}

// ---- closing, the menu, deleting
const closeOpen = ref(false)
const menuOpen = ref(false)
const confirmOpen = ref(false)
const remove = useDeleteJournalEntryMutation()

function askDelete(): void {
  menuOpen.value = false
  if (entry.value && entry.value.followups > 0) confirmOpen.value = true
  else void destroy()
}
async function destroy(): Promise<void> {
  const e = entry.value
  if (!e || remove.isPending.value) return
  // the athlete may leave while the delete is on its way: the answer must not step back from the next screen
  const here = router.currentRoute.value.fullPath
  try {
    const r = await remove.mutateAsync({ id: e.id })
    confirmOpen.value = false
    // only a record without rows can be put back whole; one key for it, so a second tap on the toast writes nothing more
    const restore: NewJournalEntry | null =
      e.followups > 0
        ? null
        : { client_id: newClientId(), type: e.type, date: e.date, area: e.area, side: e.side, label: e.label, severity: e.severity, note: e.note, resolved: e.resolved, resolved_on: e.resolved_on, affects_running: e.affects_running }
    const undo = (): void => {
      if (!restore) return
      addJournalEntry(restore).catch((error: unknown) => {
        readRefusal(error)
        toast({ title: t('wellness.body.toast.failed'), tone: 'watch' })
      })
    }
    toast(
      r.status === 'queued'
        ? { title: t('wellness.status.queued'), tone: 'info' }
        : { title: t('wellness.body.toast.deleted'), tone: 'info', action: restore ? { label: t('wellness.inbox.undo'), run: undo } : undefined },
    )
    if (router.currentRoute.value.fullPath !== here) return
    if (cameFromApp()) router.back()
    else void router.replace({ name: 'body' })
  } catch (error) {
    readRefusal(error)
    confirmOpen.value = false
    toast({ title: t('wellness.body.toast.failed'), tone: 'watch' })
  }
}
</script>

<template>
  <PageDetail :title="title" :back="back">
    <template v-if="detail && tracked" #actions>
      <MpTopbarButton icon="regular-dots-three" :label="t('wellness.body.entry.menu')" @click="menuOpen = true" />
    </template>

    <template v-if="notFound">
      <MpEmpty variant="card" :tone="bodyTone('injury')" :icon="bodyIcon('injury')" :title="t('wellness.body.entry.notFound')">
        <template #actions><MpButton variant="secondary" :to="{ name: 'body' }">{{ t('wellness.body.entry.toBody') }}</MpButton></template>
      </MpEmpty>
    </template>
    <template v-else-if="!detail || !entry || !tracked">
      <template v-if="query.isPending.value || detail">
        <MpSkeleton shape="card" />
        <MpSkeleton shape="chart" />
      </template>
      <MpEmpty v-else variant="card" :tone="bodyTone('injury')" icon="duotone-wifi-slash" :title="t('wellness.error')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
    </template>
    <template v-else>
      <MpPageHeader :eyebrow="eyebrow" :eyebrow-tone="bodyTone(entry.type)" :title="status" :window="period" />
      <MpCardNote v-if="closingNote">{{ closingNote }}</MpCardNote>
      <MpCard v-if="rated" :title="t(entry.type === 'illness' ? 'wellness.body.entry.chartIllness' : 'wellness.body.entry.chartInjury')" :window="`${num(detail.scale.min)}–${num(detail.scale.max)}`">
        <MpDaybars :days="bars" :label="words.bars(title, detail.series, entry.resolved ? null : detail.today)" :max="detail.scale.max" size="lg" :muted="entry.resolved" :tone="bodyTone(entry.type)" />
        <MpCardNote>{{ summary }}</MpCardNote>
      </MpCard>
      <div v-if="!entry.resolved" class="flex gap-2">
        <MpButton class="flex-1" variant="primary" size="lg" :to="formLink({ name: 'body-log', params: { id } })">{{ t('wellness.body.entry.log') }}</MpButton>
        <MpButton variant="secondary" size="lg" @click="closeOpen = true">{{ t('wellness.body.entry.close') }}</MpButton>
      </div>
      <template v-else>
        <MpButton variant="secondary" size="lg" block :to="formLink({ name: 'body-log', params: { id }, query: { reopen: '1' } })">{{ t('wellness.body.entry.reopen') }}</MpButton>
        <MpCardNote class="self-center">{{ t('wellness.body.entry.reopenNote') }}</MpCardNote>
      </template>
    </template>

    <template v-if="detail && entry && tracked && !notFound" #aside>
      <MpSection size="sm" :eyebrow="t('wellness.body.entry.thread')" />
      <MpList>
        <MpThread :tone="bodyTone(entry.type)" :label="t('wellness.body.entry.thread')">
          <template v-for="item in listed" :key="item.kind === 'row' ? `r${item.row.id}` : `g${item.from}`">
            <MpThreadRow v-if="item.kind === 'gap'" variant="empty" :head="gapHead(item)" :meta="gapMeta(item)">
              <template v-if="!entry.resolved" #action>
                <MpButton variant="ghost" tone="accent" :to="formLink({ name: 'body-log', params: { id }, query: { date: item.to } })">{{ t('wellness.body.entry.log') }}</MpButton>
              </template>
            </MpThreadRow>
            <MpThreadRow v-else-if="item.row.kind === 'closed'" variant="event" icon="regular-check" :head="t('wellness.body.entry.closedOn')" :meta="day(item.row.date)" :to="editor(item.row)">
              <template v-if="rowText(item.row)" #default>{{ rowText(item.row) }}</template>
            </MpThreadRow>
            <MpThreadRow
              v-else-if="item.row.kind === 'reopened' && item.row.rating === null"
              variant="event"
              icon="regular-arrow-counter-clockwise"
              :head="t('wellness.body.entry.reopenedOn')"
              :meta="[day(item.row.date), words.rowMeta(item.row)].filter(Boolean).join(' · ')"
              :to="editor(item.row)"
            >
              <template v-if="rowText(item.row)" #default>{{ rowText(item.row) }}</template>
            </MpThreadRow>
            <MpThreadRow v-else :head="day(item.row.date)" :meta="rowMeta(item.row)" :value="item.row.rating" :to="editor(item.row)">
              <template v-if="rowText(item.row)" #default>{{ rowText(item.row) }}</template>
            </MpThreadRow>
          </template>
          <MpThreadRow v-if="bareStart && !hidden" variant="event" icon="regular-plus" :head="t('wellness.body.entry.began', { date: day(entry.date) })">
            <template v-if="startText" #default>{{ startText }}</template>
          </MpThreadRow>
        </MpThread>
        <template v-if="hidden > 0" #foot>
          <MpButton variant="ghost" @click="whole = true">{{ t('wellness.body.entry.showAll', { n: num(hidden) }) }}</MpButton>
        </template>
      </MpList>
      <MpCardNote>{{ t('wellness.body.entry.coachNote') }}</MpCardNote>
    </template>
  </PageDetail>

  <template v-if="entry && detail">
    <CloseSheet v-model:open="closeOpen" :entry="entry" :today="detail.today" :rows="detail.thread" />
    <MpSheet v-model:open="menuOpen" :title="title" variant="menu">
      <MpMenuItem :label="t('wellness.body.entry.edit')" icon="regular-pencil-simple" :to="formLink({ name: 'body-entry-edit', params: { id } })" @click="menuOpen = false" />
      <MpMenuItem :label="t('wellness.body.entry.delete')" icon="regular-trash" variant="danger" @click="askDelete" />
    </MpSheet>
    <MpModal v-model:open="confirmOpen" variant="confirm" icon="duotone-trash" tone="danger" :title="t('wellness.body.entry.deleteTitle', { title })">
      {{ t('wellness.body.entry.deleteText', { n: num(entry.followups) }, entry.followups) }}
      <template #footer>
        <MpButton variant="secondary" @click="confirmOpen = false">{{ t('wellness.body.entry.cancel') }}</MpButton>
        <MpButton variant="danger" :loading="remove.isPending.value" @click="destroy">{{ t('wellness.body.entry.delete') }}</MpButton>
      </template>
    </MpModal>
  </template>
</template>
