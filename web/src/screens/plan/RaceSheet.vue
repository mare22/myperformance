<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { planKeys, useAddRaceMutation, useDeleteRaceMutation, usePatchRaceMutation, type Race, type RaceStatus } from '../../api/plans'
import { MpAlert, MpButton, MpField, MpFieldRow, MpInput, MpInputGroup, MpModal, MpSegmented, MpSelect, MpSheet } from '../../components/ui'
import { decimalInput } from '../../lib/format'
import { OutboxRejected } from '../../lib/outbox'
import { RACE_FIELD_OF, RACE_SPORTS, clockParts, parseGoalTime, raceChanges, raceForm, readRaceForm, type RaceField, type RaceForm } from '../../lib/race'
import { toast } from '../../lib/toast'
import { outbox } from '../../lib/useOutbox'
import { refusal, usePlanWords } from './plan'

/**
 * A race, added or edited: name, date and start, sport, status, priority, format (a backyard has
 * a lap and goal laps where a normal race has a goal time), distance in km, climb in m, the goal
 * as h:mm:ss and in words, notes; an edit also shows the race's slug, the name a training plan's
 * `goal_race` calls it by. An empty field is sent as null, never as zero. An edit sends
 * only the fields that changed with the `updated_at` it was made against; when the race changed
 * elsewhere meanwhile the form shows it as it is now. Deleting asks first and says what goes with
 * it; the form steps aside for the question and is back as it was when the answer is no.
 */
const props = defineProps<{ race: Race | null; statuses: RaceStatus[] }>()
const open = defineModel<boolean>('open', { default: false })
const w = usePlanWords()
const { t } = w
const add = useAddRaceMutation()
const patch = usePatchRaceMutation()
const del = useDeleteRaceMutation()
const qc = useQueryClient()

/** The race the form was filled from: the prop, or the newer state a refused edit answered with. */
const base = ref<Race | null>(null)
const form = reactive<RaceForm>(raceForm(null, decimalInput))
let initial: RaceForm = { ...form }
const errors = ref<Partial<Record<RaceField, string>>>({})
/** A refusal that belongs to no field (a stale edit, a write that did not go through). */
const error = ref<string | null>(null)
const removeOpen = ref(false)

function fill(race: Race | null): void {
  base.value = race
  Object.assign(form, raceForm(race, decimalInput))
  initial = { ...form }
  errors.value = {}
  error.value = null
}
watch(open, (o) => {
  if (o) fill(props.race)
  else removeOpen.value = false
})

// a field that is typed in again is no longer marked
watch(
  () => ({ ...form }),
  (now, was) => {
    for (const field of Object.keys(now) as RaceField[]) {
      if (now[field] !== was[field] && errors.value[field]) delete errors.value[field]
    }
  },
)
const formEl = ref<HTMLFormElement | null>(null)
/** Bring the first marked field into view: on a phone it may be above what the sheet shows. */
function showFirstError(): void {
  void nextTick(() => formEl.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus())
}

/** One line above the buttons: the refusal, or that marked fields wait further up. */
const notice = computed(() => error.value ?? (Object.keys(errors.value).length ? t('plan.raceForm.error.check') : null))
const backyard = computed(() => form.format === 'backyard')
const busy = computed(() => add.isPending.value || patch.isPending.value || del.isPending.value)

const sportOptions = computed(() => {
  const known: string[] = [...RACE_SPORTS]
  if (form.sport && !known.includes(form.sport)) known.push(form.sport)
  return [{ value: '', label: t('plan.raceForm.sportNone') }, ...known.map((s) => ({ value: s, label: w.sport(s) }))]
})
const statusOptions = computed(() =>
  (props.statuses.length ? props.statuses : (['planned', 'done', 'dnf', 'dns', 'cancelled'] as RaceStatus[])).map((s) => ({ value: s, label: t(`plan.raceForm.statusOpt.${s}`) })),
)
const priorityOptions = computed(() => [
  { value: '' as const, label: t('plan.raceForm.priorityNone') },
  ...(['A', 'B', 'C'] as const).map((p) => ({ value: p, label: p })),
])
const formatOptions = computed(() => [
  { value: '' as const, label: t('plan.raceForm.formatNormal') },
  { value: 'backyard' as const, label: t('plan.raceForm.formatBackyard') },
])
/** What the typed goal time was read as, in words: "3:30" is three and a half minutes, not hours. */
const goalHint = computed(() => {
  const s = parseGoalTime(form.goalTime)
  return s !== null && s > 0 ? t('plan.raceForm.goalTimeRead', clockParts(s)) : t('plan.raceForm.goalTimeHint')
})

function fieldMessage(field: RaceField, code: string): string {
  if (code === 'max') return t(field === 'name' || field === 'goalNote' || field === 'notes' ? 'plan.raceForm.error.tooLong' : 'plan.raceForm.error.tooBig')
  if (field === 'name' && code === 'taken') return t('plan.raceForm.error.taken')
  return t(`plan.raceForm.error.${field}`)
}

/**
 * A refusal on screen: per field where the API named one, else one line; a stale edit reloads the
 * form, and a race that is gone closes it. The refused write is shown here, so the outbox need
 * not keep it; what the lists hold may be as old as the form was, so they are read again.
 */
function refused(e: unknown): void {
  const r = refusal(e)
  if (e instanceof OutboxRejected) void outbox().discard(e.entry.id)
  void qc.invalidateQueries({ queryKey: planKeys.all })
  if (e instanceof OutboxRejected && e.error.status === 404) {
    toast({ title: t('plan.raceForm.error.gone'), tone: 'info' })
    open.value = false
    return
  }
  const current = e instanceof OutboxRejected ? (e.error.data as { current?: Race } | undefined)?.current : undefined
  if (r.stale) {
    if (current) fill(current)
    error.value = t('plan.raceForm.error.stale')
    return
  }
  const out: Partial<Record<RaceField, string>> = {}
  for (const [key, codes] of Object.entries(r.fields)) {
    const field = RACE_FIELD_OF[key]
    if (field) out[field] = fieldMessage(field, codes[0] ?? '')
  }
  errors.value = out
  error.value = Object.keys(out).length ? null : t('plan.writeError.write')
  showFirstError()
}

async function save(): Promise<void> {
  if (busy.value) return
  const read = readRaceForm(form)
  errors.value = Object.fromEntries(Object.keys(read.errors).map((f) => [f, t(`plan.raceForm.error.${f}`)]))
  error.value = null
  if (Object.keys(read.errors).length) return showFirstError()
  const race = base.value
  try {
    if (!race) {
      const r = await add.mutateAsync(read.body)
      const done = r.status === 'sent' && r.data.replayed ? t('plan.raceForm.exists') : t('plan.raceForm.added')
      toast({ title: r.status === 'queued' ? t('plan.queued') : done, tone: r.status === 'queued' ? 'info' : 'ok' })
    } else {
      const changes = raceChanges(form, initial, read.body)
      if (Object.keys(changes).length) {
        const r = await patch.mutateAsync({ id: race.id, patch: { updated_at: race.updated_at, ...changes }, label: read.body.name })
        toast({ title: r.status === 'queued' ? t('plan.queued') : t('plan.raceForm.saved'), tone: r.status === 'queued' ? 'info' : 'ok' })
      }
    }
    open.value = false
  } catch (e) {
    refused(e)
  }
}

async function remove(): Promise<void> {
  const race = base.value
  if (!race || busy.value) return
  try {
    const r = await del.mutateAsync({ id: race.id, label: race.name })
    toast({ title: r.status === 'queued' ? t('plan.queued') : t('plan.raceForm.removed', { name: race.name }), tone: r.status === 'queued' ? 'info' : 'ok' })
    open.value = false
  } catch (e) {
    removeOpen.value = false
    refused(e)
  }
}
</script>

<template>
  <MpSheet :open="open && !removeOpen" :title="race ? t('plan.raceForm.edit') : t('plan.raceForm.add')" icon="duotone-flag-checkered" tone="prediction" @update:open="open = $event">
    <form ref="formEl" class="flex flex-col gap-4" novalidate @submit.prevent="save">
      <MpField :label="t('plan.raceForm.name')" :hint="base ? t('plan.raceForm.slug', { slug: base.slug }) : undefined" :error="errors.name">
        <MpInput v-model="form.name" :placeholder="t('plan.raceForm.namePlaceholder')" maxlength="255" autocomplete="off" enterkeyhint="done" />
      </MpField>
      <MpFieldRow>
        <MpField :label="t('plan.raceForm.date')" :error="errors.date">
          <MpInput v-model="form.date" type="date" />
        </MpField>
        <MpField :label="t('plan.raceForm.start')" optional :error="errors.startTime">
          <MpInput v-model="form.startTime" type="time" step="60" />
        </MpField>
      </MpFieldRow>
      <MpFieldRow>
        <MpField :label="t('plan.raceForm.sport')" optional :error="errors.sport">
          <MpSelect v-model="form.sport" :options="sportOptions" />
        </MpField>
        <MpField :label="t('plan.raceForm.status')" :error="errors.status">
          <MpSelect v-model="form.status" :options="statusOptions" />
        </MpField>
      </MpFieldRow>
      <MpField :label="t('plan.raceForm.priority')" label-tag="span" :hint="t('plan.raceForm.priorityHint')" :error="errors.priority">
        <MpSegmented v-model="form.priority" :label="t('plan.raceForm.priority')" :options="priorityOptions" block />
      </MpField>
      <MpField :label="t('plan.raceForm.format')" label-tag="span" :hint="backyard ? t('plan.raceForm.formatHint') : undefined" :error="errors.format">
        <MpSegmented v-model="form.format" :label="t('plan.raceForm.format')" :options="formatOptions" block />
      </MpField>
      <MpFieldRow>
        <MpField :label="t('plan.raceForm.distance')" optional :error="errors.distanceKm">
          <MpInputGroup unit="km"><MpInput v-model="form.distanceKm" num inputmode="decimal" autocomplete="off" /></MpInputGroup>
        </MpField>
        <MpField :label="t('plan.raceForm.climb')" optional :error="errors.climbM">
          <MpInputGroup unit="m"><MpInput v-model="form.climbM" num inputmode="decimal" autocomplete="off" /></MpInputGroup>
        </MpField>
      </MpFieldRow>
      <MpFieldRow v-if="backyard">
        <MpField :label="t('plan.raceForm.lap')" optional :error="errors.lapKm">
          <MpInputGroup unit="km"><MpInput v-model="form.lapKm" num inputmode="decimal" autocomplete="off" /></MpInputGroup>
        </MpField>
        <MpField :label="t('plan.raceForm.goalLaps')" optional :error="errors.goalLaps">
          <MpInput v-model="form.goalLaps" num inputmode="numeric" autocomplete="off" />
        </MpField>
      </MpFieldRow>
      <MpField v-else :label="t('plan.raceForm.goalTime')" optional :hint="goalHint" :error="errors.goalTime">
        <MpInput v-model="form.goalTime" num placeholder="1:37:30" autocomplete="off" />
      </MpField>
      <MpField :label="t('plan.raceForm.goalNote')" optional :error="errors.goalNote">
        <MpInput v-model="form.goalNote" :placeholder="t('plan.raceForm.goalNotePlaceholder')" maxlength="2000" autocomplete="off" />
      </MpField>
      <MpField :label="t('plan.raceForm.notes')" optional :error="errors.notes">
        <MpInput v-model="form.notes" multiline mono :rows="3" maxlength="5000" />
      </MpField>
      <MpAlert v-if="notice" tone="watch" variant="compact" :text="notice" />
      <button type="submit" hidden />
    </form>
    <template #footer>
      <MpButton v-if="race" variant="ghost" tone="danger" icon="regular-trash" :disabled="busy" @click="removeOpen = true">{{ t('plan.raceForm.delete') }}</MpButton>
      <MpButton v-else variant="ghost" @click="open = false">{{ t('plan.cancel') }}</MpButton>
      <MpButton variant="primary" icon="regular-check" :disabled="busy" :loading="add.isPending.value || patch.isPending.value" @click="save">{{ t('plan.save') }}</MpButton>
    </template>
  </MpSheet>

  <MpModal v-model:open="removeOpen" variant="confirm" size="sm" icon="duotone-trash" tone="danger" :title="t('plan.raceForm.remove.title', { name: base?.name ?? '' })">
    <div class="flex flex-col gap-2">
      <p>{{ t('plan.raceForm.remove.text') }}</p>
      <p v-for="p in base?.plans ?? []" :key="p.id">{{ t('plan.raceForm.remove.plan', { title: p.title }) }}</p>
      <p v-if="base?.result_activity_id">{{ t('plan.raceForm.remove.result') }}</p>
    </div>
    <template #footer>
      <MpButton :disabled="del.isPending.value" @click="removeOpen = false">{{ t('plan.cancel') }}</MpButton>
      <MpButton variant="danger" :loading="del.isPending.value" @click="remove">{{ t('plan.raceForm.remove.confirm') }}</MpButton>
    </template>
  </MpModal>
</template>
