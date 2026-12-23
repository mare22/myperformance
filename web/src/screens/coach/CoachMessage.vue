<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AiRunError, MessageBlock, Proposal } from '../../api/ai'
import { MpBubble, MpButton, MpMarkdown, MpToolChips, MpTyping } from '../../components/ui'
import { useCoachWords } from './coach'
import CoachProposal from './CoachProposal.vue'

/**
 * One answer of the coach, as it streams and once it is stored: the tools it read (live chips that
 * fold into "Korišćeno: N alata"), the text as Markdown with a caret while it arrives, what it is
 * doing right now ("Čitam treninge…"), why it failed in plain words with the way out, the plan
 * changes it proposed (Prihvati / Odbij), and copy / "Ponovi" once it has ended.
 */
const props = defineProps<{
  blocks: MessageBlock[]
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
}>()
const emit = defineEmits<{ copy: [text: string]; regenerate: []; refresh: [] }>()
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
const chips = computed(() => words.chips(props.blocks, live.value))
const lastIsText = computed(() => props.blocks[props.blocks.length - 1]?.type === 'text')
const typing = computed(() => {
  if (!live.value) return null
  if (props.stopping) return t('coach.stopping')
  if (props.lost) return t('coach.lost')
  if (props.status === 'queued' && !props.blocks.length) return t('coach.queued')
  return lastIsText.value && text.value ? null : words.doing(props.blocks)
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
    <template v-if="chips.length" #tools>
      <MpToolChips :items="chips" :summary="live ? undefined : t('coach.toolsUsed', { n: chips.length }, chips.length)" :label="t('coach.toolsLabel')" />
    </template>
    <template v-if="text" #default><MpMarkdown :text="text" :streaming="live && lastIsText && !stopping" :new-tab-label="t('coach.newTab')" /></template>
    <template v-if="typing" #typing><MpTyping :text="typing" /></template>
    <template v-if="proposals?.length || retryButton || failure?.settings || lost" #after>
      <CoachProposal v-for="p in proposals" :key="p.id" :proposal="p" />
      <div v-if="retryButton || failure?.settings || lost" class="flex flex-wrap gap-2">
        <MpButton v-if="retryButton" variant="secondary" size="sm" icon="regular-arrow-clockwise" @click="emit('regenerate')">{{ t('coach.retry') }}</MpButton>
        <MpButton v-if="failure?.settings" variant="ghost" size="sm" icon="regular-gear" :to="{ name: 'settings-ai' }">{{ t('coach.goSettings') }}</MpButton>
        <MpButton v-if="lost" variant="ghost" size="sm" icon="regular-arrow-clockwise" @click="emit('refresh')">{{ t('coach.refresh') }}</MpButton>
      </div>
    </template>
  </MpBubble>
</template>
