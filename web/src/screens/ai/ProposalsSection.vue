<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { aiKeys, fetchProposal, isPlanDraft, useProposalsQuery, type Proposal, type ProposalKind } from '../../api/ai'
import { MpSection } from '../../components/ui'
import CoachPlanDraft from '../coach/CoachPlanDraft.vue'
import CoachProposal from '../coach/CoachProposal.vue'

/**
 * The coach's plan changes waiting for Accept / Reject, outside the chat: on Today every kind, on
 * the Meal plan screen the meal plan's (`kind`). Each is the same proposal block the chat draws
 * (CoachProposal: the diff in words, why, what it gives up, Accept / Reject), so a proposal looks
 * and acts the same wherever it is decided; a whole plan's draft is a short card that leads to its
 * conversation, where it is read and changed. One decided here stays in place with what became of it
 * until the screen is left (the pending list no longer has it). Nothing is drawn while none waits.
 */
const props = defineProps<{ kind?: ProposalKind }>()
const { t } = useI18n()
const qc = useQueryClient()
const query = useProposalsQuery({ status: 'pending' })
const pending = computed(() => (query.data.value?.proposals ?? []).filter((p) => p.status === 'pending' && (!props.kind || p.kind === props.kind)))

/** proposals seen pending on this screen and decided since: shown as they ended */
const decided = ref(new Map<number, Proposal>())
let seen = new Set<number>()
watch(pending, (list) => {
  const now = new Set(list.map((p) => p.id))
  for (const id of seen) {
    if (now.has(id) || decided.value.has(id)) continue
    void qc.fetchQuery({ queryKey: aiKeys.proposal(id), queryFn: ({ signal }) => fetchProposal(id, signal) }).then(
      (p) => (decided.value = new Map([...decided.value, [id, p]])),
      () => undefined,
    )
  }
  seen = new Set([...seen, ...now])
})
const shown = computed(() => {
  const out = [...pending.value]
  for (const p of decided.value.values()) if (!out.some((x) => x.id === p.id)) out.push(p)
  return out.sort((a, b) => b.id - a.id)
})
</script>

<template>
  <template v-if="shown.length">
    <MpSection :eyebrow="t('proposals.eyebrow')" eyebrow-tone="coach" :title="pending.length ? t('proposals.title', { n: pending.length }, pending.length) : t('proposals.decided')" title-tag="h2" />
    <template v-for="p in shown" :key="p.id">
      <CoachPlanDraft v-if="isPlanDraft(p)" :proposal="p" elsewhere />
      <CoachProposal v-else :proposal="p" />
    </template>
  </template>
</template>
