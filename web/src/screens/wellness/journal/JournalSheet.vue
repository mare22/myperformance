<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAddJournalEntryMutation, useDeleteJournalEntryMutation, usePatchJournalEntryMutation, type JournalBody, type JournalEntry, type JournalPatch, type JournalType } from '../../../api/wellness'
import { MpButton, MpChipRow, MpDatepicker, MpField, MpInput, MpInputGroup, MpSegmented, MpSheet, MpToggle } from '../../../components/ui'
import { WEEK_START_ISO } from '../../../lib/calendar'
import { dateFull, dateLong, num, parseDecimal } from '../../../lib/format'
import { newClientId, OutboxRejected } from '../../../lib/outbox'
import { outbox } from '../../../lib/useOutbox'
import { toast } from '../../../lib/toast'
import { useAuthStore } from '../../../stores/auth'
import { isNiggle, journalIcon, journalTone, JOURNAL_TYPES } from './journal'

/**
 * Add or edit one journal entry (POST / PATCH / DELETE /wellness/journal): its type (injury,
 * illness, note, weight), its day (today at most), and for a niggle where it is, what it is, how
 * bad (1-5, 5 the worst - said in words), whether it touches running and whether it is over; a
 * weight's kilograms; a note for every type. A new entry carries a client_id (a retry is the
 * same write); an edit sends only the fields that changed, with the version it was made against
 * (409 when another device changed it). Delete is undoable from the toast it leaves.
 */
const props = defineProps<{ entry: JournalEntry | null; type?: JournalType | null; today: string; sites?: string[] }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ saved: [] }>()
const { t, te } = useI18n()
const uid = useId()
const auth = useAuthStore()
const weekStart = computed(() => WEEK_START_ISO[auth.user?.week_start ?? 'monday'] ?? 1)

interface Draft {
  type: JournalType
  date: string
  area: string
  label: string
  severity: number | null
  value: string
  note: string
  resolved: boolean
  resolved_on: string | null
  affects_running: boolean
}
function fromEntry(e: JournalEntry | null): Draft {
  return {
    type: e?.type ?? props.type ?? 'injury',
    date: e?.date ?? props.today,
    area: e?.area ?? '',
    label: e?.label ?? '',
    severity: e?.severity ?? null,
    value: e?.value !== null && e?.value !== undefined ? num(e.value, Number.isInteger(e.value) ? 0 : 1) : '',
    note: e?.note ?? '',
    resolved: e?.resolved ?? false,
    resolved_on: e?.resolved_on ?? null,
    affects_running: e?.affects_running ?? false,
  }
}
const draft = ref<Draft>(fromEntry(null))
const base = ref<Draft>(fromEntry(null))
const dayOpen = ref(false)
const resolvedOpen = ref(false)
const errors = ref<Record<string, string>>({})
watch(open, (isOpen) => {
  if (!isOpen) return
  draft.value = fromEntry(props.entry)
  base.value = fromEntry(props.entry)
  dayOpen.value = false
  resolvedOpen.value = false
  errors.value = {}
})
watch(
  () => draft.value.date,
  () => (dayOpen.value = false),
)
watch(
  () => draft.value.resolved_on,
  () => (resolvedOpen.value = false),
)
watch(
  () => draft.value.resolved,
  (on) => {
    if (on && !draft.value.resolved_on) draft.value.resolved_on = props.today
    if (!on) draft.value.resolved_on = null
  },
)

const niggle = computed(() => isNiggle(draft.value))
/** Body sites as one-tap choices (stored as their key, shown in words); anything typed is kept as typed. */
const siteWord = (key: string) => (te(`wellness.sites.${key}`) ? t(`wellness.sites.${key}`) : key)
const isSite = computed(() => (props.sites ?? []).includes(draft.value.area))
const areaText = computed({
  get: () => (isSite.value ? '' : draft.value.area),
  set: (v: string) => (draft.value.area = v),
})
const siteOptions = computed(() => (props.sites ?? []).map((k) => ({ value: k, label: siteWord(k) })))
const siteChoice = computed<string | null>({
  get: () => (isSite.value ? draft.value.area : null),
  set: (v) => (draft.value.area = v ?? ''),
})
const isWeight = computed(() => draft.value.type === 'weight')
const typeOptions = computed(() => JOURNAL_TYPES.map((k) => ({ value: k, label: t(`wellness.type.${k}`) })))
const severityOptions = [1, 2, 3, 4, 5].map((n) => ({ value: n, label: String(n) }))
const weight = computed(() => parseDecimal(draft.value.value))

function dayText(d: string | null): string {
  if (!d) return t('wellness.journal.pickDay')
  const text = d.slice(0, 4) === props.today.slice(0, 4) ? dateFull(d) : dateLong(d)
  return d === props.today ? `${t('wellness.journal.today')} · ${text}` : text
}

/** What the entry would hold: the fields its type uses (the rest are cleared on a change of type). */
function body(d: Draft): Omit<JournalBody, 'client_id'> {
  const nig = d.type === 'injury' || d.type === 'illness'
  return {
    type: d.type,
    date: d.date,
    area: nig ? d.area.trim() || null : null,
    label: d.type === 'weight' ? null : d.label.trim() || null,
    severity: nig ? d.severity : null,
    value: d.type === 'weight' ? parseDecimal(d.value) : null,
    note: d.note.trim() || null,
    resolved: nig ? d.resolved : false,
    resolved_on: nig && d.resolved ? d.resolved_on : null,
    affects_running: nig ? d.affects_running : null,
  }
}

const patch = computed<JournalPatch>(() => {
  const now = body(draft.value)
  const was = body(base.value)
  const out: Record<string, unknown> = {}
  for (const k of Object.keys(now) as (keyof typeof now)[]) if (now[k] !== was[k]) out[k] = now[k]
  return out as JournalPatch
})
const dirty = computed(() => !props.entry || Object.keys(patch.value).length > 0)
const valid = computed(() => {
  if (draft.value.date > props.today) return false
  if (isWeight.value) return weight.value !== null && !Number.isNaN(weight.value) && weight.value > 0
  if (draft.value.type === 'note') return draft.value.note.trim() !== '' || draft.value.label.trim() !== ''
  return true
})

const add = useAddJournalEntryMutation()
const edit = usePatchJournalEntryMutation()
const remove = useDeleteJournalEntryMutation()
const saving = computed(() => add.isPending.value || edit.isPending.value || remove.isPending.value)

function refusal(error: unknown): boolean {
  if (!(error instanceof OutboxRejected)) return false
  void outbox().discard(error.entry.id)
  if (error.error.status === 409) {
    toast({ title: t('wellness.journal.stale'), tone: 'watch' })
    open.value = false
    return true
  }
  const data = error.error.data as { errors?: Record<string, string[]> } | undefined
  const out: Record<string, string> = {}
  for (const [field, codes] of Object.entries(data?.errors ?? {})) if (codes[0]) out[field] = codes[0]
  errors.value = out
  return true
}
function errorText(field: string): string | undefined {
  const code = errors.value[field]
  return code ? t(`wellness.errors.${code}`, t('wellness.errors.invalid')) : undefined
}

async function save(): Promise<void> {
  if (!valid.value || !dirty.value || saving.value) return
  errors.value = {}
  try {
    const r = props.entry
      ? await edit.mutateAsync({ id: props.entry.id, patch: { ...patch.value, version: props.entry.version } })
      : await add.mutateAsync({ ...body(draft.value), client_id: newClientId() })
    toast({ title: r.status === 'queued' ? t('wellness.status.queued') : props.entry ? t('wellness.journal.updated') : t('wellness.journal.added'), tone: r.status === 'queued' ? 'info' : 'ok' })
    emit('saved')
    open.value = false
  } catch (error) {
    if (!refusal(error)) toast({ title: t('wellness.journal.failed'), tone: 'watch' })
  }
}

async function destroy(): Promise<void> {
  const e = props.entry
  if (!e || saving.value) return
  try {
    await remove.mutateAsync({ id: e.id })
    open.value = false
    const restore: JournalBody = {
      type: e.type,
      date: e.date,
      area: e.area,
      label: e.label,
      severity: e.severity,
      value: e.value,
      note: e.note,
      resolved: e.resolved,
      resolved_on: e.resolved_on,
      affects_running: e.affects_running,
    }
    toast({
      title: t('wellness.journal.deleted'),
      tone: 'info',
      action: { label: t('wellness.inbox.undo'), run: () => void add.mutateAsync({ ...restore, client_id: newClientId() }).catch(() => undefined) },
    })
  } catch (error) {
    if (!refusal(error)) toast({ title: t('wellness.journal.failed'), tone: 'watch' })
  }
}

const severityWord = computed(() => (draft.value.severity === null ? undefined : t(`wellness.journal.severity.${draft.value.severity}`)))
</script>

<template>
  <MpSheet
    v-model:open="open"
    :title="entry ? t('wellness.journal.editTitle') : t('wellness.journal.addTitle')"
    :subtitle="dayText(draft.date)"
    :icon="journalIcon(draft.type)"
    :tone="journalTone(draft.type)"
  >
    <div class="flex flex-col gap-4">
      <MpSegmented v-model="draft.type" :label="t('wellness.journal.type')" :options="typeOptions" block />
      <MpField :label="t('wellness.journal.day')" label-tag="span" :error="errorText('date')">
        <MpButton variant="secondary" block icon="regular-calendar-dots" :icon-end="dayOpen ? 'bold-caret-up' : 'bold-caret-down'" :aria-expanded="dayOpen ? 'true' : 'false'" @click="dayOpen = !dayOpen">{{ dayText(draft.date) }}</MpButton>
      </MpField>
      <MpDatepicker v-if="dayOpen" v-model="draft.date" variant="inline" :week-start="weekStart" :today="today" :max="today" :footer="false" />

      <template v-if="niggle">
        <MpField :id="`${uid}-label`" :label="t('wellness.journal.label')" optional :error="errorText('label')">
          <MpInput v-model="draft.label" maxlength="255" :placeholder="t(`wellness.journal.labelPlaceholder.${draft.type}`)" />
        </MpField>
        <MpField :id="`${uid}-area`" :label="t('wellness.journal.area')" optional :error="errorText('area')">
          <MpInput v-model="areaText" maxlength="64" :placeholder="isSite ? siteWord(draft.area) : t('wellness.journal.areaPlaceholder')" />
        </MpField>
        <MpChipRow v-if="sites?.length" v-model="siteChoice" :label="t('wellness.journal.sites')" :options="siteOptions" />
        <MpField :label="t('wellness.journal.severityLabel')" label-tag="span" optional :hint="severityWord ? `${draft.severity} · ${severityWord}` : t('wellness.journal.severityHint')" :error="errorText('severity')">
          <MpSegmented :model-value="draft.severity ?? undefined" :label="t('wellness.journal.severityLabel')" :options="severityOptions" variant="accent" tone="watch" block @update:model-value="(v) => (draft.severity = v ?? null)" />
        </MpField>
        <MpToggle v-model="draft.affects_running" layout="row" :label="t('wellness.journal.affectsRunning')" />
        <MpToggle v-model="draft.resolved" layout="row" :label="t('wellness.journal.resolvedToggle')" :hint="draft.resolved && draft.resolved_on ? dayText(draft.resolved_on) : undefined" />
        <template v-if="draft.resolved">
          <MpButton variant="ghost" size="sm" icon="regular-calendar-dots" class="self-start" @click="resolvedOpen = !resolvedOpen">{{ t('wellness.journal.resolvedDay') }}</MpButton>
          <MpDatepicker v-if="resolvedOpen" v-model="draft.resolved_on" variant="inline" :week-start="weekStart" :today="today" :min="draft.date" :max="today" :footer="false" />
        </template>
      </template>

      <MpField v-if="isWeight" :id="`${uid}-value`" :label="t('wellness.journal.weight')" :error="errorText('value')">
        <MpInputGroup unit="kg" tone="weight">
          <MpInput v-model="draft.value" num align="end" inputmode="decimal" enterkeyhint="done" autocomplete="off" />
        </MpInputGroup>
      </MpField>

      <MpField v-if="draft.type === 'note'" :id="`${uid}-title`" :label="t('wellness.journal.noteTitle')" optional :error="errorText('label')">
        <MpInput v-model="draft.label" maxlength="255" />
      </MpField>
      <MpField :id="`${uid}-note`" :label="t('wellness.journal.note')" :optional="draft.type !== 'note'" :error="errorText('note')">
        <MpInput v-model="draft.note" multiline mono :rows="draft.type === 'note' ? 5 : 3" maxlength="5000" />
      </MpField>
    </div>
    <template #footer>
      <MpButton v-if="entry" variant="ghost" icon="regular-trash" :disabled="saving" @click="destroy">{{ t('wellness.journal.delete') }}</MpButton>
      <MpButton v-else variant="ghost" @click="open = false">{{ t('wellness.journal.cancel') }}</MpButton>
      <MpButton variant="primary" icon="bold-check" :disabled="!valid || !dirty" :loading="add.isPending.value || edit.isPending.value" @click="save">{{ t('wellness.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
