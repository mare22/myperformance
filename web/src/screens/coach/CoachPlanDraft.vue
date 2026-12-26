<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useAcceptProposalMutation, useRejectProposalMutation, type PlanDraftProposal } from '../../api/ai'
import { toApiError } from '../../api/errors'
import { MpButton, MpPlanDraft, MpPlanWeeks } from '../../components/ui'
import { date } from '../../lib/format'
import { plainText } from '../../lib/markdown'
import { useDraftWords } from './draft'

/**
 * A whole training plan the coach drafted, printed in the answer that made it: the idea, the season
 * at a glance, every week with its days, why it is so and what it costs. "Accept plan" makes it a
 * plan; what should be different is written to the coach ("Ask for changes" emits `ask`: the composer
 * takes it from there), who prints a new version. No plan exists before it is accepted.
 * `busy`: the coach is answering in this conversation, maybe with a new version, so nothing is
 * decided meanwhile. `elsewhere` (Today, Plan): a short card that leads to the conversation.
 */
const props = defineProps<{ proposal: PlanDraftProposal; busy?: boolean; elsewhere?: boolean }>()
const emit = defineEmits<{ ask: [] }>()
const words = useDraftWords()
const { t } = words
const accept = useAcceptProposalMutation()
const reject = useRejectProposalMutation()
const failure = ref<string | null>(null)
// decided in another tab: the card says so itself
watch(
  () => props.proposal.status,
  () => (failure.value = null),
)

const p = computed(() => props.proposal)
const draft = computed(() => p.value.payload.draft)
const pending = computed(() => p.value.status === 'pending')
const over = computed(() => pending.value && p.value.applicable === false)
const fold = computed(() => p.value.status === 'rejected' || p.value.status === 'superseded')
const working = computed(() => accept.isPending.value || reject.isPending.value)
const state = computed(() => (pending.value && props.busy ? 'busy' : p.value.status))
const status = computed(() => {
  switch (p.value.status) {
    case 'accepted':
      return { label: t('coach.proposal.status.accepted'), tone: 'ok' as const }
    case 'rejected':
      return { label: t('coach.draft.status.rejected') }
    case 'superseded':
      return { label: t('coach.proposal.status.superseded') }
    default:
      return props.busy ? { label: t('coach.answering'), tone: 'coach' as const } : { label: t('coach.draft.status.pending'), tone: 'coach' as const }
  }
})
const table = computed(() => (fold.value || props.elsewhere ? null : words.table(draft.value)))
/** the weeks whose sessions are written out under them; none, so the whole plan is one table */
const open = ref<number[]>([])
// the coach writes these as Markdown; the card has room for plain sentences only
const lead = computed(() => {
  const text = plainText(p.value.summary ?? '')
  return text ? { label: t(p.value.payload.draft_version > 1 ? 'coach.draft.changes' : 'coach.draft.idea'), text } : undefined
})
const notes = computed(() => {
  const out: { label: string; text: string }[] = []
  if (!props.elsewhere) {
    for (const [label, said] of [[t('coach.draft.why'), p.value.payload.why], [t('coach.proposal.givesUp'), p.value.payload.gives_up]] as const) {
      const text = plainText(said ?? '')
      if (text) out.push({ label, text })
    }
  }
  const beside = pending.value ? words.neighbours(p.value) : []
  if (beside.length) out.push({ label: t('coach.draft.note'), text: beside.join(' ') })
  return out
})
const result = computed(() => {
  if (failure.value) return failure.value
  if (p.value.status === 'accepted') return t('coach.draft.saved', { date: date(draft.value.start_date) })
  return over.value ? t('coach.draft.over') : null
})

async function onAccept(): Promise<void> {
  failure.value = null
  try {
    await accept.mutateAsync(p.value.id)
  } catch (error) {
    const code = toApiError(error).code
    failure.value = t(`coach.draft.refused.${code && ['day_is_over', 'not_pending', 'plan_refused'].includes(code) ? code : 'other'}`)
  }
}
async function onReject(): Promise<void> {
  failure.value = null
  try {
    await reject.mutateAsync({ id: p.value.id })
  } catch (error) {
    failure.value = t(`coach.draft.refused.${toApiError(error).code === 'not_pending' ? 'not_pending' : 'other'}`)
  }
}
</script>

<template>
  <MpPlanDraft
    :state="state"
    :eyebrow="t('coach.draft.eyebrow', { n: p.payload.draft_version })"
    :title="draft.title"
    :sub="words.sub(p)"
    :status="status"
    :lead="lead"
    :facts="fold ? undefined : words.facts(draft)"
    :season="fold ? undefined : words.season(draft)"
    :notes="notes"
    :fold="fold"
  >
    <template v-if="table" #weeks><MpPlanWeeks v-model:open="open" v-bind="table" :total="t('coach.draft.total')" :all="t('coach.draft.all')" :none="t('coach.draft.none')" /></template>
    <template v-if="pending" #actions>
      <MpButton v-if="elsewhere && p.thread_id" variant="secondary" icon="regular-chat-circle-dots" :to="{ name: 'coach-thread', params: { id: String(p.thread_id) } }">{{ t('coach.draft.toThread') }}</MpButton>
      <template v-else-if="!elsewhere">
        <MpButton v-if="!over" variant="primary" icon="bold-check" :loading="accept.isPending.value" :disabled="busy || working" @click="onAccept">{{ t('coach.draft.accept') }}</MpButton>
        <MpButton variant="secondary" icon="regular-chat-circle-dots" :disabled="busy || working" @click="emit('ask')">{{ t('coach.draft.ask') }}</MpButton>
        <MpButton variant="ghost" :loading="reject.isPending.value" :disabled="busy || working" @click="onReject">{{ t('coach.draft.reject') }}</MpButton>
      </template>
    </template>
    <template v-if="result" #result>
      <span>{{ result }}</span>
      <MpButton v-if="p.status === 'accepted'" variant="secondary" size="sm" icon="regular-calendar-dots" :to="{ name: 'plan', query: p.training_plan_id ? { plan: String(p.training_plan_id) } : {} }">{{ t('coach.draft.toPlan') }}</MpButton>
    </template>
  </MpPlanDraft>
</template>
