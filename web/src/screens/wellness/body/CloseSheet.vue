<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAddFollowupMutation, type JournalEntry, type JournalFollowup } from '../../../api/wellness'
import { MpAlert, MpButton, MpCardNote, MpField, MpInput, MpSheet } from '../../../components/ui'
import { closingMin } from '../../../lib/body'
import { num } from '../../../lib/format'
import { newClientId } from '../../../lib/outbox'
import { toast } from '../../../lib/toast'
import DayControl from './DayControl.vue'
import { readRefusal } from './refusal'
import { useBodyWords } from './words'

/**
 * "It is over": closing an injury or an illness. Asks since when it is fine (today preselected,
 * never before the newest row the screen knows of: the API refuses a closing that stands before
 * what is written) and, optionally, what helped; writes a `closed` row under the record
 * (POST …/followups), which closes it. Each opening of the sheet is one closing: its client_id is
 * made as it opens, so a second tap or a retry writes no second row. Nothing is deleted: the
 * thread stays and "It came back" continues it. The toast that confirms it is queued here; `closed`
 * tells the screen it happened.
 */
const props = defineProps<{
  entry: JournalEntry | null
  today: string
  /** the record's rows as far as the screen holds them (the thread, the diary's window): the newest sets the first day offered */
  rows?: Array<Pick<JournalFollowup, 'date' | 'kind'>>
}>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ closed: [] }>()
const { t } = useI18n()
const words = useBodyWords()
const add = useAddFollowupMutation()

const date = ref(props.today)
const note = ref('')
const errors = ref<Record<string, string>>({})
const failed = ref(false)
const clientId = ref(newClientId())
watch(open, (isOpen) => {
  if (!isOpen) return
  clientId.value = newClientId()
  date.value = props.today
  note.value = ''
  errors.value = {}
  failed.value = false
})

const subtitle = computed(() => (props.entry ? [words.title(props.entry), props.entry.day !== null ? t('wellness.body.record.day', { n: num(props.entry.day) }) : null].filter(Boolean).join(' · ') : undefined))
const min = computed(() => (props.entry ? closingMin(props.entry, props.today, props.rows) : props.today))
/** A refusal that no field of this sheet shows (it was closed elsewhere meanwhile), or a save that did not go through. */
const problem = computed(() => {
  const other = Object.keys(errors.value).find((field) => field !== 'date' && field !== 'note')
  return (other ? words.refusal(errors.value[other]) : undefined) ?? (failed.value ? t('wellness.body.toast.failed') : undefined)
})

async function confirm(): Promise<void> {
  const entry = props.entry
  if (!entry || add.isPending.value) return
  errors.value = {}
  failed.value = false
  try {
    const r = await add.mutateAsync({ entryId: entry.id, body: { client_id: clientId.value, kind: 'closed', date: date.value, note: note.value.trim() || null } })
    toast(r.status === 'queued' ? { title: t('wellness.status.queued'), tone: 'info' } : { title: t('wellness.body.toast.closed', { title: words.title(entry) }), tone: 'ok' })
    open.value = false
    emit('closed')
  } catch (error) {
    const refusal = readRefusal(error)
    if (refusal.kind === 'refused') errors.value = refusal.errors
    else failed.value = true
  }
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('wellness.body.close.title')" :subtitle="subtitle" icon="regular-check" tone="neutral">
    <div v-if="entry" class="flex flex-col gap-4">
      <DayControl :key="clientId" v-model="date" :today="today" :min="min" :label="t('wellness.body.close.when')" :error="words.refusal(errors.date)" inline />
      <MpField :label="t('wellness.body.close.note')" :error="words.refusal(errors.note)">
        <MpInput v-model="note" multiline :rows="2" />
      </MpField>
      <MpAlert v-if="problem" tone="watch" variant="compact" :text="problem" />
      <MpCardNote>{{ t('wellness.body.close.foot') }}</MpCardNote>
    </div>
    <template #footer>
      <MpButton variant="secondary" @click="open = false">{{ t('wellness.body.close.cancel') }}</MpButton>
      <MpButton variant="primary" :loading="add.isPending.value" @click="confirm">{{ t('wellness.body.close.confirm') }}</MpButton>
    </template>
  </MpSheet>
</template>
