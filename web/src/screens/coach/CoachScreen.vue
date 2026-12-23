<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import axios from 'axios'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import {
  aiKeys,
  fetchProposals,
  fetchThread,
  isPlanDraft,
  useAiSettingsQuery,
  useCancelRunMutation,
  useCreateThreadMutation,
  useRegenerateMutation,
  useRunStream,
  useSendMessageMutation,
  useThreadQuery,
  useUpdateThreadMutation,
  type AiRun,
  type AnswersBlock,
  type ChatMessage,
  type MessageBlock,
  type Proposal,
  type QuestionAnswers,
  type QuestionsBlock,
  type SendResult,
  type ThreadPayload,
} from '../../api/ai'
import { toApiError } from '../../api/errors'
import { fetchDiary, nutritionKeys } from '../../api/nutrition'
import { fetchToday, trainingKeys } from '../../api/training'
import {
  MpAlert,
  MpAnswers,
  MpBubble,
  MpButton,
  MpChat,
  MpChatDay,
  MpChatScreen,
  MpComposer,
  MpDrawer,
  MpEmpty,
  MpPage,
  MpSkeleton,
  MpSuggest,
  MpTopbarButton,
} from '../../components/ui'
import { PageTopbar } from '../../layouts/templates'
import { isoDay, time, toDate } from '../../lib/format'
import { useKeyboardInset } from '../../lib/keyboard'
import { newClientId } from '../../lib/outbox'
import { toast } from '../../lib/toast'
import { useCoachWords } from './coach'
import CoachMessage from './CoachMessage.vue'
import CoachModelSheet from './CoachModelSheet.vue'
import CoachThreadList from './CoachThreadList.vue'

/**
 * Trener (/trener, /trener/:id): the coach chat, built to feel like Claude's. A thread full-screen
 * with the composer pinned above the tab bar (and above the keyboard), the conversations behind a
 * button on a phone and in a side column on a desktop. An answer streams in as it is written
 * (useRunStream over SSE): the tools it reads as live chips that fold away afterwards, Markdown
 * with a caret, Stop, "Ponovi", copy, the plan changes it proposed with Prihvati / Odbij, and every
 * failure in plain words with the way out (Podešavanja -> AI, try again). The empty screen asks
 * 3-4 questions drawn from the athlete's own situation. Model and effort sit small under the field.
 * The coach may ask with a form in its answer, and draft a whole plan, printed in the answer: it is
 * accepted there, or what to change in it is written in the same field and a new version comes.
 * The coach only reads, and a plan changes only on Prihvati.
 */
const props = defineProps<{ id?: string }>()
const { t } = useI18n()
const router = useRouter()
const qc = useQueryClient()
const words = useCoachWords()
useKeyboardInset()

const threadId = computed(() => (props.id ? Number(props.id) : null))
const today = isoDay(new Date())

// ---------------------------------------------------------------------------------- reads
const settingsQ = useAiSettingsQuery()
const settings = computed(() => settingsQ.data.value)
/** null while the settings load: nothing is refused before they are known */
const ready = computed(() => (settings.value ? settings.value.ready : null))
const threadQ = useThreadQuery(threadId)
const thread = computed(() => (threadQ.data.value?.thread.id === threadId.value ? threadQ.data.value?.thread : undefined))
const notFound = computed(() => !!threadId.value && threadQ.isError.value && toApiError(threadQ.error.value).status === 404)
const proposalsQ = useQuery({
  queryKey: computed(() => aiKeys.proposals('all', threadId.value)),
  queryFn: ({ signal }) => fetchProposals('all', threadId.value, signal),
  enabled: () => !!threadId.value,
})
const proposalsById = computed(() => new Map<number, Proposal>((proposalsQ.data.value?.proposals ?? []).map((p) => [p.id, p])))

/** proposals an answer names that this list does not hold yet (it ended while nobody followed it) */
const missing = computed(() => (proposalsQ.data.value ? stored.value.flatMap((m) => m.proposal_ids).filter((id) => !proposalsById.value.has(id)).join() : ''))
watch(missing, (ids) => ids && void proposalsQ.refetch())

// messages: the newest page (the thread query) and older pages fetched on demand
const older = ref<ChatMessage[]>([])
const hasOlder = ref(false)
const loadingOlder = ref(false)
watch(threadId, () => {
  older.value = []
  hasOlder.value = false
  sendError.value = null
  stopping.value = false
})
watch(
  () => threadQ.data.value,
  (data) => {
    if (data && data.thread.id === threadId.value && !older.value.length) hasOlder.value = data.has_more
  },
  { immediate: true },
)
const stored = computed<ChatMessage[]>(() => {
  const page = thread.value ? (threadQ.data.value?.messages ?? []) : []
  const seen = new Set(page.map((m) => m.id))
  return [...older.value.filter((m) => !seen.has(m.id)), ...page]
})

// ---------------------------------------------------------------------------------- the live run
/** the run followed over SSE and the thread it answers in */
const live = ref<{ run: number; thread: number } | null>(null)
const stream = useRunStream(() => live.value?.run ?? null)
const stopping = ref(false)
watch(
  () => thread.value?.active_run_id ?? null,
  (id) => {
    if (id && threadId.value && live.value?.run !== id) live.value = { run: id, thread: threadId.value }
  },
  { immediate: true },
)
watch(
  () => stream.status.value,
  (s) => {
    if (s === 'done') stopping.value = false
  },
)
/** the run being written in this thread, if any (queued or running) */
const activeRunId = computed<number | null>(() => {
  const fromThread = thread.value?.active_run_id ?? null
  const mine = live.value && live.value.thread === threadId.value ? live.value.run : null
  if (mine && (fromThread === mine || fromThread === null)) return stream.status.value === 'done' ? null : mine
  return fromThread
})

// ---------------------------------------------------------------------------------- sending
const draft = ref('')
const pending = ref<{ text: string; clientId: string; answers?: AnswersBlock['items'] } | null>(null)
/** what a failed send held: sent again unchanged, it goes under the same id and is stored once */
let lastFailed: { text: string; clientId: string } | null = null
interface SendError {
  kind: string
  minutes?: number
  spent?: number | null
  budget?: number | null
}
const sendError = ref<SendError | null>(null)
const createThread = useCreateThreadMutation()
const sendMessage = useSendMessageMutation()
const regenerateM = useRegenerateMutation()
const cancelM = useCancelRunMutation()
const updateThread = useUpdateThreadMutation()

const busy = computed(() => !!pending.value || !!activeRunId.value || regenerateM.isPending.value)
const archived = computed(() => !!thread.value?.archived)
const canWrite = computed(() => ready.value !== false && !archived.value && !notFound.value)

/** Put a send's answer into the thread's cache at once (the refetch confirms it). */
function seed(r: SendResult): void {
  qc.setQueryData<ThreadPayload>(aiKeys.thread(r.thread.id), (old) => {
    const before = (old?.messages ?? []).filter((m) => m.id < r.user_message.id)
    return {
      thread: r.thread,
      messages: [...before, r.user_message, ...(r.assistant_message ? [r.assistant_message] : [])],
      has_more: old?.has_more ?? false,
    }
  })
  if (r.run && r.run.active) live.value = { run: r.run.id, thread: r.thread.id }
}

function errorOf(e: unknown): SendError {
  const err = toApiError(e)
  const data = (axios.isAxiosError(e) ? e.response?.data : null) as { run?: AiRun; budget_usd?: number; spent_usd?: number } | null
  if (err.status === null) return { kind: 'network' }
  if (err.code === 'run_in_progress' && data?.run && threadId.value) live.value = { run: data.run.id, thread: threadId.value }
  if (err.status === 402 || err.code === 'budget_exceeded') return { kind: 'budget_exceeded', spent: data?.spent_usd ?? null, budget: data?.budget_usd ?? null }
  if (err.status === 429) return { kind: 'rate_limited_app', minutes: Math.max(1, Math.ceil((err.retryAfter ?? 60) / 60)) }
  if (err.code === 'ai_not_configured') void settingsQ.refetch()
  return { kind: err.code ?? 'other' }
}

async function send(text: string): Promise<void> {
  const body = text.trim()
  if (!body || busy.value || !canWrite.value) return
  const clientId = lastFailed && lastFailed.text === body ? lastFailed.clientId : newClientId()
  sendError.value = null
  pending.value = { text: body, clientId }
  draft.value = ''
  stick.value = true
  try {
    if (!threadId.value) {
      const r = (await createThread.mutateAsync({ message: body, client_id: clientId })) as SendResult
      seed(r)
      await router.replace({ name: 'coach-thread', params: { id: String(r.thread.id) } })
    } else {
      seed(await sendMessage.mutateAsync({ threadId: threadId.value, text: body, client_id: clientId }))
    }
    lastFailed = null
  } catch (e) {
    sendError.value = errorOf(e)
    lastFailed = { text: body, clientId }
    if (!draft.value) draft.value = body
  } finally {
    pending.value = null
  }
}

/** The form's answers, sent as the athlete's next message; the picks stay in the form if it fails. */
async function answer(answers: QuestionAnswers, questions: QuestionsBlock['items']): Promise<void> {
  if (!threadId.value || busy.value || !canWrite.value) return
  const same = JSON.stringify(answers)
  const clientId = lastFailed && lastFailed.text === same ? lastFailed.clientId : newClientId()
  sendError.value = null
  pending.value = {
    text: '',
    clientId,
    answers: questions.map((q) => {
      const a = answers.items.find((x) => x.id === q.id)
      return { id: q.id, header: q.header, question: q.question, labels: (a?.picked ?? []).map((i) => q.options[i]?.label ?? ''), other: a?.other ?? null }
    }),
  }
  stick.value = true
  focusField()
  try {
    seed(await sendMessage.mutateAsync({ threadId: threadId.value, answers, client_id: clientId }))
    lastFailed = null
  } catch (e) {
    sendError.value = errorOf(e)
    lastFailed = { text: same, clientId }
    // answered elsewhere, or the conversation went on: show it as it is
    if (sendError.value.kind === 'questions_closed') void threadQ.refetch()
  } finally {
    pending.value = null
  }
}

async function regenerate(): Promise<void> {
  if (!threadId.value || busy.value) return
  sendError.value = null
  stick.value = true
  try {
    seed(await regenerateM.mutateAsync(threadId.value))
  } catch (e) {
    sendError.value = errorOf(e)
  }
}

function stop(): void {
  const id = activeRunId.value
  if (!id || stopping.value) return
  stopping.value = true
  cancelM.mutate(id, { onError: () => (stopping.value = false) })
}

async function copy(text: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(text)
    toast({ title: t('coach.copied'), tone: 'coach' })
  } catch {
    toast({ title: t('common.copyFailed'), tone: 'watch' })
  }
}

async function setArchived(value: boolean): Promise<void> {
  const id = threadId.value
  if (!id) return
  try {
    await updateThread.mutateAsync({ id, archived: value })
    if (value) {
      await router.push({ name: 'coach' })
      toast({ title: t('coach.archivedToast'), tone: 'info', action: { label: t('coach.undo'), run: () => void updateThread.mutateAsync({ id, archived: false }).then(() => router.push({ name: 'coach-thread', params: { id: String(id) } })) } })
    }
  } catch {
    toast({ title: t('common.error'), tone: 'watch' })
  }
}

async function loadOlder(): Promise<void> {
  const id = threadId.value
  const first = stored.value[0]
  if (!id || !first || loadingOlder.value) return
  loadingOlder.value = true
  const height = document.documentElement.scrollHeight
  try {
    const page = await fetchThread(id, first.id)
    older.value = [...page.messages, ...older.value]
    hasOlder.value = page.has_more
    await nextTick()
    window.scrollTo({ top: window.scrollY + document.documentElement.scrollHeight - height })
  } catch {
    toast({ title: t('coach.olderFailed'), tone: 'watch' })
  } finally {
    loadingOlder.value = false
  }
}

// ---------------------------------------------------------------------------------- what is drawn
type CoachStatus = 'queued' | 'streaming' | 'complete' | 'error' | 'cancelled'
type Row =
  | { key: string; kind: 'day'; label: string }
  | { key: string; kind: 'user'; text: string; answers?: AnswersBlock['items']; time?: string }
  | {
      key: string
      kind: 'coach'
      id?: number
      blocks: MessageBlock[]
      status: CoachStatus
      error: ChatMessage['error']
      time?: string
      proposals: Proposal[]
      runId: number | null
      lost: boolean
      /** its form takes answers: nothing came after it */
      asking?: boolean
      answered?: 'form' | 'words'
    }

const answersOf = (m: ChatMessage): AnswersBlock | undefined => m.blocks.find((b): b is AnswersBlock => b.type === 'answers')
/** What was asked in a word and what was chosen, as MpAnswers draws it. */
function answerRows(items: AnswersBlock['items']) {
  return items.map((a) => {
    const said = [...a.labels, a.other].filter(Boolean).join(', ')
    return { key: a.id, label: a.header, text: said || t('coach.questions.skipped'), skipped: !said }
  })
}
const questionsOf = (blocks: MessageBlock[]): QuestionsBlock['items'] => blocks.find((b): b is QuestionsBlock => b.type === 'questions')?.items ?? []

const rows = computed<Row[]>(() => {
  const out: Row[] = []
  let lastDay = ''
  const dayOf = (at: string | null) => {
    const d = toDate(at)
    return d ? isoDay(d) : today
  }
  const pushDay = (day: string) => {
    if (day !== lastDay) out.push({ key: `day-${day}`, kind: 'day', label: words.dayLabel(day, today) })
    lastDay = day
  }
  for (const [i, m] of stored.value.entries()) {
    pushDay(dayOf(m.created_at))
    const at = m.created_at ? time(m.created_at) : undefined
    if (m.role === 'user') {
      out.push({ key: `m${m.id}`, kind: 'user', text: m.text, answers: answersOf(m)?.items, time: at })
      continue
    }
    let msg: ChatMessage = m
    let blocks = m.blocks
    let status: CoachStatus = m.status
    let lost = false
    if (m.status === 'streaming') {
      if (m.run_id && m.run_id === live.value?.run) {
        if (stream.status.value === 'done' && stream.message.value) {
          msg = stream.message.value
          blocks = msg.blocks
          status = msg.status
        } else {
          blocks = stream.blocks.value
          status = blocks.length || stream.status.value === 'streaming' ? 'streaming' : 'queued'
          lost = stream.status.value === 'error'
        }
      } else status = 'queued'
    }
    const next = stored.value[i + 1]
    out.push({
      key: `m${m.id}`,
      kind: 'coach',
      id: m.id,
      // an answer that was stopped or failed after it asked still takes the answers
      asking: !next && !pending.value && (status === 'complete' || status === 'error' || status === 'cancelled') && canWrite.value,
      answered: next ? (answersOf(next)?.message_id === m.id ? 'form' : 'words') : pending.value ? (pending.value.answers ? 'form' : 'words') : undefined,
      blocks,
      status,
      error: msg.error,
      time: status === 'complete' || status === 'error' || status === 'cancelled' ? at : undefined,
      proposals: msg.proposal_ids.map((id) => proposalsById.value.get(id)).filter((p): p is Proposal => !!p),
      runId: m.run_id,
      lost,
    })
  }
  if (pending.value) {
    pushDay(today)
    out.push({ key: `p-${pending.value.clientId}`, kind: 'user', text: pending.value.text, answers: pending.value.answers })
    out.push({ key: `p-${pending.value.clientId}-a`, kind: 'coach', blocks: [], status: 'queued', error: null, proposals: [], runId: null, lost: false })
  }
  return out
})

/** "Ponovi" goes on the thread's last answer once it has ended (not once a change it proposed was accepted). */
const regenerateKey = computed(() => {
  const last = rows.value[rows.value.length - 1]
  if (!last || last.kind !== 'coach' || busy.value || !canWrite.value || ready.value !== true) return null
  if (last.status === 'queued' || last.status === 'streaming') return null
  if (last.proposals.some((p) => p.status === 'accepted')) return null
  return last.key
})

const empty = computed(() => !threadId.value && !pending.value)
const loadingThread = computed(() => !!threadId.value && threadQ.isPending.value && !thread.value)
const title = computed(() => t('coach.title'))
const sub = computed(() => (thread.value ? (thread.value.title ?? t('coach.untitled')) : t('coach.sub')))
const picker = computed(() => words.picker(settings.value))
const sendWords = computed(() => (sendError.value ? words.error(sendError.value.kind, sendError.value) : null))
const setup = computed(() => {
  const s = settings.value
  if (!s || s.ready) return null
  return { title: t('coach.setup.title'), text: t(s.provider === 'disabled' ? 'coach.setup.off' : 'coach.setup.noSecret') }
})

// the empty screen's questions: from Danas and today's diary (the same cache those screens fill)
const todayQ = useQuery({ queryKey: trainingKeys.today(), queryFn: ({ signal }) => fetchToday(signal), enabled: () => empty.value && ready.value === true })
const diaryQ = useQuery({ queryKey: nutritionKeys.diary(null), queryFn: ({ signal }) => fetchDiary(null, signal), enabled: () => empty.value && ready.value === true })
const suggestions = computed(() => {
  if (!empty.value || ready.value !== true) return []
  if (todayQ.isPending.value && diaryQ.isPending.value) return []
  return words.suggestions(todayQ.data.value, diaryQ.data.value, new Date().getHours())
})

// ---------------------------------------------------------------------------------- the thread list, the picker
const listOpen = ref(false)
const pickerOpen = ref(false)
const composer = ref<InstanceType<typeof MpComposer> | null>(null)

// ---------------------------------------------------------------------------------- a drafted plan
/** a draft waits in this conversation: what to change in it is written in the field */
const drafted = computed(() => [...proposalsById.value.values()].some((p) => isPlanDraft(p) && p.status === 'pending'))
/** the coach's open form is answered in the field too, in the athlete's own words */
const asked = computed(() => {
  const last = rows.value[rows.value.length - 1]
  return last?.kind === 'coach' && !!last.asking && questionsOf(last.blocks).length > 0
})
const placeholder = computed(() => t(asked.value ? 'coach.questions.placeholder' : drafted.value ? 'coach.draft.placeholder' : 'coach.placeholder'))

// ---------------------------------------------------------------------------------- scrolling like a chat
/** follow the answer down while the reader is at the bottom; leave them alone once they scroll up */
const stick = ref(true)
const onScroll = () => {
  stick.value = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 160
}
/** Down to the end, unless the last answer ends in a form or a draft taller than the screen: then to its top, where reading starts. */
function toEnd(): void {
  window.scrollTo({ top: document.documentElement.scrollHeight })
  const cards = (chat.value?.$el as HTMLElement | undefined)?.querySelectorAll<HTMLElement>('.mp-bubble:last-child :is(.mp-question, .mp-plandraft)')
  const card = cards?.[cards.length - 1]
  if (card && card.getBoundingClientRect().top < 0) card.scrollIntoView({ block: 'start' })
}
const chat = ref<InstanceType<typeof MpChat> | null>(null)
const shape = computed(() => {
  const last = rows.value[rows.value.length - 1]
  const size = last && last.kind === 'coach' ? last.blocks.reduce((n, b) => n + (b.type === 'text' ? b.text.length : 1), 0) : 0
  return `${threadId.value}:${rows.value.length}:${size}:${last?.kind === 'coach' ? `${last.status}:${last.proposals.length}` : ''}`
})
watch(shape, async () => {
  const follow = stick.value
  await nextTick()
  if (follow) toEnd()
})
watch(
  () => thread.value?.id,
  async (id) => {
    if (!id) return
    await nextTick()
    toEnd()
  },
)
/** The field takes the focus where that opens no keyboard over the chat. */
function focusField(): void {
  if (window.matchMedia('(hover: hover) and (pointer: fine)').matches) composer.value?.focus({ preventScroll: true })
}
onMounted(() => {
  window.addEventListener('scroll', onScroll, { passive: true })
  focusField()
})
onBeforeUnmount(() => window.removeEventListener('scroll', onScroll))
</script>

<template>
  <PageTopbar :title="title" :sub="sub">
    <template #lead>
      <MpTopbarButton class="xl:hidden" icon="regular-chats" :label="t('coach.threadsOpen')" @click="listOpen = true" />
    </template>
    <template #actions>
      <MpTopbarButton v-if="thread && !thread.archived" icon="regular-archive" :label="t('coach.archive')" @click="setArchived(true)" />
      <MpTopbarButton v-if="threadId" icon="regular-note-pencil" :label="t('coach.newThread')" :to="{ name: 'coach' }" />
    </template>
  </PageTopbar>

  <MpPage>
    <div class="grid gap-6 items-start grid-cols-[minmax(0,1fr)] xl:grid-cols-[264px_minmax(0,1fr)]">
      <aside class="hidden xl:flex flex-col min-w-0 xl:sticky xl:top-[calc(var(--topbar-h)+20px)] xl:max-h-[calc(100dvh-var(--topbar-h)-40px)] xl:overflow-y-auto" :aria-label="t('coach.threads')">
        <CoachThreadList :current="threadId" :today="today" />
      </aside>

      <MpChatScreen>
        <MpChat ref="chat">
          <!-- a conversation that does not exist (another user's is a 404 too) -->
          <MpEmpty v-if="notFound" class="my-auto" variant="card" tone="coach" icon="duotone-chats" :title="t('coach.notFound.title')" :text="t('coach.notFound.text')">
            <template #actions><MpButton variant="secondary" icon="regular-note-pencil" :to="{ name: 'coach' }">{{ t('coach.newThread') }}</MpButton></template>
          </MpEmpty>

          <MpEmpty v-else-if="threadId && threadQ.isError.value && !thread" class="my-auto" variant="card" tone="coach" icon="duotone-wifi-slash" :title="t('coach.loadFailed')">
            <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="threadQ.refetch()">{{ t('coach.retry') }}</MpButton></template>
          </MpEmpty>

          <template v-else-if="loadingThread">
            <MpSkeleton shape="text" w="short" class="self-end" />
            <MpSkeleton shape="card" />
            <MpSkeleton shape="text" w="short" class="self-end" />
            <MpSkeleton shape="card" />
          </template>

          <!-- no AI set up: what the coach is and the way to Podešavanja -> AI -->
          <MpEmpty v-else-if="empty && setup" class="my-auto" variant="card" tone="coach" icon="duotone-plugs-connected" :title="setup.title" :text="setup.text">
            <template #actions>
              <MpButton variant="primary" icon="regular-gear" :to="{ name: 'settings-ai' }">{{ t('coach.setup.go') }}</MpButton>
            </template>
          </MpEmpty>

          <MpEmpty v-else-if="empty" class="my-auto" variant="card" tone="coach" icon="duotone-chat-circle-dots" :title="t('coach.empty.title')" :text="t('coach.empty.text')" />

          <template v-else>
            <div v-if="hasOlder" class="flex justify-center">
              <MpButton variant="ghost" size="sm" icon="regular-arrow-up" :loading="loadingOlder" @click="loadOlder">{{ t('coach.older') }}</MpButton>
            </div>
            <template v-for="row in rows" :key="row.key">
              <MpChatDay v-if="row.kind === 'day'">{{ row.label }}</MpChatDay>
              <MpBubble v-else-if="row.kind === 'user'" role="user" :time="row.time"><MpAnswers v-if="row.answers?.length" :items="answerRows(row.answers)" /><template v-else>{{ row.text }}</template></MpBubble>
              <CoachMessage
                v-else
                :blocks="row.blocks"
                :status="row.status"
                :error="row.error"
                :time="row.time"
                :proposals="row.proposals"
                :stopping="stopping && row.runId === activeRunId"
                :regenerate="row.key === regenerateKey"
                :lost="row.lost"
                :message-id="row.id"
                :asking="row.asking"
                :answered="row.answered"
                :busy="busy"
                @answer="answer($event, questionsOf(row.blocks))"
                @ask-draft="composer?.focus()"
                @copy="copy"
                @regenerate="regenerate"
                @refresh="threadQ.refetch()"
              />
            </template>
          </template>
        </MpChat>

        <MpSuggest v-if="suggestions.length && canWrite" :items="suggestions" :label="t('coach.empty.suggestions')" wrap @pick="send" />

        <MpAlert v-if="archived" tone="info" icon="regular-archive" :text="t('coach.archivedNote')">
          <template #actions><MpButton variant="secondary" size="sm" :loading="updateThread.isPending.value" @click="setArchived(false)">{{ t('coach.restore') }}</MpButton></template>
        </MpAlert>
        <MpAlert v-else-if="setup && !empty" tone="coach" :title="setup.title" :text="setup.text">
          <template #actions><MpButton variant="secondary" size="sm" icon="regular-gear" :to="{ name: 'settings-ai' }">{{ t('coach.setup.go') }}</MpButton></template>
        </MpAlert>
        <MpAlert v-if="sendWords" tone="watch" :title="sendWords.title" :text="sendWords.text">
          <template #actions>
            <MpButton v-if="sendWords.settings" variant="secondary" size="sm" icon="regular-gear" :to="{ name: 'settings-ai' }">{{ t('coach.goSettings') }}</MpButton>
            <MpButton variant="ghost" size="sm" @click="sendError = null">{{ t('coach.dismiss') }}</MpButton>
          </template>
        </MpAlert>

        <MpComposer
          ref="composer"
          v-model="draft"
          :placeholder="placeholder"
          :label="t('coach.label')"
          :hint="t('coach.hint')"
          :loading="busy"
          :disabled="!canWrite"
          :maxlength="8000"
          :picker="settings && settings.provider !== 'disabled' ? picker : undefined"
          :picker-label="t('coach.model.pickerLabel', { model: picker ?? '' })"
          @send="send"
          @stop="stop"
          @picker="pickerOpen = true"
        />
      </MpChatScreen>
    </div>
  </MpPage>

  <MpDrawer v-model:open="listOpen" side="start" :title="t('coach.threads')" icon="duotone-chats" tone="coach">
    <CoachThreadList :current="threadId" :today="today" @pick="listOpen = false" />
  </MpDrawer>
  <CoachModelSheet v-if="settings" v-model:open="pickerOpen" :settings="settings" />
</template>
