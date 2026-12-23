<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { usePatchPlanSessionMutation, type PlanSession, type PlanWeek, type PlanWeekSummary } from '../../api/plans'
import { MpAlert, MpButton, MpOption, MpSheet } from '../../components/ui'
import { dateWeekday } from '../../lib/format'
import { toast } from '../../lib/toast'
import { capital, isRest, refusal, shiftDays, usePlanWords } from './plan'

/**
 * Move a session to another day of its week, or of the next one (today or later: a day that is over
 * is never rewritten). Each day says what the plan already has on it; the first move keeps the date first
 * planned, so the session then reads "moved". Sends only the date and the version it was made on.
 */
const props = defineProps<{ session: PlanSession | null; week: PlanWeek | null; next: PlanWeekSummary | null; today: string }>()
const open = defineModel<boolean>('open', { default: false })
const w = usePlanWords()
const { t } = w
const patch = usePatchPlanSessionMutation()

const target = ref<string | null>(null)
const error = ref<string | null>(null)
watch(open, (o) => {
  if (!o) return
  target.value = null
  error.value = null
})

const days = computed(() => {
  const s = props.session
  const wk = props.week
  if (!s || !wk) return []
  const byId = new Map(wk.sessions.map((x) => [x.id, x]))
  const here = wk.days
    .filter((d) => d.date >= props.today)
    .map((d) => {
      const others = d.session_ids.map((id) => byId.get(id)).filter((x): x is PlanSession => !!x && x.id !== s.id && !isRest(x))
      return {
        value: d.date,
        title: capital(dateWeekday(d.date)),
        sub: d.date === s.date ? t('plan.move.here') : others.length ? others.map((x) => w.title(x)).join(' · ') : t('plan.move.free'),
        disabled: d.date === s.date,
      }
    })
  // the next week too (a Sunday session can still go to Monday); its days say only which week they are in
  const nx = props.next
  const later = nx
    ? Array.from({ length: 7 }, (_, i) => shiftDays(nx.start_date, i))
        .filter((d) => d >= props.today && d <= nx.end_date)
        .map((d) => ({ value: d, title: capital(dateWeekday(d)), sub: t('plan.move.nextWeek', { n: nx.week_index }), disabled: d === s.date }))
    : []
  return [...here, ...later]
})

async function save(): Promise<void> {
  const s = props.session
  if (!s || !target.value || patch.isPending.value) return
  error.value = null
  try {
    const r = await patch.mutateAsync({ id: s.id, patch: { version: s.version, date: target.value }, label: w.title(s) })
    toast({ title: r.status === 'queued' ? t('plan.queued') : t('plan.move.done', { day: capital(dateWeekday(target.value)) }), tone: r.status === 'queued' ? 'info' : 'ok' })
    open.value = false
  } catch (e) {
    const r = refusal(e)
    error.value = r.stale ? t('plan.writeError.stale') : r.codes.includes('day_is_over') ? t('plan.writeError.day_is_over') : r.codes.includes('no_week') ? t('plan.writeError.no_week') : t('plan.writeError.write')
  }
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('plan.move.title')" :subtitle="session ? w.title(session) : undefined" icon="duotone-arrows-left-right" tone="info">
    <div class="flex flex-col gap-3">
      <div v-if="days.length" class="flex flex-col gap-2" role="radiogroup" :aria-label="t('plan.move.title')">
        <MpOption v-for="d in days" :key="d.value" v-model="target" name="plan-move-day" :value="d.value" :title="d.title" :sub="d.sub" :disabled="d.disabled" />
      </div>
      <MpAlert v-else tone="info" variant="compact" :text="t('plan.move.none')" />
      <MpAlert v-if="error" tone="watch" variant="compact" :text="error" />
    </div>
    <template #footer>
      <MpButton variant="ghost" @click="open = false">{{ t('plan.cancel') }}</MpButton>
      <MpButton variant="primary" icon="regular-arrows-horizontal" :disabled="!target" :loading="patch.isPending.value" @click="save">{{ t('plan.move.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
