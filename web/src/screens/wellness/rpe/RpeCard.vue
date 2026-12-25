<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { usePutRpeMutation, useRpeQuery, type RpePayload } from '../../../api/wellness'
import { trainingKeys } from '../../../api/training/queries'
import { MpBadge, MpButton, MpCard, MpKpi, MpKpiGrid, MpSkeleton, MpStatus } from '../../../components/ui'
import { num, time } from '../../../lib/format'
import { OutboxRejected } from '../../../lib/outbox'
import { outbox } from '../../../lib/useOutbox'
import { takeRating } from '../carry'
import RpeFields from './RpeFields.vue'

/**
 * "Kako je bilo?" on an activity (GET/PUT /wellness/rpe/{activity}): the session's effort on the
 * Borg CR10 scale with its words, a note, and the load the rating gives (sRPE = RPE x minutes,
 * the server's number, arbitrary units). Strava's perceived exertion is shown as the number in
 * force until the athlete rates it themselves (the badge says where it came from). Save sends only
 * what changed, with the debrief's version, through the outbox. A rating entered in Za upis and left
 * unsaved on the way here to type the gym session's exercises is taken over, still unsaved.
 */
const props = defineProps<{ activityId: number }>()
const { t } = useI18n()
const qc = useQueryClient()
const query = useRpeQuery(() => props.activityId)
const put = usePutRpeMutation()
const data = computed<RpePayload | null>(() => query.data.value ?? null)
const rating = computed(() => data.value?.rating ?? null)

const rpe = ref<number | null>(null)
const note = ref('')
const base = ref<{ rpe: number | null; note: string }>({ rpe: null, note: '' })
const seededFor = ref<RpePayload | null>(null)
const dirty = computed(() => rpe.value !== base.value.rpe || note.value.trim() !== base.value.note.trim())

watch(
  data,
  (p) => {
    if (!p || p === seededFor.value) return
    if (seededFor.value?.activity.id === p.activity.id && dirty.value) return
    rpe.value = p.rating.rpe === null ? null : Math.round(p.rating.rpe)
    note.value = p.rating.note ?? ''
    base.value = { rpe: rpe.value, note: note.value }
    seededFor.value = p
    const carried = takeRating(p.activity.id)
    if (carried?.rpe !== undefined) rpe.value = carried.rpe
    if (carried?.note !== undefined) note.value = carried.note
  },
  { immediate: true },
)

const saving = ref(false)
const outcome = ref<'sent' | 'queued' | 'failed' | 'conflict' | null>(null)
const savedAt = ref<number | null>(null)
const error = ref<string | undefined>(undefined)

async function save(): Promise<void> {
  if (!dirty.value || saving.value) return
  const patch: { rpe?: number | null; note?: string | null; version?: number } = {}
  if (rpe.value !== base.value.rpe) patch.rpe = rpe.value
  if (note.value.trim() !== base.value.note.trim()) patch.note = note.value.trim() || null
  if (rating.value?.version) patch.version = rating.value.version
  saving.value = true
  error.value = undefined
  const sent = { rpe: rpe.value, note: note.value }
  try {
    const r = await put.mutateAsync({ activityId: props.activityId, patch })
    base.value = sent
    outcome.value = r.status
    savedAt.value = Date.now()
    if (r.status === 'sent') seededFor.value = r.data
    // the activity's own payload carries the rating too (the day card, sRPE)
    void qc.invalidateQueries({ queryKey: trainingKeys.activity(props.activityId) })
  } catch (e) {
    if (e instanceof OutboxRejected) {
      void outbox().discard(e.entry.id)
      if (e.error.status === 409) {
        outcome.value = 'conflict'
        await query.refetch()
        return
      }
      error.value = t('wellness.rpe.refused')
    }
    outcome.value = 'failed'
  } finally {
    saving.value = false
  }
}

const status = computed<{ text: string; tone?: 'ok' | 'info' | 'watch' } | null>(() => {
  if (outcome.value === 'conflict' && dirty.value) return { text: t('wellness.rpe.conflict'), tone: 'watch' }
  if (outcome.value === 'failed' && dirty.value) return { text: t('wellness.rpe.failed'), tone: 'watch' }
  if (dirty.value) return null
  if (outcome.value === 'queued') return { text: t('wellness.status.queued'), tone: 'info' }
  if (outcome.value === 'sent' && savedAt.value) return { text: t('wellness.status.saved', { time: time(new Date(savedAt.value)) }), tone: 'ok' }
  return null
})
</script>

<template>
  <MpSkeleton v-if="query.isPending.value" shape="card" />
  <MpCard v-else-if="data" :title="t('wellness.rpe.title')" :window="t('screens.activity.rpe.scale')" icon="duotone-lightning" tone="fatigue">
    <template v-if="rating?.source && !dirty" #header-end>
      <MpBadge size="sm" variant="outline">{{ t(`wellness.rpe.sources.${rating.source}`) }}</MpBadge>
    </template>
    <RpeFields v-model:rpe="rpe" v-model:note="note" :error="error" />
    <MpKpiGrid v-if="rating && rating.srpe_load !== null && !dirty" :cols="2">
      <MpKpi size="sm" tone="fatigue" :label="t('screens.activity.rpe.srpe')" :value="num(rating.srpe_load)" :sub="t('wellness.rpe.srpeHow')" />
    </MpKpiGrid>
    <template v-if="dirty || status" #footer>
      <div class="flex flex-wrap items-center justify-between gap-2 w-full">
        <MpStatus v-if="status" :tone="status.tone">{{ status.text }}</MpStatus>
        <MpButton v-if="dirty" variant="primary" icon="bold-check" class="ml-auto" :loading="saving" @click="save">{{ t('wellness.save') }}</MpButton>
      </div>
    </template>
  </MpCard>
</template>
