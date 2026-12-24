<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  useActivityStrengthQuery,
  useStrengthSessionQuery,
  useStrengthSessionsQuery,
  type MovementHit,
  type SessionExercise,
  type SessionPayload,
  type SessionRow,
} from '../../../api/strength'
import { MpBadge, MpButton, MpCard, MpCardNote, MpList, MpRow, MpSkeletonRow } from '../../../components/ui'
import { dateWeekday, duration } from '../../../lib/format'
import { liftDate, liftName, sessionLine } from '../strength'
import SentenceCard from './SentenceCard.vue'

/**
 * A session not written yet (`/snaga/novi?date=&activity=`): nothing is saved until the first
 * exercise is picked (no empty sessions). The fewest taps: "Dodaj vežbu", or repeat one of the
 * last two sessions (its movements come back with that day's sets as the greyed "prošli put"
 * rows), or "Napiši rečenicu" (saved verbatim, waiting to be processed). For a watch activity it
 * names the activity, and offers the day's standalone sessions to tie to it instead. Under them
 * the latest sessions, each a link: the way back to one logged without the watch (the feed lists
 * watch activities only) or still waiting to be processed.
 */
const props = defineProps<{
  day: string
  activityId: number | null
  busy?: boolean
  /** `main`: how to log it; `aside`: repeat a session, the watch activity, the latest sessions (the side column from 1024 px) */
  part: 'main' | 'aside'
}>()
const emit = defineEmits<{ add: []; repeat: [payload: SessionPayload, movements: MovementHit[]]; sentence: [text: string]; link: [sessionId: number] }>()
const { t } = useI18n()

const writing = ref(false)
const activityQuery = useActivityStrengthQuery(() => props.activityId, () => !!props.activityId)
const activity = computed(() => activityQuery.data.value?.activity ?? null)
const candidates = computed(() => activityQuery.data.value?.candidates ?? [])

// the last two different sessions with sets (A/B days), to repeat in one tap
const list = useStrengthSessionsQuery(() => ({ status: 'parsed', limit: 10 }))
const picks = computed(() => {
  const out: number[] = []
  const seen = new Set<string>()
  for (const s of list.data.value?.sessions ?? []) {
    if (!s.exercises || !s.working_sets || !s.names.length) continue
    const sig = [...s.names].sort().join('|')
    if (seen.has(sig)) continue
    seen.add(sig)
    out.push(s.id)
    if (out.length === 2) break
  }
  return out
})
const first = useStrengthSessionQuery(() => picks.value[0] ?? null)
const second = useStrengthSessionQuery(() => picks.value[1] ?? null)
const repeats = computed(() => [first.data.value, second.data.value].filter((p): p is SessionPayload => !!p && p.exercises.length > 0))
const repeatsLoading = computed(() => list.isPending.value || (picks.value.length > 0 && first.isPending.value))

/** A line of an earlier session as a picked movement whose "last time" is that session's sets. */
function asHit(ex: SessionExercise, p: SessionPayload): MovementHit {
  return {
    ref: ex.ref ?? '',
    user_exercise_id: ex.user_exercise_id,
    exercise_id: ex.exercise_id,
    name: ex.name,
    name_sr: ex.name_sr,
    aliases: [],
    metric: ex.metric,
    pattern: ex.pattern,
    equipment: ex.equipment,
    primary_muscles: ex.primary_muscles,
    secondary_muscles: ex.secondary_muscles,
    in_book: true,
    key_lift: ex.key_lift,
    sessions: 1,
    last_date: p.session.local_date,
    has_tested_max: false,
    matched: null,
    last: { session_id: p.session.id, local_date: p.session.local_date, sets: ex.sets },
  }
}
function repeat(p: SessionPayload): void {
  emit('repeat', p, p.exercises.map((e) => asHit(e, p)))
}
const repeatTitle = (p: SessionPayload) => p.exercises.map((e) => liftName(e)).join(', ')
const repeatSub = (p: SessionPayload) => t('strength.new.repeatSub', { date: liftDate(p.session.local_date), n: p.totals.working_sets }, p.totals.working_sets)

// the latest sessions of any status, to open
const recent = useStrengthSessionsQuery(() => ({ limit: 5 }))
const recentRows = computed(() => recent.data.value?.sessions ?? [])
const recentTitle = (r: SessionRow) => sessionLine(r) ?? (r.status === 'parsed' ? t('strength.session.noExercises') : t(`strength.status.${r.status}`))
function recentSub(r: SessionRow): string {
  const parts = [r.local_date ? dateWeekday(r.local_date) : null]
  if (r.working_sets !== null) parts.push(t('strength.count.sets', { n: r.working_sets }, r.working_sets))
  parts.push(r.activity ? [t('strength.new.recentWatch'), r.activity.moving_time_s ? duration(r.activity.moving_time_s) : null].filter(Boolean).join(' ') : t('strength.new.recentStandalone'))
  return parts.filter(Boolean).join(' · ')
}
</script>

<template>
  <template v-if="part === 'main'">
    <MpCard :title="t('strength.new.cardTitle')" :window="liftDate(day)" icon="duotone-barbell" tone="strength" variant="tone">
      <MpCardNote>{{ t('strength.new.lead') }}</MpCardNote>
      <div class="grid gap-2">
        <MpButton variant="primary" size="lg" icon="bold-plus" :loading="busy" block @click="emit('add')">{{ t('strength.new.addExercise') }}</MpButton>
        <MpButton variant="secondary" size="lg" icon="regular-pencil-line" block :pressed="writing" @click="writing = !writing">{{ t('strength.new.writeSentence') }}</MpButton>
      </div>
    </MpCard>
    <SentenceCard v-if="writing" :session="null" :busy="busy" @save="(text) => emit('sentence', text)" @cancel="writing = false" />
  </template>

  <template v-else>
    <MpCard v-if="activityId" :title="t('strength.new.forActivity')" icon="duotone-heartbeat" tone="hr" size="sm">
      <MpList variant="plain">
        <MpRow
          :title="activity?.name || t('strength.sessionSheet.watchActivity')"
          :sub="activity ? [liftDate(activity.local_date), activity.start_time, activity.moving_time_s ? duration(activity.moving_time_s) : null].filter(Boolean).join(' · ') : undefined"
          :to="{ name: 'activity', params: { id: activityId } }"
        />
      </MpList>
      <template v-if="candidates.length">
        <MpCardNote>{{ t('strength.new.candidates', { n: candidates.length }, candidates.length) }}</MpCardNote>
        <MpList variant="plain">
          <MpRow
            v-for="c in candidates"
            :key="c.id"
            as="button"
            :title="sessionLine(c) ?? t(`strength.status.${c.status}`)"
            :sub="[liftDate(c.local_date), c.time].filter(Boolean).join(' · ')"
            icon="regular-link"
            tone="strength"
            :trailing="t('strength.sessionSheet.link')"
            @click="emit('link', c.id)"
          />
        </MpList>
      </template>
    </MpCard>

    <MpCard :title="t('strength.new.repeatTitle')" icon="regular-arrow-clockwise" tone="strength">
      <div v-if="repeatsLoading" class="flex flex-col gap-2" aria-busy="true"><MpSkeletonRow /><MpSkeletonRow /></div>
      <MpList v-else-if="repeats.length" variant="plain">
        <MpRow v-for="p in repeats" :key="p.session.id" as="button" :title="repeatTitle(p)" :sub="repeatSub(p)" icon="duotone-barbell" tone="strength" @click="repeat(p)" />
      </MpList>
      <MpCardNote v-else>{{ t('strength.new.repeatEmpty') }}</MpCardNote>
    </MpCard>

    <MpCard v-if="recentRows.length" :title="t('strength.new.recentTitle')" icon="duotone-list-plus" tone="strength">
      <MpList variant="plain">
        <MpRow v-for="r in recentRows" :key="r.id" :title="recentTitle(r)" :sub="recentSub(r)" icon="duotone-barbell" tone="strength" :to="{ name: 'strength-session', params: { id: String(r.id) } }">
          <template v-if="r.status !== 'parsed'" #trailing><MpBadge tone="strength" variant="outline" size="sm">{{ t(`strength.status.${r.status}`) }}</MpBadge></template>
        </MpRow>
      </MpList>
    </MpCard>
  </template>
</template>
