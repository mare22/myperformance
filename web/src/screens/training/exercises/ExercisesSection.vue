<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { StrengthView } from '../../../api/strength'
import { MpAlert, MpButton, MpCard, MpCardNote, MpExerciseAdd, MpSection, MpSkeleton, MpStatus } from '../../../components/ui'
import { countOf } from '../../../lib/exerciseCards'
import { num } from '../../../lib/format'
import AiSetupSheet from '../../ai/AiSetupSheet.vue'
import { provideObradi } from '../../ai/useObradi'
import ExerciseCardView from './ExerciseCardView.vue'
import ExerciseConflict from './ExerciseConflict.vue'
import ExerciseEditCard from './ExerciseEditCard.vue'
import ExerciseEntry from './ExerciseEntry.vue'
import ExerciseWords from './ExerciseWords.vue'
import { useExercises } from './useExercises'

/**
 * The exercises of a gym activity on its page (the watch knows the time and the heart rate; what
 * was lifted is written here): one card for every exercise, one line for every set.
 * - Phone: the cards, all closed at first, any of them open in place; the editor is a screen of its
 *   own (ExerciseEditorScreen).
 * - From 1024 px: the list on the left and the chosen exercise open beside it. Editing happens in
 *   place: the open card gets its fields, the list follows with the live numbers.
 * - Before there are sets: ExerciseEntry.
 */
const { t } = useI18n()
const exercises = useExercises()
const obradi = provideObradi()

const editing = computed(() => exercises.desktop.value && exercises.editing.value)
const shown = computed(() => (editing.value ? exercises.drawn.value : exercises.cards.value))
const selected = computed(() => (editing.value ? exercises.edited.value?.key : exercises.current.value?.key))
const withCards = computed(() => editing.value || exercises.stage.value === 'cards')
const count = computed(() => countOf(shown.value))
const title = computed(() => (withCards.value ? t('strength.count.exercises', { n: num(count.value.exercises) }, count.value.exercises) : t('strength.activity.title')))
const sets = computed(() => (withCards.value ? t('strength.count.sets', { n: num(count.value.sets) }, count.value.sets) : undefined))
const editedAt = computed(() => exercises.edits.value.findIndex((card) => card.key === selected.value))

const choose = (key: string) => (editing.value ? exercises.chooseEdit(key) : exercises.choose(key))

const panel = ref<InstanceType<typeof ExerciseEditCard> | null>(null)
const list = ref<HTMLElement | null>(null)
const adder = ref<InstanceType<typeof MpExerciseAdd> | null>(null)
const section = ref<HTMLElement | null>(null)
const editor = ref<InstanceType<typeof MpButton> | null>(null)
let detach: (() => void) | null = null
onMounted(() => {
  detach = exercises.attach({
    focus(key, row, field) {
      if (key === null) (adder.value?.$el as HTMLElement | undefined)?.focus({ preventScroll: true })
      else if (row === undefined || !field) panel.value?.focusMore()
      else panel.value?.focus(row, field)
    },
    // the card itself stands beside the list: what may be out of sight is its row there
    show: () => list.value?.querySelector('[aria-current="true"]')?.scrollIntoView({ block: 'nearest' }),
    // the button of the section's head, or with nothing left to edit the first one of the form
    home: () => ((editor.value?.$el as HTMLElement | undefined) ?? section.value?.querySelector('button'))?.focus({ preventScroll: true }),
  })
})
onBeforeUnmount(() => detach?.())

/** What is lost with a write that was refused after it had waited: exercises can be opened again, a sentence is shown. */
const refused = computed(() =>
  exercises.refused.value.map((entry) => ({
    entry,
    cards: !!(entry.view as StrengthView | undefined)?.cards?.length,
    sentence: typeof entry.body?.['sentence'] === 'string' ? entry.body['sentence'] : null,
  })),
)
</script>

<template>
  <MpSkeleton v-if="exercises.query.isPending.value" shape="card" />
  <section v-else-if="exercises.block.value?.is_gym" ref="section" class="mt-2 flex flex-col gap-2 lg:gap-2.5">
    <MpSection variant="bar" :title="title" :count="sets">
      <template v-if="editing" #action>
        <MpButton @click="exercises.cancel">{{ t('strength.card.cancel') }}</MpButton>
        <MpButton variant="primary" :disabled="!exercises.dirty.value" :loading="exercises.saving.value" @click="exercises.save">{{ t('strength.card.save') }}</MpButton>
      </template>
      <template v-else-if="exercises.stage.value === 'cards'" #action>
        <MpButton v-if="!exercises.desktop.value" variant="ghost" @click="exercises.toggleAll">{{ t(exercises.allOpen.value ? 'strength.card.closeAll' : 'strength.card.openAll') }}</MpButton>
        <MpButton ref="editor" variant="ghost" icon="regular-pencil-simple" @click="exercises.edit()">{{ t('strength.card.edit') }}</MpButton>
      </template>
    </MpSection>

    <template v-if="!editing">
      <MpAlert
        v-for="{ entry, cards, sentence } in refused"
        :key="entry.id"
        tone="watch"
        :title="t(cards ? 'strength.card.refused.sets' : sentence !== null ? 'strength.card.refused.sentence' : 'strength.card.refused.delete')"
        :text="sentence ?? t('strength.card.refused.text')"
      >
        <template #actions>
          <MpButton v-if="cards" size="sm" @click="exercises.edit({ from: entry })">{{ t('strength.card.refused.open') }}</MpButton>
          <MpButton size="sm" variant="ghost" @click="exercises.discardWrite(entry)">{{ t('strength.card.refused.drop') }}</MpButton>
        </template>
      </MpAlert>
      <MpStatus v-if="exercises.waiting.value && exercises.stage.value !== 'words'" class="self-start" tone="info">{{ t('wellness.status.queued') }}</MpStatus>
    </template>
    <ExerciseConflict v-else />

    <div v-if="withCards && exercises.desktop.value" class="grid grid-cols-2 items-start gap-4">
      <div ref="list" class="flex flex-col gap-2">
        <ExerciseCardView v-for="card in shown" :key="card.key" variant="item" :card="card" :selected="card.key === selected" @click="choose(card.key)" />
        <MpExerciseAdd v-if="editing" ref="adder" @click="exercises.addExercise">{{ t('strength.card.add') }}</MpExerciseAdd>
        <ExerciseWords />
        <MpButton v-if="editing && exercises.exists.value" class="self-center" variant="ghost" size="sm" icon="regular-trash" @click="exercises.deleteOpen.value = true">{{ t('strength.card.deleteAll') }}</MpButton>
      </div>
      <ExerciseEditCard
        v-if="editing && exercises.edited.value"
        ref="panel"
        :key="exercises.edited.value.key"
        :card="exercises.edited.value"
        :first="editedAt === 0"
        :last="editedAt === exercises.edits.value.length - 1"
      />
      <ExerciseCardView v-else-if="!editing && exercises.current.value" variant="panel" :card="exercises.current.value" />
    </div>
    <div v-else-if="withCards" class="flex flex-col gap-2">
      <ExerciseCardView v-for="card in shown" :key="card.key" variant="fold" :card="card" />
      <ExerciseWords />
    </div>
    <MpCard v-else-if="exercises.stage.value === 'empty'">
      <MpCardNote v-if="exercises.words.value !== null" words>{{ exercises.words.value }}</MpCardNote>
      <MpCardNote>{{ t('strength.activity.noExercises') }}</MpCardNote>
      <MpButton variant="ghost" block icon="bold-plus" @click="exercises.edit({ pick: true })">{{ t('strength.card.byHand') }}</MpButton>
    </MpCard>
    <ExerciseEntry v-else />
  </section>
  <AiSetupSheet v-model:open="obradi.setupOpen.value" />
</template>
