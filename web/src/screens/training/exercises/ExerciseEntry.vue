<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useCreateSessionMutation, useUpdateSessionMutation, type SessionWriteResult } from '../../../api/strength'
import { MpButton, MpCard, MpCardNote, MpInput, MpList, MpRow, MpStatus } from '../../../components/ui'
import { OutboxRejected } from '../../../lib/outbox'
import { outbox } from '../../../lib/useOutbox'
import ProcessingStrip from '../../ai/ProcessingStrip.vue'
import { strengthProcessable, useProcessing } from '../../ai/useProcessing'
import { sessionLine } from '../../strength/strength'
import { useExercises } from './useExercises'

/**
 * The exercises section before there are sets.
 * - Nothing written: what was done as one sentence, "Save and process" in one tap (it is stored
 *   exactly as written and the coach starts on it; without a coach set up it is stored all the same
 *   and the sheet that says how opens), or "Add by hand"; and the day's sessions without an
 *   activity that could be this one, to tie in one tap.
 * - A sentence without its sets: the sentence, the coach's strip (waiting, at work, its question,
 *   why it failed), and unless the coach is at work the two ways on without it: rewrite it, or add
 *   the exercises by hand.
 * - Saved offline: the sentence and a word that it goes out later.
 */
const { t } = useI18n()
const exercises = useExercises()
const processing = useProcessing()

const own = computed(() => exercises.session.value?.session ?? null)
const waiting = computed(() => exercises.kept.value?.sentence ?? null)
const sentence = computed(() => waiting.value ?? own.value?.sentence ?? '')
const strip = computed(() => (waiting.value === null && strengthProcessable(own.value) ? processing.viewOf('strength', own.value) : null))
/** the coach has it now, or has just answered and the answer is on its way here */
const atWork = computed(() => !!strip.value && (strip.value.state === null || strip.value.state === 'queued' || strip.value.state === 'running'))

const text = ref('')
const rewriting = ref(false)
/** from the tap until the coach has started: the form stays while the session behind it is made */
const busy = ref(false)
const writing = computed(() => busy.value || rewriting.value || (waiting.value === null && !own.value))
const form = ref<HTMLElement | null>(null)
const field = () => form.value?.querySelector('textarea')

const create = useCreateSessionMutation()
const update = useUpdateSessionMutation()

async function rewrite(): Promise<void> {
  // also what was typed while another device wrote its sentence: it is still in the field
  if (text.value.trim() === '') text.value = own.value?.sentence ?? ''
  rewriting.value = true
  await nextTick()
  field()?.focus()
}
function leave(): void {
  text.value = ''
  rewriting.value = false
}

async function process(): Promise<void> {
  const written = text.value.trim()
  if (busy.value) return
  if (written === '') return field()?.focus()
  busy.value = true
  try {
    const s = own.value
    let saved: Pick<SessionWriteResult, 'session'> | null = null
    if (s && written === s.sentence.trim()) saved = { session: exercises.session.value!.session }
    else if (s) saved = await update.mutateAsync({ id: s.id, patch: { sentence: written, version: s.version } })
    else saved = await create.mutateAsync({ input: { activity_id: exercises.activityId(), sentence: written } })
    // offline the sentence waits in the outbox: the coach can be started once it is there
    if (saved) await processing.start('strength', saved.session)
    leave()
  } catch (error) {
    refused(error)
  } finally {
    busy.value = false
  }
}
async function tie(id: number): Promise<void> {
  try {
    await update.mutateAsync({ id, patch: { activity_id: exercises.activityId() } })
  } catch (error) {
    refused(error)
  }
}
/** A write the server refused: why, in a toast; the block is asked for again, what was typed stays. */
function refused(error: unknown): void {
  let code = ''
  if (error instanceof OutboxRejected) {
    const answer = error.error.data as { code?: string; errors?: Record<string, string[]> } | undefined
    code = (answer?.errors ? Object.values(answer.errors)[0]?.[0] : undefined) ?? answer?.code ?? error.error.code ?? ''
    void outbox().discard(error.entry.id)
  }
  exercises.say(code)
  void exercises.query.refetch()
}

const candidates = computed(() => (waiting.value === null && !own.value ? (exercises.block.value?.candidates ?? []) : []))
</script>

<template>
  <MpCard>
    <div v-if="writing" ref="form" class="contents">
      <MpInput
        v-model="text"
        multiline
        :rows="5"
        maxlength="4000"
        :aria-label="t('strength.sentence.label')"
        :placeholder="t('strength.sentence.placeholder')"
        @keydown.enter.meta.prevent="process"
        @keydown.enter.ctrl.prevent="process"
      />
      <MpButton variant="primary" block :loading="busy" @click="process">{{ t('strength.sentence.process') }}</MpButton>
      <MpButton v-if="rewriting" variant="ghost" block :disabled="busy" @click="leave">{{ t('strength.sentence.cancel') }}</MpButton>
      <MpButton v-else variant="ghost" block icon="bold-plus" :disabled="busy" @click="exercises.edit({ pick: true })">{{ t('strength.card.byHand') }}</MpButton>
    </div>
    <template v-else>
      <MpCardNote words>{{ sentence }}</MpCardNote>
      <MpStatus v-if="waiting !== null" class="max-w-full self-start whitespace-normal" tone="info">{{ t('wellness.status.queued') }}</MpStatus>
      <template v-else>
        <ProcessingStrip v-if="strip" kind="strength" :item="own" idle />
        <div v-if="!atWork" class="-mx-3.5 flex justify-between">
          <MpButton variant="ghost" size="sm" icon="regular-pencil-simple" @click="rewrite">{{ t('strength.card.edit') }}</MpButton>
          <MpButton variant="ghost" size="sm" icon="bold-plus" @click="exercises.edit({ pick: true })">{{ t('strength.card.byHand') }}</MpButton>
        </div>
      </template>
    </template>

    <template v-if="candidates.length">
      <MpCardNote>{{ t('strength.activity.candidates', { n: candidates.length }, candidates.length) }}</MpCardNote>
      <MpList variant="plain">
        <MpRow
          v-for="c in candidates"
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
  </MpCard>
</template>
