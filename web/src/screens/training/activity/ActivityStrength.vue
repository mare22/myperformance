<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useActivityStrengthQuery, useUpdateSessionMutation } from '../../../api/strength'
import { MpBadge, MpButton, MpCard, MpCardNote, MpList, MpRow, MpSkeleton } from '../../../components/ui'
import { num } from '../../../lib/format'
import { toast } from '../../../lib/toast'
import { liftKg, liftName, metricIcon, sessionLine, useStrengthWords } from '../../strength/strength'
import AiSetupSheet from '../../ai/AiSetupSheet.vue'
import ObradiStrip from '../../ai/ObradiStrip.vue'
import { provideObradi, strengthObradiable } from '../../ai/useObradi'

/**
 * The strength block of a gym activity on `/trening/:id` (the watch knows the time and the heart
 * rate; the sets are written here). With a session: each movement and its sets as a lifter says
 * them ("3 × 5 × 80 kg"), a doorway to the session; a sentence waiting to be processed shows as
 * written, with "Obradi" (the coach parses it into sets here: screens/ai/ObradiStrip). Without
 * one: "Upiši vežbe" (-> /snaga/novi?activity=<id>) and the day's standalone
 * sessions that could be this activity, to tie in one tap.
 */
const props = defineProps<{ activityId: number }>()
const { t } = useI18n()
const words = useStrengthWords()
const query = useActivityStrengthQuery(() => props.activityId)
const data = computed(() => query.data.value)
const session = computed(() => data.value?.session ?? null)
const waiting = computed(() => !!session.value && session.value.session.status !== 'parsed')
const lines = computed(() => (session.value?.session.sentence ?? '').split('\n').filter((l) => l.trim() !== ''))
const summary = computed(() => {
  const p = session.value
  if (!p || waiting.value) return undefined
  const parts = [t('strength.count.exercises', { n: p.totals.exercises }, p.totals.exercises), t('strength.count.sets', { n: p.totals.working_sets }, p.totals.working_sets)]
  if (p.totals.tonnage_kg !== null) parts.push(t(p.totals.tonnage_partial ? 'strength.session.kpi.tonnageFloor' : 'strength.session.kpi.tonnage', { kg: liftKg(p.totals.tonnage_kg) }))
  return parts.join(' · ')
})

const obradi = provideObradi()
const canObradi = computed(() => strengthObradiable(session.value?.session))

const link = useUpdateSessionMutation()
async function tie(sessionId: number): Promise<void> {
  try {
    await link.mutateAsync({ id: sessionId, patch: { activity_id: props.activityId } })
    void query.refetch()
  } catch {
    toast({ title: t('strength.logger.writeFailed'), tone: 'watch' })
  }
}
</script>

<template>
  <MpSkeleton v-if="query.isPending.value" shape="card" />
  <MpCard v-else-if="data?.is_gym" :title="t('strength.activity.title')" :window="summary" icon="duotone-barbell" tone="strength">
    <template v-if="waiting" #header-end><MpBadge tone="strength" variant="outline" size="sm">{{ t(`strength.status.${session!.session.status}`) }}</MpBadge></template>
    <template v-if="session">
      <template v-if="waiting">
        <MpCardNote v-for="(line, i) in lines" :key="i" mono>{{ line }}</MpCardNote>
        <MpCardNote>{{ t('strength.activity.pending') }}</MpCardNote>
        <ObradiStrip v-if="canObradi" kind="strength" :item="session!.session" idle />
      </template>
      <MpList v-else-if="session.exercises.length" variant="separated">
        <MpRow
          v-for="ex in session.exercises"
          :key="ex.id"
          :title="liftName(ex)"
          :sub="words.setsText(ex.sets.some((s) => s.kind !== 'warmup') ? ex.sets.filter((s) => s.kind !== 'warmup') : ex.sets, ex.metric !== 'reps') || undefined"
          :icon="metricIcon(ex.metric)"
          tone="strength"
          :trailing="ex.working_sets ? num(ex.working_sets) : undefined"
          :trailing-sub="ex.working_sets ? t('strength.activity.setsShort', { n: ex.working_sets }, ex.working_sets) : undefined"
          :to="{ name: 'strength-session', params: { id: String(session.session.id) } }"
        />
      </MpList>
      <MpCardNote v-else>{{ t('strength.session.noExercises') }}</MpCardNote>
    </template>
    <template v-else>
      <MpCardNote>{{ t('strength.activity.empty') }}</MpCardNote>
      <template v-if="data.candidates.length">
        <MpCardNote>{{ t('strength.activity.candidates', { n: data.candidates.length }, data.candidates.length) }}</MpCardNote>
        <MpList variant="plain">
          <MpRow
            v-for="c in data.candidates"
            :key="c.id"
            as="button"
            :title="sessionLine(c) ?? t(`strength.status.${c.status}`)"
            :sub="[c.time, c.exercises !== null ? t('strength.count.exercises', { n: c.exercises }, c.exercises) : null].filter(Boolean).join(' · ') || undefined"
            icon="regular-link"
            tone="strength"
            :trailing="t('strength.sessionSheet.link')"
            @click="tie(c.id)"
          />
        </MpList>
      </template>
    </template>
    <template #footer>
      <MpButton v-if="session" variant="secondary" icon-end="regular-caret-right" :to="{ name: 'strength-session', params: { id: String(session.session.id) } }">{{ t('strength.activity.open') }}</MpButton>
      <MpButton v-else-if="data.can_log" variant="primary" icon="bold-plus" :to="{ name: 'strength-new', query: { activity: String(activityId) } }">{{ t('strength.activity.log') }}</MpButton>
    </template>
  </MpCard>
  <AiSetupSheet v-model:open="obradi.setupOpen.value" />
</template>
