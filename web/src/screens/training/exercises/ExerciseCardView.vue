<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ExerciseCard } from '../../../api/strength'
import { MpButton, MpExercise, MpExerciseSets } from '../../../components/ui'
import { exerciseLink } from '../../stats/strengthTab'
import { liftName } from '../../strength/strength'
import { useExercises } from './useExercises'
import { useExerciseWords } from './words'

/**
 * One exercise of the session, to be read: a card that opens in place (`fold`, the phone), a row of
 * the desktop's list (`item`: listen to `click`) or the card that stands open beside it (`panel`).
 * Every exercise is drawn by this one component from its card; nothing here asks which exercise it is.
 */
const props = defineProps<{ card: ExerciseCard; variant: 'fold' | 'item' | 'panel'; selected?: boolean }>()
const { t } = useI18n()
const words = useExerciseWords()
const exercises = useExercises()

const head = computed(() => words.headline(props.card))
const name = computed(() => liftName(props.card))
const root = ref<InstanceType<typeof MpExercise> | null>(null)
const open = computed({
  get: () => exercises.open.value.has(props.card.key),
  async set(on: boolean) {
    exercises.setOpen(props.card.key, on)
    if (on) return
    // closed from its sticky head, far down its sets: the card stands right under the top bar
    await nextTick()
    ;(root.value?.$el as HTMLElement | undefined)?.scrollIntoView({ block: 'nearest' })
  },
})
const history = computed(() => (props.card.user_exercise_id === null ? undefined : exerciseLink(props.card.user_exercise_id)))
</script>

<template>
  <MpExercise
    ref="root"
    v-model:open="open"
    :variant="variant"
    :name="name"
    :sub="words.grey(card)"
    :muscle="card.muscle"
    :value="head.value"
    :unit="head.unit"
    :record="card.headline.record"
    :record-label="t('strength.card.record')"
    :selected="selected"
  >
    <MpExerciseSets
      :sets="words.readSets(card)"
      :label="name"
      :columns="words.columns(card, card.limb)"
      :weight-unit="t('strength.units.kg')"
      :count-unit="words.countUnit(card.count)"
      :added="card.added_load"
      :record-label="t('strength.card.record')"
    />
    <template #foot>
      <MpButton variant="ghost" icon="regular-pencil-simple" @click="exercises.edit({ key: card.key })">{{ t('strength.card.edit') }}</MpButton>
      <MpButton variant="ghost" icon="regular-chart-line-up" :to="history" :disabled="!history">{{ t('strength.card.history') }}</MpButton>
    </template>
  </MpExercise>
</template>
