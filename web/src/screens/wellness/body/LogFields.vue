<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { JournalSymptom, JournalTraining, JournalType } from '../../../api/wellness'
import { MpChipRow, MpField, MpInput } from '../../../components/ui'
import type { LogDraft } from '../../../lib/body'
import LogScale from './LogScale.vue'
import { useBodyWords } from './words'

/**
 * What a day's row holds, the same in the form of a row and in the form that opens a record: the
 * 0-10 rating, the taps under it (an injury: how training went, one choice that can be cleared; an
 * illness: what was felt, any number) and the text. The choices offered are the API's lists.
 * `errors` are the API's refusal codes by field.
 */
const props = defineProps<{
  type: JournalType
  trainings: JournalTraining[]
  symptoms: JournalSymptom[]
  last?: { rating: number } | null
  textLabel: string
  errors?: Record<string, string>
}>()
const draft = defineModel<LogDraft>({ required: true })
const { t } = useI18n()
const words = useBodyWords()
const illness = computed(() => props.type === 'illness')

function field<K extends keyof LogDraft>(key: K) {
  return computed<LogDraft[K]>({
    get: () => draft.value[key],
    set: (value) => (draft.value = { ...draft.value, [key]: value }),
  })
}
const rating = field('rating')
const training = field('training')
const felt = field('symptoms')
const note = field('note')

const trainingOptions = computed(() => props.trainings.map((k) => ({ value: k, label: t(`wellness.body.log.trainings.${k}`), tone: 'watch' as const })))
const symptomOptions = computed(() => props.symptoms.map((k) => ({ value: k, label: t(`wellness.body.log.symptomWords.${k}`), tone: 'watch' as const })))
</script>

<template>
  <MpField :label="t(`wellness.body.log.${illness ? 'illness' : 'injury'}Scale`)" label-tag="span" :error="words.refusal(errors?.rating)">
    <LogScale v-model="rating" :type="type" :last="last" />
  </MpField>
  <MpField v-if="illness" :label="t('wellness.body.log.symptoms')" label-tag="span" :error="words.refusal(errors?.symptoms)">
    <MpChipRow v-model="felt" :label="t('wellness.body.log.symptoms')" :options="symptomOptions" multiple wrap />
  </MpField>
  <MpField v-else :label="t('wellness.body.log.training')" label-tag="span" :error="words.refusal(errors?.training)">
    <MpChipRow v-model="training" :label="t('wellness.body.log.training')" :options="trainingOptions" clearable wrap />
  </MpField>
  <MpField :label="textLabel" :error="words.refusal(errors?.note)">
    <MpInput v-model="note" multiline :rows="4" />
  </MpField>
</template>
