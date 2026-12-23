<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { isPlanDraft, type AiRunError, type MessageBlock, type Proposal, type QuestionAnswers, type QuestionsBlock } from '../../api/ai'
import { MpBubble, MpButton, MpMarkdown, MpToolChips, MpTyping } from '../../components/ui'
import { useCoachWords } from './coach'
import CoachPlanDraft from './CoachPlanDraft.vue'
import CoachProposal from './CoachProposal.vue'
import CoachQuestions from './CoachQuestions.vue'

/**
 * One answer of the coach, as it streams and once it is stored: what it has read (one line,
 * "Pročitano: Plan, Statistika", that opens to a chip per tool), the text as Markdown with a caret
 * while it arrives, what it is doing right now ("Čitam treninge…"), why it failed in plain words
 * with the way out, the questions it asked as a form, the plan it drafted and the plan changes it
 * proposed (Prihvati / Odbij), and copy / "Ponovi" once it has ended.
 */
const props = defineProps<{
  blocks: MessageBlock[]
  messageId?: number
  /** streaming: still being written; queued: not started yet */
  status: 'queued' | 'streaming' | 'complete' | 'error' | 'cancelled'
  error?: AiRunError | null
  time?: string
  proposals?: Proposal[]
  /** the stop was asked for */
  stopping?: boolean
  /** draw "Ponovi" (the thread's last answer) */
  regenerate?: boolean
  /** the stream cannot be followed (refused): the answer goes on on the server */
  lost?: boolean
  /** the form of this answer still takes answers (the thread's last message, nothing under way) */
  asking?: boolean
  /** how the form was answered */
  answered?: 'form' | 'words'
  /** an answer is being written in this conversation: no draft is decided meanwhile */
  busy?: boolean
}>()
const emit = defineEmits<{
  copy: [text: string]
  regenerate: []
  refresh: []
  answer: [answers: QuestionAnswers]
  askDraft: []
}>()
const { t } = useI18n()
const words = useCoachWords()

const live = computed(() => props.status === 'streaming' || props.status === 'queued')
const text = computed(() =>
  props.blocks
    .filter((b) => b.type === 'text')
    .map((b) => (b.type === 'text' ? b.text : ''))
    .join('\n\n')
    .trim(),
)
/** what it has read so far, folded; the tool that runs now is named by the typing line */
const chips = computed(() => words.chips(props.blocks, live.value).filter((c) => c.state !== 'running'))
const read = computed(() => words.read(props.blocks))
const lastIsText = computed(() => props.blocks[props.blocks.length - 1]?.type === 'text')
const questions = computed(() => props.blocks.find((b): b is QuestionsBlock => b.type === 'questions'))

/**
 * No event for a while, though the answer is not over: the model is writing a long tool call (a
 * whole plan), which arrives in one piece. The typing line says so, or the chat would look finished.
 */
const QUIET_MS = 4000
const quiet = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
watch(
  () => (live.value ? `${props.blocks.length}:${text.value.length}` : null),
  (now) => {
    clearTimeout(timer)
    quiet.value = false
    if (now !== null) timer = setTimeout(() => (quiet.value = true), QUIET_MS)
  },
  { immediate: true },
)
onBeforeUnmount(() => clearTimeout(timer))

const typing = computed(() => {
  if (!live.value) return null
  if (props.stopping) return t('coach.stopping')
  if (props.lost) return t('coach.lost')
  if (props.status === 'queued' && !props.blocks.length) return t('coach.queued')
  if (lastIsText.value && text.value) return quiet.value ? t('coach.working') : null
  return words.doing(props.blocks)
})
const failure = computed(() => {
  if (props.status === 'error') return words.error(props.error?.kind ?? 'other')
  if (props.status === 'cancelled') return words.error('cancelled')
  return null
})
/** a failed answer a second try can fix gets a button; then the small "Ponovi" is not drawn twice */
const retryButton = computed(() => props.status === 'error' && !!failure.value?.retry && !!props.regenerate)
const actions = computed<Array<'copy' | 'retry'>>(() => {
  if (live.value) return []
  const out: Array<'copy' | 'retry'> = []
  if (text.value) out.push('copy')
  if (props.regenerate && !retryButton.value) out.push('retry')
  return out
})

function act(what: 'copy' | 'up' | 'down' | 'retry'): void {
  if (what === 'copy') emit('copy', text.value)
  else if (what === 'retry') emit('regenerate')
}
</script>

<template>
  <MpBubble
    role="coach"
    :time="time"
    :busy="live"
    :error="status === 'error'"
    :notice="failure ? { title: failure.title, text: failure.text, tone: status === 'cancelled' ? 'info' : 'watch' } : undefined"
    :actions="actions"
    :retry-label="t('coach.regenerate')"
    @act="act"
  >
    <template v-if="chips.length && read" #tools>
      <MpToolChips :items="chips" :summary="read" :label="t('coach.toolsLabel')" />
    </template>
    <template v-if="text" #default><MpMarkdown :text="text" :streaming="live && lastIsText && !stopping && !quiet" :new-tab-label="t('coach.newTab')" /></template>
    <template v-if="typing" #typing><MpTyping :text="typing" /></template>
    <template v-if="proposals?.length || (questions && messageId) || retryButton || failure?.settings || lost" #after>
      <template v-for="p in proposals" :key="p.id">
        <CoachPlanDraft v-if="isPlanDraft(p)" :proposal="p" :busy="busy" @ask="emit('askDraft')" />
        <CoachProposal v-else :proposal="p" />
      </template>
      <CoachQuestions v-if="questions && messageId" :items="questions.items" :message-id="messageId" :open="!!asking" :answered="answered" @answer="emit('answer', $event)" />
      <div v-if="retryButton || failure?.settings || lost" class="flex flex-wrap gap-2">
        <MpButton v-if="retryButton" variant="secondary" size="sm" icon="regular-arrow-clockwise" @click="emit('regenerate')">{{ t('coach.retry') }}</MpButton>
        <MpButton v-if="failure?.settings" variant="ghost" size="sm" icon="regular-gear" :to="{ name: 'settings-ai' }">{{ t('coach.goSettings') }}</MpButton>
        <MpButton v-if="lost" variant="ghost" size="sm" icon="regular-arrow-clockwise" @click="emit('refresh')">{{ t('coach.refresh') }}</MpButton>
      </div>
    </template>
  </MpBubble>
</template>
