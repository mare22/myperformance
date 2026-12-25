<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { keptSentence, useActivityStrengthQuery, useCreateSessionMutation, useUpdateSessionMutation } from '../../../api/strength'
import { MpBadge, MpButton, MpCard, MpCardNote, MpField, MpInput, MpList, MpRow, MpSkeleton, MpStatus } from '../../../components/ui'
import { num } from '../../../lib/format'
import { OutboxRejected } from '../../../lib/outbox'
import { toast } from '../../../lib/toast'
import { outbox, useOutbox } from '../../../lib/useOutbox'
import { liftKg, liftName, metricIcon, sessionLine, useStrengthWords } from '../../strength/strength'
import AiSetupSheet from '../../ai/AiSetupSheet.vue'
import ObradiStrip from '../../ai/ObradiStrip.vue'
import { provideObradi, strengthObradiable } from '../../ai/useObradi'

/**
 * The strength block of a gym activity on `/trening/:id` (the watch knows the time and the heart
 * rate; what was lifted is written here, as a sentence).
 * - Without a session: a text area and "Sačuvaj rečenicu" - the sentence is stored exactly as
 *   written and waits to be processed - and the day's sessions without an activity that could be
 *   this one, to tie in one tap.
 * - Waiting: the sentence as written, "Obradi" (the coach parses it into sets here: queued,
 *   running, its question with an answer field, or why it failed - screens/ai/ObradiStrip) and
 *   "Izmeni rečenicu" to rewrite it while it waits.
 * - Processed: each movement and its sets as a lifter says them ("3 × 5 × 80 kg").
 * A sentence saved without a connection waits in the outbox: it is drawn from there, with a word
 * that it goes out later, until it lands.
 */
const props = defineProps<{ activityId: number }>()
const { t, te } = useI18n()
const words = useStrengthWords()
const query = useActivityStrengthQuery(() => props.activityId)
const data = computed(() => query.data.value)
const session = computed(() => data.value?.session ?? null)
const waiting = computed(() => !!session.value && session.value.session.status !== 'parsed')
const summary = computed(() => {
  const p = session.value
  if (!p || waiting.value) return undefined
  const parts = [t('strength.count.exercises', { n: p.totals.exercises }, p.totals.exercises), t('strength.count.sets', { n: p.totals.working_sets }, p.totals.working_sets)]
  if (p.totals.tonnage_kg !== null) parts.push(t(p.totals.tonnage_partial ? 'strength.activity.tonnageFloor' : 'strength.activity.tonnage', { kg: liftKg(p.totals.tonnage_kg) }))
  return parts.join(' · ')
})

const box = useOutbox()
/** the sentence written here while offline: the outbox still holds its write */
const kept = computed(() => {
  void box.pending.value // the outbox's entries are not reactive; its count is
  return keptSentence(box.entries(), props.activityId, session.value?.session ?? null)
})
const lines = computed(() => (kept.value ?? session.value?.session.sentence ?? '').split('\n').filter((l) => l.trim() !== ''))

const obradi = provideObradi()
const canObradi = computed(() => strengthObradiable(session.value?.session))

// ------------------------------------------------------------------ the sentence
const text = ref('')
const editing = ref(false)
const canRewrite = computed(() => waiting.value && !!session.value?.session.editable.sentence)
const rewriting = computed(() => editing.value && canRewrite.value)
const writing = computed(() => kept.value === null && (rewriting.value || (!session.value && !!data.value?.can_log)))
const ready = computed(() => text.value.trim() !== '' && text.value.trim() !== (session.value?.session.sentence ?? '').trim())

const create = useCreateSessionMutation()
const update = useUpdateSessionMutation()
const link = useUpdateSessionMutation()
const busy = computed(() => create.isPending.value || update.isPending.value)

function rewrite(): void {
  text.value = session.value?.session.sentence ?? ''
  editing.value = true
}
function cancel(): void {
  text.value = ''
  editing.value = false
}
async function save(): Promise<void> {
  if (!ready.value || busy.value) return
  const sentence = text.value.trim()
  const s = session.value?.session
  try {
    if (s) await update.mutateAsync({ id: s.id, patch: { sentence, version: s.version } })
    else await create.mutateAsync({ activity_id: props.activityId, sentence })
    cancel()
  } catch (err) {
    refused(err)
  }
}
async function tie(sessionId: number): Promise<void> {
  try {
    await link.mutateAsync({ id: sessionId, patch: { activity_id: props.activityId } })
  } catch (err) {
    refused(err)
  }
}
/** A write the server refused: why, in a toast; the block is asked for again, what was typed stays. */
function refused(err: unknown): void {
  let code = ''
  if (err instanceof OutboxRejected) {
    const answer = err.error.data as { code?: string; errors?: Record<string, string[]> } | undefined
    code = (answer?.errors ? Object.values(answer.errors)[0]?.[0] : undefined) ?? answer?.code ?? err.error.code ?? ''
    void outbox().discard(err.entry.id)
  }
  toast({ title: code && te(`strength.errors.${code}`) ? t(`strength.errors.${code}`) : t('strength.errors.failed'), tone: 'watch' })
  void query.refetch()
}
</script>

<template>
  <MpSkeleton v-if="query.isPending.value" shape="card" />
  <MpCard v-else-if="data?.is_gym" :title="t('strength.activity.title')" :window="summary" icon="duotone-barbell" tone="strength">
    <template v-if="waiting && kept === null" #header-end><MpBadge tone="strength" variant="outline" size="sm">{{ t(`strength.status.${session!.session.status}`) }}</MpBadge></template>

    <MpField v-if="writing" :label="t('strength.sentence.label')">
      <MpInput v-model="text" multiline mono :rows="5" maxlength="4000" :placeholder="t('strength.sentence.placeholder')" @keydown.enter.meta.prevent="save" @keydown.enter.ctrl.prevent="save" />
    </MpField>
    <template v-else-if="kept !== null || waiting">
      <MpCardNote v-for="(line, i) in lines" :key="i" mono>{{ line }}</MpCardNote>
      <template v-if="kept === null">
        <MpCardNote v-if="session!.session.question && !canObradi">{{ t('strength.sentence.question', { q: session!.session.question }) }}</MpCardNote>
        <MpCardNote>{{ t('strength.activity.pending') }}</MpCardNote>
        <ObradiStrip v-if="canObradi" kind="strength" :item="session!.session" idle />
      </template>
    </template>
    <MpList v-else-if="session?.exercises.length" variant="separated">
      <MpRow
        v-for="ex in session.exercises"
        :key="ex.id"
        :title="liftName(ex)"
        :sub="words.setsText(ex.sets.some((s) => s.kind !== 'warmup') ? ex.sets.filter((s) => s.kind !== 'warmup') : ex.sets, ex.metric !== 'reps') || undefined"
        :icon="metricIcon(ex.metric)"
        tone="strength"
        :trailing="ex.working_sets ? num(ex.working_sets) : undefined"
        :trailing-sub="ex.working_sets ? t('strength.activity.setsShort', { n: ex.working_sets }, ex.working_sets) : undefined"
      />
    </MpList>
    <MpCardNote v-else-if="session">{{ t('strength.activity.noExercises') }}</MpCardNote>

    <template v-if="!session && kept === null && data.candidates.length">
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
          :trailing="t('strength.activity.tie')"
          @click="tie(c.id)"
        />
      </MpList>
    </template>

    <template v-if="kept !== null || writing || canRewrite" #footer>
      <div class="flex w-full flex-wrap items-center justify-end gap-2">
        <MpStatus v-if="kept !== null" class="mr-auto" tone="info">{{ t('wellness.status.queued') }}</MpStatus>
        <template v-else-if="writing">
          <MpButton v-if="rewriting" variant="ghost" @click="cancel">{{ t('strength.sentence.cancel') }}</MpButton>
          <MpButton variant="primary" icon="bold-check" :disabled="!ready" :loading="busy" @click="save">{{ t('strength.sentence.save') }}</MpButton>
        </template>
        <MpButton v-else variant="secondary" icon="regular-pencil-simple" @click="rewrite">{{ t('strength.sentence.edit') }}</MpButton>
      </div>
    </template>
  </MpCard>
  <AiSetupSheet v-model:open="obradi.setupOpen.value" />
</template>
