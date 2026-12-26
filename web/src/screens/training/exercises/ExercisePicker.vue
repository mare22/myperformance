<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { strengthKeys, useExercisePickerQuery, type ExerciseOption, type ExercisePickerPayload } from '../../../api/strength'
import { MpButton, MpCardNote, MpEmpty, MpInput, MpInputGroup, MpList, MpMuscleArt, MpRow, MpSheet, MpSkeletonRow } from '../../../components/ui'
import { matchesSearch, searchKey } from '../../../lib/strengthPage'
import { liftDate, liftName } from '../../strength/strength'
import { useExercises } from './useExercises'

/**
 * The exercise to add, or to put in place of another: the trained ones first, the most recent on
 * top, and a search over the athlete's own book and the catalogue in both languages. A name that
 * nothing has can be added as it is typed and becomes the athlete's own exercise. The server keeps
 * exercises by their English name and refuses one with Serbian letters: that is said here instead.
 * Without a connection the search runs over the exercises that were listed here before, and a name
 * can still be added.
 */
const { t } = useI18n()
const exercises = useExercises()

const open = computed({ get: () => exercises.picker.value.open, set: (on) => !on && exercises.leavePicker() })
const change = computed(() => exercises.picker.value.change !== null)
const q = ref('')
watch(open, (on) => {
  if (on) q.value = exercises.picker.value.search
})

const query = useExercisePickerQuery(q, open)
const name = computed(() => q.value.trim().replace(/\s+/g, ' '))
/** the answer is that of this search, not of the one before it */
const answered = computed(() => query.isSuccess.value && !query.isPlaceholderData.value)
/** no connection: the server is not asked before there is one */
const offline = computed(() => query.fetchStatus.value === 'paused' && !answered.value)
const cache = useQueryClient()
const recent = computed(() => (offline.value ? (cache.getQueryData<ExercisePickerPayload>(strengthKeys.picker(''))?.exercises ?? []) : []))
const rows = computed(() => {
  if (!offline.value) return query.data.value?.exercises ?? []
  return name.value === '' ? recent.value : recent.value.filter((row) => matchesSearch(searchKey([row.name, row.name_sr]), name.value))
})
/** the rows can be chosen from: they are what the search finds */
const settled = computed(() => answered.value || offline.value)
const known = computed(() => rows.value.some((row) => [row.name, row.name_sr].some((n) => n?.toLowerCase() === name.value.toLowerCase())))
const serbian = computed(() => /[čćžšđ]/i.test(name.value))
const addable = computed(() => settled.value && name.value !== '' && !known.value && !serbian.value)

const key = (row: ExerciseOption) => row.user_exercise_id ?? row.exercise_id ?? row.name
const choose = (option: ExerciseOption | string) => void exercises.pick(option)
function first(): void {
  if (!settled.value) return
  if (rows.value[0]) choose(rows.value[0])
  else if (addable.value) choose(name.value)
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t(change ? 'strength.card.change' : 'strength.card.add')" size="full">
    <div class="flex flex-col gap-3">
      <MpInputGroup icon="regular-magnifying-glass" size="lg">
        <MpInput
          v-model="q"
          type="search"
          maxlength="120"
          :autofocus="exercises.desktop.value || undefined"
          :placeholder="t('strength.card.picker.search')"
          :aria-label="t('strength.card.picker.search')"
          enterkeyhint="go"
          @keydown.enter.prevent="first"
        />
      </MpInputGroup>
      <MpList v-if="!offline && query.isPending.value" variant="plain"><MpSkeletonRow v-for="i in 5" :key="i" /></MpList>
      <MpEmpty v-else-if="!offline && query.isError.value" size="sm" icon="duotone-wifi-slash" tone="strength" :title="t('strength.card.picker.error')">
        <template #actions><MpButton size="sm" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <template v-else>
        <MpCardNote v-if="offline && recent.length">{{ t('strength.card.picker.recent') }}</MpCardNote>
        <MpEmpty v-else-if="offline" size="sm" icon="duotone-wifi-slash" tone="strength" :title="t('strength.card.picker.offline')" />
        <MpList v-if="rows.length || addable" variant="plain">
          <MpRow v-for="row in rows" :key="key(row)" as="button" :title="liftName(row)" :sub="row.last_date ? liftDate(row.last_date) : undefined" @click="choose(row)">
            <template #leading><MpMuscleArt :muscle="row.muscle" size="sm" /></template>
          </MpRow>
          <MpRow v-if="addable" as="button" icon="bold-plus" :title="t('strength.card.picker.new', { name })" @click="choose(name)" />
        </MpList>
        <MpCardNote v-if="settled && !rows.length && serbian">{{ t('strength.card.picker.english') }}</MpCardNote>
        <MpCardNote v-else-if="answered && !rows.length && !name">{{ t('strength.card.picker.none') }}</MpCardNote>
      </template>
    </div>
  </MpSheet>
</template>
