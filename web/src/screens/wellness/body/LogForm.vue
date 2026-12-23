<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import {
  addFollowup,
  useAddFollowupMutation,
  useBodyQuery,
  useDeleteFollowupMutation,
  usePatchFollowupMutation,
  type FollowupInput,
  type FollowupKind,
  type JournalEntryDetail,
  type JournalFollowup,
  type JournalFollowupPatch,
} from '../../../api/wellness'
import { MpAlert, MpButton, MpCardNote, MpField, MpInput, MpList, MpRow } from '../../../components/ui'
import { askable, clampDay, emptyLog, logFields, logFromRow, logPatch, logSaysSomething, rebaseDraft, rowDays, type LogDraft } from '../../../lib/body'
import { newClientId } from '../../../lib/outbox'
import { toast } from '../../../lib/toast'
import CloseSheet from './CloseSheet.vue'
import DayControl from './DayControl.vue'
import { formLink, formSteps, useLeave } from './leave'
import LogFields from './LogFields.vue'
import { readRefusal } from './refusal'
import { bodyIcon, bodyTone, useBodyWords } from './words'

/**
 * One row of a record's thread, as a form: a new day's row (its day, the 0-10 rating, the taps,
 * the text), the edit of one, or "Vratilo se" (a row of kind `reopened`, which opens a closed
 * record again and carries that day's rating like any row). A closing is edited here too: its day
 * and what helped. A new row goes out with a client_id made once for this form, so a second tap
 * or a retry is the same write and never a second row; an edit sends only what changed with the
 * row's version, and when another device changed the row meanwhile (409) the form keeps what was
 * changed here, takes the rest from the row as it now is and says so. The day control offers only
 * the days the thread's order allows (lib/body.ts `rowDays`). A row is deleted from here; deleting
 * a closing opens the record again, deleting a reopening closes it again.
 *
 * Under a new row: "Prošlo je" (the closing sheet; what was typed is saved first) and, when another
 * open record has nothing for the same day, "Sledeće": save this one and go on to that one.
 */
const props = defineProps<{
  detail: JournalEntryDetail
  /** the row being edited; null for a new one */
  row: JournalFollowup | null
  reopen: boolean
  /** the day a new row starts on (a gap of the thread asked for it) */
  day: string | null
}>()
const { t } = useI18n()
const router = useRouter()
const words = useBodyWords()
const entry = computed(() => props.detail.entry)
const today = computed(() => props.detail.today)
const leave = useLeave({ name: 'body-entry', params: { id: props.detail.entry.id } })

const kind: FollowupKind = props.row?.kind ?? (props.reopen ? 'reopened' : 'log')
const closing = kind === 'closed'
/** the days this row may carry */
const days = computed(() => rowDays(entry.value, props.detail.thread, kind, props.row, today.value))
const clientId = newClientId()
const base = ref<LogDraft>(props.row ? logFromRow(props.row) : emptyLog(clampDay(props.day ?? props.detail.today, days.value.min, days.value.max)))
const draft = ref<LogDraft>({ ...base.value, symptoms: [...base.value.symptoms] })
const version = ref(props.row?.version ?? null)
const errors = ref<Record<string, string>>({})
const problem = ref<'stale' | 'failed' | 'gone' | 'empty' | null>(null)

const add = useAddFollowupMutation()
const edit = usePatchFollowupMutation()
const remove = useDeleteFollowupMutation()
const saving = computed(() => add.isPending.value || edit.isPending.value || remove.isPending.value)
/** a day's row must say something; a closing and a reopening are something by themselves */
const valid = computed(() => kind !== 'log' || logSaysSomething(draft.value, entry.value.type))

/** What a row of this kind sends: a closing has no rating and no taps, only its day and a note. */
function body(d: LogDraft): Omit<FollowupInput, 'client_id'> {
  if (closing) return { kind, date: d.date, note: d.note.trim() || null }
  return { ...(kind === 'log' ? {} : { kind }), date: d.date, ...logFields(d, entry.value.type) }
}
function patch(): JournalFollowupPatch {
  if (!closing) return logPatch(base.value, draft.value, entry.value.type)
  const out: JournalFollowupPatch = {}
  if (draft.value.date !== base.value.date) out.date = draft.value.date
  if (draft.value.note.trim() !== base.value.note.trim()) out.note = draft.value.note.trim() || null
  return out
}

/** Writes the row. True when it was sent or kept for later; false leaves the form as it is, with the reason shown. */
async function write(): Promise<'sent' | 'queued' | 'same' | null> {
  errors.value = {}
  problem.value = null
  try {
    if (props.row) {
      const changed = patch()
      if (!Object.keys(changed).length) return 'same'
      const r = await edit.mutateAsync({ entryId: entry.value.id, id: props.row.id, patch: { ...changed, version: version.value ?? undefined } })
      return r.status
    }
    const r = await add.mutateAsync({ entryId: entry.value.id, body: { ...body(draft.value), client_id: clientId } })
    if (!props.row) savedOn.value = draft.value.date
    return r.status
  } catch (error) {
    const refusal = readRefusal<JournalFollowup>(error)
    if (refusal.kind === 'refused') errors.value = refusal.errors
    else if (refusal.kind === 'stale') {
      // what was changed here stays; the rest, and the version, are the row's as it is now
      if (refusal.current) {
        const now = logFromRow(refusal.current)
        draft.value = rebaseDraft(base.value, draft.value, now)
        base.value = now
        version.value = refusal.current.version
      }
      problem.value = 'stale'
    } else problem.value = refusal.kind
    return null
  }
}

function saved(status: 'sent' | 'queued' | 'same'): { title: string; tone: 'ok' | 'info' } | undefined {
  if (status === 'same') return undefined
  if (status === 'queued') return { title: t('wellness.status.queued'), tone: 'info' }
  if (props.row) return { title: t('wellness.body.toast.updated'), tone: 'ok' }
  return { title: kind === 'reopened' ? t('wellness.body.toast.reopened', { title: words.title(entry.value) }) : t('wellness.body.toast.added'), tone: 'ok' }
}

async function save(): Promise<void> {
  if (saving.value) return
  if (!valid.value) {
    problem.value = 'empty'
    return
  }
  const status = await write()
  if (status) leave.done(saved(status))
}

async function destroy(): Promise<void> {
  const row = props.row
  if (!row || saving.value) return
  errors.value = {}
  problem.value = null
  try {
    const r = await remove.mutateAsync({ entryId: entry.value.id, id: row.id })
    // one key for the row put back, so a second tap on the toast writes nothing more
    const again: FollowupInput = { ...body(logFromRow(row)), client_id: newClientId() }
    const entryId = entry.value.id
    const undo = (): void => {
      addFollowup({ entryId, body: again }).catch((error: unknown) => {
        readRefusal(error)
        toast({ title: t('wellness.body.toast.failed'), tone: 'watch' })
      })
    }
    leave.done(
      r.status === 'queued'
        ? { title: t('wellness.status.queued'), tone: 'info' }
        : { title: t('wellness.body.toast.deleted'), tone: 'info', action: { label: t('wellness.inbox.undo'), run: undo } },
    )
  } catch (error) {
    const refusal = readRefusal(error)
    if (refusal.kind === 'refused') errors.value = refusal.errors
    else problem.value = refusal.kind === 'gone' ? 'gone' : 'failed'
  }
}

// ---- "Prošlo je" from a new row: what was typed is saved first, then the closing sheet opens
const closeOpen = ref(false)
const rowSaved = ref<'sent' | 'queued' | null>(null)
/** the day of the row this form wrote: the closing cannot stand before it, and the thread may not hold it yet */
const savedOn = ref<string | null>(null)
const closingRows = computed(() => [...props.detail.thread, ...(savedOn.value ? [{ date: savedOn.value, kind: 'log' as const }] : [])])
const closed = ref(false)
async function startClosing(): Promise<void> {
  if (saving.value) return
  if (logSaysSomething(draft.value, entry.value.type) && !rowSaved.value) {
    const status = await write()
    if (status !== 'sent' && status !== 'queued') return
    rowSaved.value = status
  }
  closeOpen.value = true
}
// the sheet was dismissed after the row went out: the form has nothing left to do
watch(closeOpen, (isOpen) => {
  if (!isOpen && !closed.value && rowSaved.value) leave.done(saved(rowSaved.value))
})
function onClosed(): void {
  closed.value = true
  leave.done()
}

// ---- "Sledeće": another open record with nothing written for this day (a day the Body page holds the rows of)
const bodyQuery = useBodyQuery({}, { enabled: () => kind === 'log' && !props.row })
const next = computed(() => {
  const data = bodyQuery.data.value
  if (!data || kind !== 'log' || props.row) return null
  return askable(data, draft.value.date).find((card) => card.entry.id !== entry.value.id) ?? null
})
async function goNext(): Promise<void> {
  const card = next.value
  if (!card || saving.value) return
  if (logSaysSomething(draft.value, entry.value.type)) {
    // the athlete may go back while the row is on its way: the answer must not replace that screen
    const here = router.currentRoute.value.fullPath
    const status = await write()
    if (!status || router.currentRoute.value.fullPath !== here) return
  }
  void router.replace(formLink({ name: 'body-log', params: { id: card.entry.id }, query: { date: draft.value.date } }, formSteps()))
}

const dayLabel = computed(() => (closing ? t('wellness.body.log.closedSince') : kind === 'reopened' ? t('wellness.body.log.reopenSince') : undefined))
const deleteLabel = computed(() => (closing ? t('wellness.body.log.undoClose') : kind === 'reopened' ? t('wellness.body.log.undoReopen') : t('wellness.body.log.delete')))
/** A refusal no field shows (the record was closed or reopened elsewhere, the row is not the newest event), and the general ones. */
const alert = computed(() => {
  if (problem.value === 'stale') return t('wellness.body.toast.stale')
  if (problem.value === 'gone') return t('wellness.body.entry.notFound')
  if (problem.value === 'failed') return t('wellness.body.toast.failed')
  if (problem.value === 'empty') return valid.value ? undefined : t('wellness.body.log.empty')
  const shown = ['date', 'rating', 'training', 'symptoms', 'note']
  const other = Object.keys(errors.value).find((k) => !shown.includes(k))
  return other ? words.refusal(errors.value[other]) : undefined
})

defineExpose({ save, saving })
</script>

<template>
  <DayControl v-model="draft.date" :today="today" :min="days.min" :max="days.max" :label="dayLabel" :error="words.refusal(errors.date)" />
  <MpField v-if="closing" :label="t('wellness.body.log.helped')" :error="words.refusal(errors.note)">
    <MpInput v-model="draft.note" multiline :rows="3" />
  </MpField>
  <LogFields v-else v-model="draft" :type="entry.type" :trainings="detail.trainings" :symptoms="detail.symptoms" :last="row ? null : entry.last" :text-label="t('wellness.body.log.text')" :errors="errors" />
  <MpCardNote v-if="kind === 'reopened' && !row">{{ t('wellness.body.log.reopenNote') }}</MpCardNote>
  <MpAlert v-if="alert" tone="watch" variant="compact" :text="alert" />
  <div class="flex gap-2">
    <MpButton class="flex-1" variant="primary" size="lg" :disabled="!valid" :loading="add.isPending.value || edit.isPending.value" @click="save">{{ t('wellness.save') }}</MpButton>
    <MpButton v-if="kind === 'log' && !row && !entry.resolved" variant="ghost" size="lg" @click="startClosing">{{ t('wellness.body.entry.close') }}</MpButton>
  </div>
  <MpList v-if="next">
    <MpRow
      as="button"
      :title="t('wellness.body.log.next', { title: words.title(next.entry) })"
      :sub="t('wellness.body.record.notLogged', { day: words.day(draft.date, today) })"
      :icon="bodyIcon(next.entry.type)"
      :tone="bodyTone(next.entry.type)"
      @click="goNext"
    />
  </MpList>
  <MpButton v-if="row" class="self-center" variant="ghost" icon="regular-trash" :loading="remove.isPending.value" @click="destroy">{{ deleteLabel }}</MpButton>
  <CloseSheet v-model:open="closeOpen" :entry="entry" :today="today" :rows="closingRows" @closed="onClosed" />
</template>
