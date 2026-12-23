<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import {
  useAddLifeEventMutation,
  useDeleteLifeEventMutation,
  usePatchLifeEventMutation,
  type LifeEvent,
  type LifeEventKind,
  type LifeEventPatch,
} from '../../api/plans'
import { MpAlert, MpButton, MpField, MpFieldRow, MpInput, MpSegmented, MpSheet } from '../../components/ui'
import { toast } from '../../lib/toast'
import { refusal, usePlanWords } from './plan'

/**
 * A life event on the season (a wedding, a trip, a work week): what the athlete adjusts the plan around,
 * never part of a count. Add, edit (only the fields that changed, with the version they were made
 * on) or delete (undo from the toast). One day, or a range with its last day.
 */
const props = defineProps<{ event: LifeEvent | null; kinds: LifeEventKind[]; today: string }>()
const open = defineModel<boolean>('open', { default: false })
const { t } = usePlanWords()
const add = useAddLifeEventMutation()
const patch = usePatchLifeEventMutation()
const del = useDeleteLifeEventMutation()

const title = ref('')
const kind = ref<LifeEventKind>('event')
const day = ref('')
const end = ref('')
const note = ref('')
const error = ref<string | null>(null)
watch(open, (o) => {
  if (!o) return
  const e = props.event
  title.value = e?.title ?? ''
  kind.value = e?.kind ?? 'event'
  day.value = e?.date ?? props.today
  end.value = e?.end_date ?? ''
  note.value = e?.note ?? ''
  error.value = null
})
const kindOptions = computed(() => (props.kinds.length ? props.kinds : (['travel', 'event', 'work', 'other'] as LifeEventKind[])).map((k) => ({ value: k, label: t(`plan.eventKind.${k}`) })))
const ready = computed(() => title.value.trim().length > 0 && /^\d{4}-\d{2}-\d{2}$/.test(day.value) && (!end.value || end.value >= day.value))
const busy = computed(() => add.isPending.value || patch.isPending.value || del.isPending.value)

function problem(e: unknown): string {
  const r = refusal(e)
  if (r.stale) return t('plan.writeError.stale')
  if (r.codes.includes('before_start')) return t('plan.event.beforeStart')
  if (r.codes.includes('too_long')) return t('plan.event.tooLong')
  return t('plan.writeError.write')
}

async function save(): Promise<void> {
  if (!ready.value || busy.value) return
  error.value = null
  const e = props.event
  try {
    if (!e) {
      const r = await add.mutateAsync({ title: title.value.trim(), kind: kind.value, date: day.value, end_date: end.value || null, note: note.value.trim() || null })
      toast({ title: r.status === 'queued' ? t('plan.queued') : t('plan.event.added'), tone: r.status === 'queued' ? 'info' : 'ok' })
    } else {
      const changes: LifeEventPatch = {}
      if (title.value.trim() !== e.title) changes.title = title.value.trim()
      if (kind.value !== e.kind) changes.kind = kind.value
      if (day.value !== e.date) changes.date = day.value
      if ((end.value || null) !== e.end_date) changes.end_date = end.value || null
      if ((note.value.trim() || null) !== e.note) changes.note = note.value.trim() || null
      if (Object.keys(changes).length) {
        const r = await patch.mutateAsync({ id: e.id, patch: { version: e.version, ...changes } })
        toast({ title: r.status === 'queued' ? t('plan.queued') : t('plan.event.saved'), tone: r.status === 'queued' ? 'info' : 'ok' })
      }
    }
    open.value = false
  } catch (err) {
    error.value = problem(err)
  }
}

async function remove(): Promise<void> {
  const e = props.event
  if (!e || busy.value) return
  try {
    await del.mutateAsync({ id: e.id })
  } catch (err) {
    error.value = problem(err)
    return
  }
  open.value = false
  const back = { title: e.title, kind: e.kind, date: e.date, end_date: e.end_date, note: e.note }
  toast({
    title: t('plan.event.removed', { title: e.title }),
    action: { label: t('plan.undo'), run: () => void add.mutateAsync(back).catch(() => toast({ title: t('plan.writeError.write'), tone: 'watch' })) },
  })
}
</script>

<template>
  <MpSheet v-model:open="open" :title="event ? t('plan.event.edit') : t('plan.event.add')" icon="duotone-calendar-dots" tone="time">
    <form class="flex flex-col gap-4" @submit.prevent="save">
      <MpField :label="t('plan.event.title')">
        <MpInput v-model="title" :placeholder="t('plan.event.titlePlaceholder')" maxlength="120" autocomplete="off" enterkeyhint="done" />
      </MpField>
      <MpSegmented v-model="kind" :label="t('plan.event.kind')" :options="kindOptions" block />
      <MpFieldRow>
        <MpField :label="t('plan.event.date')">
          <MpInput v-model="day" type="date" />
        </MpField>
        <MpField :label="t('plan.event.end')" optional>
          <MpInput v-model="end" type="date" :min="day" />
        </MpField>
      </MpFieldRow>
      <MpField :label="t('plan.event.note')" optional>
        <MpInput v-model="note" multiline mono :rows="2" maxlength="500" />
      </MpField>
      <MpAlert v-if="error" tone="watch" variant="compact" :text="error" />
      <button type="submit" hidden />
    </form>
    <template #footer>
      <MpButton v-if="event" variant="ghost" tone="danger" icon="regular-trash" :disabled="busy" @click="remove">{{ t('plan.event.delete') }}</MpButton>
      <MpButton v-else variant="ghost" @click="open = false">{{ t('plan.cancel') }}</MpButton>
      <MpButton variant="primary" icon="regular-check" :disabled="!ready" :loading="add.isPending.value || patch.isPending.value" @click="save">{{ t('plan.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
