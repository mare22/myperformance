<script setup lang="ts">
import { computed, ref } from 'vue'
import { usePatchPlanSessionMutation, type PlanSession } from '../../api/plans'
import { useActivitiesQuery } from '../../api/training'
import { MpAlert, MpButton, MpEmpty, MpLoading, MpOption, MpSheet } from '../../components/ui'
import { dateWeekday, distance, duration } from '../../lib/format'
import { sportIcon, sportTone } from '../../lib/sport'
import { toast } from '../../lib/toast'
import { capital, refusal, shiftDays, usePlanWords } from './plan'

/**
 * Link a session to one of the athlete's activities by hand (the explicit link wins over every automatic
 * match): the activities from two days before the session to the end of its window, newest first.
 * Mounted only while open, so the list is read only then.
 */
const props = defineProps<{ session: PlanSession; today: string }>()
const open = defineModel<boolean>('open', { default: false })
const w = usePlanWords()
const { t } = w
const patch = usePatchPlanSessionMutation()

const end = computed(() => {
  const last = shiftDays(props.session.date_end ?? props.session.date, Math.max(1, props.session.flex_days))
  return last < props.today ? last : props.today
})
const query = useActivitiesQuery(() => ({ start: shiftDays(props.session.date, -2), end: end.value, sport: 'all', limit: 40, shapes: false, sort: 'date', dir: 'desc' }))
const rows = computed(() =>
  (query.data.value?.activities ?? []).map((a) => ({
    id: a.id,
    title: a.name ?? w.sport(a.sport_type),
    sub: [capital(dateWeekday(a.local_date)), a.distance_m !== null ? `${distance(a.distance_m)} km` : null, duration(a.moving_time_s)].filter(Boolean).join(' · '),
    icon: sportIcon(a.sport_type),
    tone: sportTone(a.sport_type),
  })),
)
const picked = ref<number | null>(null)
const error = ref<string | null>(null)

async function save(): Promise<void> {
  if (!picked.value || patch.isPending.value) return
  error.value = null
  try {
    const r = await patch.mutateAsync({ id: props.session.id, patch: { version: props.session.version, activity_id: picked.value }, label: w.title(props.session) })
    toast({ title: r.status === 'queued' ? t('plan.queued') : t('plan.link.done'), tone: r.status === 'queued' ? 'info' : 'ok' })
    open.value = false
  } catch (e) {
    const r = refusal(e)
    error.value = r.stale ? t('plan.writeError.stale') : r.codes.includes('linked_elsewhere') ? t('plan.writeError.linked_elsewhere') : r.codes.includes('rest_session') ? t('plan.writeError.rest_session') : t('plan.writeError.write')
  }
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('plan.link.title')" :subtitle="w.title(session)" icon="duotone-plugs-connected" tone="volume">
    <div class="flex flex-col gap-3">
      <MpLoading v-if="query.isPending.value" :text="t('plan.loading')" />
      <MpEmpty v-else-if="!rows.length" size="sm" variant="dashed" icon="duotone-person-simple-run" tone="run" :title="t('plan.link.none')" />
      <div v-else class="flex flex-col gap-2" role="radiogroup" :aria-label="t('plan.link.title')">
        <MpOption v-for="a in rows" :key="a.id" v-model="picked" name="plan-link" :value="a.id" :title="a.title" :sub="a.sub" :icon="a.icon" :tone="a.tone" />
      </div>
      <MpAlert v-if="error" tone="watch" variant="compact" :text="error" />
    </div>
    <template #footer>
      <MpButton variant="ghost" @click="open = false">{{ t('plan.cancel') }}</MpButton>
      <MpButton variant="primary" icon="regular-link" :disabled="!picked" :loading="patch.isPending.value" @click="save">{{ t('plan.link.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
