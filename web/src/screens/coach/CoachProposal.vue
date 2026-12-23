<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAcceptProposalMutation, useRejectProposalMutation, type ChangeProposal } from '../../api/ai'
import { toApiError } from '../../api/errors'
import { MpButton, MpProposal } from '../../components/ui'
import { date } from '../../lib/format'
import { plainText } from '../../lib/markdown'
import { useCoachWords } from './coach'

/**
 * A plan change the coach proposed, inside the answer that made it:
 * the diff, why and what it gives up, then Prihvati / Odbij - or what became of it. Nothing in a
 * plan changes before Prihvati; Prihvati applies all of it or nothing, and only while the plan is
 * as the coach saw it (otherwise the server says what moved, drawn on the changed rows).
 */
const props = defineProps<{ proposal: ChangeProposal }>()
const { t } = useI18n()
const words = useCoachWords()
const accept = useAcceptProposalMutation()
const reject = useRejectProposalMutation()
const appliedText = ref<string | null>(null)
const failure = ref<string | null>(null)

const p = computed(() => props.proposal)
const stale = computed(() => p.value.status === 'pending' && (p.value.applicable === false || p.value.problems.length > 0))
const changes = computed(() => words.changes(p.value))
const sub = computed(() =>
  p.value.kind === 'training_plan'
    ? (p.value.payload.plan_title ?? undefined)
    : t('coach.proposal.week', { from: date(p.value.payload.week_start), to: date(p.value.payload.week_end) }),
)
const notes = computed(() => {
  const out: { label: string; text: string }[] = []
  // the coach writes these as Markdown; the card has room for plain sentences only
  const why = plainText(p.value.payload.why ?? '')
  if (why) out.push({ label: t('coach.proposal.why'), text: why })
  const givesUp = p.value.kind === 'training_plan' ? plainText(p.value.payload.gives_up ?? '') : ''
  if (givesUp) out.push({ label: t('coach.proposal.givesUp'), text: givesUp })
  return out
})
const status = computed(() => {
  if (stale.value) return { label: t('coach.proposal.status.stale'), tone: 'watch' as const }
  switch (p.value.status) {
    case 'accepted':
      return { label: t('coach.proposal.status.accepted'), tone: 'ok' as const }
    case 'rejected':
      return { label: t('coach.proposal.status.rejected') }
    case 'superseded':
      return { label: t('coach.proposal.status.superseded') }
    default:
      return { label: t('coach.proposal.status.pending'), tone: 'coach' as const }
  }
})
const result = computed(() => {
  switch (p.value.status) {
    case 'accepted':
      return appliedText.value
        ? t(`coach.proposal.done.${p.value.kind}`, { what: appliedText.value })
        : t(`coach.proposal.doneAt.${p.value.kind}`, { date: p.value.decided_at ? date(p.value.decided_at) : '—' })
    case 'rejected':
      return t('coach.proposal.rejectedText')
    case 'superseded':
      return t('coach.proposal.supersededText')
    default:
      return stale.value ? t('coach.proposal.staleText') : null
  }
})

async function onAccept(): Promise<void> {
  failure.value = null
  try {
    const res = await accept.mutateAsync(p.value.id)
    appliedText.value = words.applied(res.applied) || null
  } catch (error) {
    const code = toApiError(error).code
    // stale / day_is_over: the list refetches and the changed rows say what moved
    failure.value = t(`coach.proposal.refused.${code && ['stale', 'day_is_over', 'entry_in_use', 'not_pending'].includes(code) ? code : 'other'}`)
  }
}
async function onReject(): Promise<void> {
  failure.value = null
  try {
    await reject.mutateAsync({ id: p.value.id })
  } catch {
    failure.value = t('coach.proposal.refused.other')
  }
}
</script>

<template>
  <MpProposal
    :title="t(`coach.proposal.kind.${p.kind}`)"
    :sub="sub"
    :icon="p.kind === 'meal_plan' ? 'duotone-bowl-food' : 'duotone-calendar-dots'"
    :tone="p.kind === 'meal_plan' ? 'kcal' : 'coach'"
    :state="p.status"
    :status="status"
    :summary="plainText(p.summary ?? '') || undefined"
    :changes="changes"
    :notes="p.status === 'pending' ? notes : []"
  >
    <template v-if="p.status === 'pending'" #actions>
      <MpButton v-if="!stale" variant="soft" tone="coach" size="sm" icon="bold-check" :loading="accept.isPending.value" :disabled="reject.isPending.value" @click="onAccept">{{ t('coach.proposal.accept') }}</MpButton>
      <MpButton variant="ghost" size="sm" :loading="reject.isPending.value" :disabled="accept.isPending.value" @click="onReject">{{ t('coach.proposal.reject') }}</MpButton>
    </template>
    <template v-if="result || failure" #result>{{ failure ?? result }}</template>
  </MpProposal>
</template>
