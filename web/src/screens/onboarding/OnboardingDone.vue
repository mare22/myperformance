<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AiSettingsPayload } from '../../api/ai'
import type { AboutPayload, NutritionGoalPayload, TrainingProfilePayload } from '../../api/profile'
import type { SourcesStatus } from '../../api/sources'
import { MpAlert, MpButton, MpCard, MpSkeleton, MpWizard, MpWizardList } from '../../components/ui'
import { num } from '../../lib/format'
import { coachState, STEP_LOOK, STEPS, type StepKey } from './steps'

/**
 * The last screen of the first-run setup: what is set and what was skipped, read from what the
 * server has on file (never from what the steps remember), so it is as true after a reload or
 * for somebody who set things up in Podešavanja. A step whose data did not arrive says nothing.
 * The heart-rate step is saved once the account has a zone set (`zones.hr.valid_from`; a maximum
 * without zones is not one) and the goal step once it has a goal (`goal`): the API sends null for
 * both until something was written, so a step that was skipped reads as skipped.
 * The coach is connected only on a credential Claude has answered on; one merely on file is saved.
 * "Otvori aplikaciju" (`leave`): the shell marks the setup done and opens Danas.
 */
const props = defineProps<{
  profile: TrainingProfilePayload | undefined
  goal: NutritionGoalPayload | undefined
  sources: SourcesStatus | undefined
  ai: AiSettingsPayload | undefined
  about: AboutPayload | undefined
  loading: boolean
  leaving: boolean
  error: string
}>()
defineEmits<{ leave: [] }>()
const { t } = useI18n()

type Status = { label: string; tone?: 'ok' | 'info' }
type Outcome = { status?: Status; sub?: string; progress?: number | null }

const saved = (yes: boolean): Outcome => ({ status: yes ? { label: t('onboarding.done.saved'), tone: 'ok' } : { label: t('onboarding.done.skipped') } })

function coachOutcome(ai: AiSettingsPayload): Outcome {
  const state = coachState(ai)
  return state === 'connected' ? { status: { label: t('onboarding.done.coachConnected'), tone: 'ok' } } : saved(state === 'saved')
}

/** The connected source: connected, or still bringing the history in (how much of it is here). */
function sourceOutcome(sources: SourcesStatus): Outcome {
  const source = sources.providers.garmin.connected ? sources.providers.garmin : sources.providers.strava.connected ? sources.providers.strava : null
  if (!source) return { status: { label: t('onboarding.done.skipped') } }
  const owed = source.pending ? source.pending.details + source.pending.streams : 0
  const first = source.account?.last_synced_at == null
  if (owed === 0 && !first && source.last_run?.status !== 'running') return { status: { label: t('onboarding.done.sourceConnected'), tone: 'ok' } }
  // activities first, then their recordings: count the part that is still coming
  const part = source.pending && source.backfill ? (source.pending.details > 0 ? { total: source.backfill.activities, left: source.pending.details } : { total: source.backfill.streams, left: source.pending.streams }) : null
  const importing: Outcome = { status: { label: t('onboarding.done.importing'), tone: 'info' }, progress: null }
  if (!part || part.total <= 0) return importing
  const done = Math.max(0, part.total - part.left)
  return { ...importing, sub: t('onboarding.done.arrived', { done: num(done), total: num(part.total) }), progress: done / part.total }
}

const outcomes = computed<Record<StepKey, Outcome>>(() => {
  const anchors = props.profile?.anchors
  return {
    profile: anchors ? saved(anchors.sex !== null || anchors.birthdate !== null || anchors.height_cm !== null || anchors.weight_kg !== null) : {},
    zones: props.profile ? saved(props.profile.zones.hr.valid_from !== null) : {},
    goal: props.goal ? saved(props.goal.goal !== null) : {},
    source: props.sources ? sourceOutcome(props.sources) : {},
    coach: props.ai ? coachOutcome(props.ai) : {},
    about: props.about ? saved(props.about.text.trim() !== '') : {},
  }
})
const rows = computed(() => STEPS.map((key) => ({ key, title: t(`onboarding.steps.${key}.name`), ...STEP_LOOK[key], ...outcomes.value[key] })))
</script>

<template>
  <MpWizard variant="cover" check :title="t('onboarding.done.title')">
    <div v-if="loading" aria-busy="true"><MpSkeleton shape="card" /></div>
    <MpCard v-else><MpWizardList :items="rows" /></MpCard>
    <MpAlert v-if="error" tone="watch" variant="compact" :text="error" />
    <template #foot>
      <MpButton variant="primary" size="lg" :loading="leaving" :disabled="leaving" @click="$emit('leave')">{{ t('onboarding.done.open') }}</MpButton>
    </template>
  </MpWizard>
</template>
