<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  addJournalEntry,
  useAddJournalEntryMutation,
  useDeleteJournalEntryMutation,
  usePatchJournalEntryMutation,
  type JournalBody,
  type JournalEntry,
  type NewJournalEntry,
  type JournalPatch,
  type JournalSide,
  type JournalSymptom,
  type JournalTraining,
  type JournalType,
} from '../../../api/wellness'
import { MpAlert, MpButton, MpCardNote, MpChipRow, MpField, MpInput, MpSegmented } from '../../../components/ui'
import { emptyLog, logFields, logSaysSomething, rebaseDraft, type LogDraft } from '../../../lib/body'
import { dateWeekday } from '../../../lib/format'
import { newClientId } from '../../../lib/outbox'
import { toast } from '../../../lib/toast'
import DayControl from './DayControl.vue'
import { useLeave } from './leave'
import LogFields from './LogFields.vue'
import { readRefusal } from './refusal'
import { useBodyWords } from './words'

/**
 * The form of a record itself: a new injury (where, which side, a name, since when, and the first
 * day's row), a new illness (what it is, since when, the first day's row), a note (its day, a
 * title, the text), or the edit of any of the three (its own fields only: the rows of a thread
 * are edited where they stand). A new record goes out with a client_id made once for this form
 * (a second tap or a retry is the same write, never a second record) and, when the first day
 * says anything, with `first`: the record and its first row are one write. An edit sends only
 * what changed with the version it was made against; when another device changed the record
 * meanwhile (409) the form keeps what was changed here, takes the rest and the version from the
 * record as it now is and says so. A note is a bare page of text: its Save is the screen's, in
 * the top bar (`save` is exposed for it).
 */
const props = defineProps<{
  type: JournalType
  /** the record being edited; null for a new one */
  entry: JournalEntry | null
  today: string
  /** the day of the record's oldest row: its own date cannot be later */
  firstRow?: string | null
  sites: string[]
  sides: JournalSide[]
  trainings: JournalTraining[]
  symptoms: JournalSymptom[]
}>()
const { t } = useI18n()
const words = useBodyWords()
const leave = useLeave({ name: 'body' })

interface Draft {
  date: string
  area: string | null
  side: JournalSide | null
  label: string
  note: string
}
function fromEntry(e: JournalEntry | null): Draft {
  return { date: e?.date ?? props.today, area: e?.area ?? null, side: e?.side ?? null, label: e?.label ?? '', note: e?.note ?? '' }
}
const base = ref<Draft>(fromEntry(props.entry))
const draft = ref<Draft>(fromEntry(props.entry))
const version = ref(props.entry?.version ?? null)
const clientId = newClientId()
const first = ref<LogDraft>(emptyLog(props.today))
const errors = ref<Record<string, string>>({})
const problem = ref<'stale' | 'failed' | 'gone' | 'empty' | null>(null)

const isNote = computed(() => props.type === 'note')
const tracked = computed(() => props.type === 'injury' || props.type === 'illness')
/** a record that holds text of its own (its `note`, apart from the rows of its thread) keeps it editable */
const ownNote = computed(() => isNote.value || (!!props.entry && !!props.entry.note))

/** The body sites as chips; a record's site that is not on the list (free text) is a chip of its own. */
const siteOptions = computed(() => {
  const keys = [...props.sites]
  if (draft.value.area && !keys.includes(draft.value.area)) keys.push(draft.value.area)
  return keys.map((k) => ({ value: k, label: words.area(k), tone: 'watch' as const }))
})
const sideOptions = computed(() => props.sides.map((k) => ({ value: k, label: t(`wellness.body.form.sideOptions.${k}`) })))
const side = computed<JournalSide | undefined>({
  get: () => draft.value.side ?? undefined,
  set: (value) => (draft.value.side = value ?? null),
})

/** What the record would hold: the fields its type uses. */
function fields(d: Draft): Omit<JournalBody, 'client_id' | 'type' | 'first'> {
  const out: Omit<JournalBody, 'client_id' | 'type' | 'first'> = { date: d.date, label: d.label.trim() || null }
  if (props.type === 'injury') {
    out.area = d.area
    out.side = d.side
  }
  if (ownNote.value) out.note = d.note.trim() || null
  return out
}
const patch = computed<JournalPatch>(() => {
  const now = fields(draft.value) as Record<string, unknown>
  const was = fields(base.value) as Record<string, unknown>
  const out: Record<string, unknown> = {}
  for (const key of Object.keys(now)) if (now[key] !== was[key]) out[key] = now[key]
  return out as JournalPatch
})
const valid = computed(() => !isNote.value || draft.value.note.trim() !== '' || draft.value.label.trim() !== '')
const dateHint = computed(() => (props.entry && props.firstRow ? t('wellness.body.form.sinceLimit', { date: dateWeekday(props.firstRow) }) : undefined))

const add = useAddJournalEntryMutation()
const edit = usePatchJournalEntryMutation()
const remove = useDeleteJournalEntryMutation()
const saving = computed(() => add.isPending.value || edit.isPending.value || remove.isPending.value)

async function save(): Promise<void> {
  if (saving.value) return
  if (!valid.value) {
    problem.value = 'empty'
    return
  }
  errors.value = {}
  problem.value = null
  const entry = props.entry
  try {
    if (entry) {
      if (!Object.keys(patch.value).length) return leave.done()
      const r = await edit.mutateAsync({ id: entry.id, patch: { ...patch.value, version: version.value ?? undefined } })
      leave.done(r.status === 'queued' ? { title: t('wellness.status.queued'), tone: 'info' } : { title: t('wellness.body.toast.updated'), tone: 'ok' })
      return
    }
    const body: NewJournalEntry = { type: props.type, ...fields(draft.value), client_id: clientId }
    if (tracked.value && logSaysSomething(first.value, props.type)) body.first = logFields(first.value, props.type)
    const r = await add.mutateAsync(body)
    if (r.status === 'queued') leave.done({ title: t('wellness.status.queued'), tone: 'info' })
    else leave.done({ title: tracked.value ? t('wellness.body.toast.started', { title: words.title(r.data.entry) }) : t('wellness.body.toast.added'), tone: 'ok' })
  } catch (error) {
    const refusal = readRefusal<JournalEntry>(error)
    if (refusal.kind === 'refused') errors.value = refusal.errors
    else if (refusal.kind === 'stale') {
      // what was changed here stays; the rest, and the version, are the record's as it is now
      if (refusal.current) {
        const now = fromEntry(refusal.current)
        draft.value = rebaseDraft(base.value, draft.value, now)
        base.value = now
        version.value = refusal.current.version
      }
      problem.value = 'stale'
    } else problem.value = refusal.kind
  }
}

/** A note is deleted from its own form, and the toast it leaves can put it back. */
async function destroy(): Promise<void> {
  const entry = props.entry
  if (!entry || saving.value) return
  try {
    const r = await remove.mutateAsync({ id: entry.id })
    // one key for the note put back, so a second tap on the toast writes nothing more
    const restore: NewJournalEntry = { type: entry.type, date: entry.date, label: entry.label, note: entry.note, client_id: newClientId() }
    const undo = (): void => {
      addJournalEntry(restore).catch((error: unknown) => {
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
    problem.value = readRefusal(error).kind === 'gone' ? 'gone' : 'failed'
  }
}

/** A refusal no field shows (the first row's own, the type's), and the general ones. */
const alert = computed(() => {
  if (problem.value === 'stale') return t('wellness.body.toast.stale')
  if (problem.value === 'gone') return t('wellness.body.entry.notFound')
  if (problem.value === 'failed') return t('wellness.body.toast.failed')
  if (problem.value === 'empty') return valid.value ? undefined : t('wellness.body.form.noteEmpty')
  const shown = ['date', 'area', 'side', 'label', 'note', 'first.rating', 'first.training', 'first.symptoms', 'first.note']
  const other = Object.keys(errors.value).find((k) => !shown.includes(k))
  return other ? words.refusal(errors.value[other]) : undefined
})
const firstErrors = computed(() => {
  const out: Record<string, string> = {}
  for (const [key, code] of Object.entries(errors.value)) if (key.startsWith('first.')) out[key.slice(6)] = code
  return out
})

defineExpose({ save, saving })
</script>

<template>
  <template v-if="isNote">
    <DayControl v-model="draft.date" :today="today" :error="words.refusal(errors.date)" />
    <MpInput v-model="draft.label" variant="plain" size="lg" :aria-label="t('wellness.body.form.noteTitle')" :placeholder="t('wellness.body.form.noteTitlePlaceholder')" :invalid="!!errors.label" />
    <MpInput v-model="draft.note" variant="plain" multiline :rows="8" :aria-label="t('wellness.body.form.noteText')" :placeholder="t('wellness.body.form.noteTextPlaceholder')" :invalid="!!errors.note" />
    <MpAlert v-if="alert" tone="watch" variant="compact" :text="alert" />
    <MpButton v-if="entry" class="self-center" variant="ghost" icon="regular-trash" :loading="remove.isPending.value" @click="destroy">{{ t('wellness.body.form.delete') }}</MpButton>
  </template>
  <template v-else>
    <template v-if="type === 'injury'">
      <MpField v-if="siteOptions.length" :label="t('wellness.body.form.where')" label-tag="span" :error="words.refusal(errors.area)">
        <MpChipRow v-model="draft.area" :label="t('wellness.body.form.where')" :options="siteOptions" clearable wrap />
      </MpField>
      <MpField :label="t('wellness.body.form.side')" label-tag="span" :error="words.refusal(errors.side)">
        <MpSegmented v-model="side" :label="t('wellness.body.form.side')" :options="sideOptions" clearable block />
      </MpField>
      <MpField :label="t('wellness.body.form.name')" :error="words.refusal(errors.label)">
        <MpInput v-model="draft.label" :placeholder="t('wellness.body.form.namePlaceholder')" maxlength="120" />
      </MpField>
    </template>
    <MpField v-else :label="t('wellness.body.form.what')" :error="words.refusal(errors.label)">
      <MpInput v-model="draft.label" :placeholder="t('wellness.body.form.whatPlaceholder')" maxlength="120" />
    </MpField>
    <DayControl v-model="draft.date" :today="today" :max="firstRow ?? undefined" :label="t('wellness.body.form.since')" :hint="dateHint" :error="words.refusal(errors.date)" />
    <LogFields v-if="!entry" v-model="first" :type="type" :trainings="trainings" :symptoms="symptoms" :text-label="t('wellness.body.log.happened')" :errors="firstErrors" />
    <MpField v-else-if="ownNote" :label="t('wellness.body.log.happened')" :error="words.refusal(errors.note)">
      <MpInput v-model="draft.note" multiline :rows="4" />
    </MpField>
    <MpAlert v-if="alert" tone="watch" variant="compact" :text="alert" />
    <MpButton variant="primary" size="lg" block :loading="saving" @click="save">{{ entry ? t('wellness.save') : t('wellness.body.form.start') }}</MpButton>
    <MpCardNote v-if="!entry">{{ t('wellness.body.form.startNote') }}</MpCardNote>
  </template>
</template>
