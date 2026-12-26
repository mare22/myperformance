<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { CoachQuestion, QuestionAnswers } from '../../api/ai'
import { MpButton, MpField, MpInput, MpOption, MpQuestion } from '../../components/ui'

/**
 * The questions the coach asked with a form (ask_athlete): one at a time, a choice or several, or
 * the athlete's own words under "Something else"; any of them can be skipped. Sending makes them the
 * athlete's next message. `open` is false once the conversation went on (or cannot): the form is
 * then one line. What was picked stays here when a send fails.
 */
const props = defineProps<{
  items: CoachQuestion[]
  messageId: number
  open: boolean
  /** how it was answered: with the form, or with a message of their own */
  answered?: 'form' | 'words'
}>()
const emit = defineEmits<{ answer: [answers: QuestionAnswers] }>()
const { t } = useI18n()

const OTHER = 'other'
type Pick = string | number
const picks = ref<Record<string, Pick[]>>({})
const others = ref<Record<string, string>>({})
const at = ref(0)

const q = computed(() => props.items[Math.min(at.value, props.items.length - 1)]!)
const last = computed(() => at.value >= props.items.length - 1)
const picked = (id: string): Pick[] => picks.value[id] ?? []
const other = (id: string): string => (picked(id).includes(OTHER) ? (others.value[id] ?? '').trim() : '')
const has = (id: string): boolean => picked(id).some((v) => v !== OTHER) || other(id) !== ''

const pick = (v: Pick[]) => (picks.value = { ...picks.value, [q.value.id]: v })
const one = computed<Pick | null>({ get: () => picked(q.value.id)[0] ?? null, set: (v) => pick(v === null ? [] : [v]) })
const mark = (v: Pick, on: boolean) => pick([...picked(q.value.id).filter((x) => x !== v), ...(on ? [v] : [])])
/** the question's own options, then the way out of them */
const options = computed(() => [
  ...q.value.options.map((o, i) => ({ value: i as Pick, title: o.label, sub: o.description ?? undefined })),
  { value: OTHER as Pick, title: t('coach.questions.other'), sub: undefined },
])
const steps = computed(() => props.items.map((x, i) => ({ key: x.id, label: x.header, aria: t('coach.questions.step', { n: i + 1, name: x.header }), done: has(x.id) })))
const hint = computed(() => {
  const how = t(q.value.multi ? 'coach.questions.many' : 'coach.questions.one')
  return props.items.length > 1 ? `${t('coach.questions.at', { i: at.value + 1, n: props.items.length })} · ${how}` : how
})
const folded = computed(() => {
  if (props.open) return undefined
  const n = props.items.length
  const count = t('coach.questions.count', { n }, n)
  return props.answered ? `${count} · ${t(props.answered === 'form' ? 'coach.questions.answered' : 'coach.questions.inWords')}` : count
})

function next(): void {
  if (!last.value) at.value += 1
  else emit('answer', { message_id: props.messageId, items: props.items.map((x) => ({ id: x.id, picked: picked(x.id).filter((v): v is number => v !== OTHER), other: other(x.id) || null })) })
}
function skip(): void {
  picks.value = { ...picks.value, [q.value.id]: [] }
  next()
}
</script>

<template>
  <MpQuestion :label="t('coach.questions.label')" :question="q.question" :hint="hint" :steps="steps" :current="at" :folded="folded" @step="at = $event" @submit="has(q.id) && next()">
    <MpOption
      v-for="o in options"
      :key="`${q.id}-${o.value}`"
      v-model="one"
      :value="o.value"
      :title="o.title"
      :sub="o.sub"
      :multi="q.multi"
      :checked="picked(q.id).includes(o.value)"
      :name="`coach-${messageId}-${q.id}`"
      tone="coach"
      @update:checked="mark(o.value, $event)"
    />
    <MpField v-if="picked(q.id).includes(OTHER)" :label="t('coach.questions.yours')">
      <MpInput :key="q.id" v-model="others[q.id]" autocomplete="off" maxlength="500" enterkeyhint="next" />
    </MpField>
    <template #foot>
      <MpButton variant="ghost" @click="skip">{{ t('coach.questions.skip') }}</MpButton>
      <MpButton variant="primary" type="submit" :disabled="!has(q.id)">{{ t(last ? 'coach.questions.send' : 'coach.questions.next') }}</MpButton>
    </template>
  </MpQuestion>
</template>
