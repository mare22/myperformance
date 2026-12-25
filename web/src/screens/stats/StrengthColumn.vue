<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import type { Muscle, MuscleRow, OverviewExercise, StrengthOverviewPayload } from '../../api/strength'
import { MpButton, MpCard, MpChip, MpEmpty, MpFold, MpInput, MpInputGroup, MpLiftRow, MpList, MpMuscles, MpRecord, MpRecords, MpSection, type MuscleRing } from '../../components/ui'
import { dateWeekday, num, time } from '../../lib/format'
import { arcOf, foldText, muscleLists, pageLists, searchExercises } from '../../lib/strengthPage'
import { liftDate, liftName, useStrengthWords } from '../strength/strength'
import StrengthMuscleSheet from './StrengthMuscleSheet.vue'
import { exerciseLink, sessionLink, useLiftWords } from './strengthTab'

/**
 * The Strength page itself (theme tpl-snaga), one column: the search, the pinned muscles as
 * rings, the last session with all its exercises, the records of the last weeks, then every other
 * regular exercise with the rest folded under "Ostalo". A muscle (a ring, or a name in the sheet
 * behind "Svi") narrows the list to that muscle's exercises, the ones it leads and the ones it
 * only helps in; that choice is the URL's `muscle`. Typing in the search shows the matching
 * exercises alone. `beside`: an exercise is open next to the column, and `openId` is its row.
 * What was typed (`search`) and whether "Ostalo" is open (`otherOpen`) are the screen's to keep:
 * the column goes away while an exercise fills a phone's screen, and comes back as it was.
 */
const props = defineProps<{ page: StrengthOverviewPayload; beside?: boolean; openId?: number | null }>()
const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const words = useStrengthWords()
const lift = useLiftWords()

const bounds = computed(() => props.page.bounds)

/* ---- the muscle filter: one choice in the URL, as the other tabs keep theirs ----------------- */
const muscle = computed<Muscle | null>({
  get: () => {
    const raw = route.query.muscle
    const value = Array.isArray(raw) ? raw[0] : raw
    return props.page.muscles.find((m) => m.muscle === value)?.muscle ?? null
  },
  set: (value) => {
    const query = { ...route.query }
    if (value) query.muscle = value
    else delete query.muscle
    void router.replace({ query })
  },
})
function toggleMuscle(key: string): void {
  muscle.value = muscle.value === key ? null : (key as Muscle)
}

/* ---- rings ---------------------------------------------------------------------------------------- */
function reading(m: MuscleRow): string {
  const name = words.muscleLabel(m.muscle)
  if (m.days === null) return t('screens.stats.strengthTab.ring.never', { name })
  return t('screens.stats.strengthTab.ring.label', { name, age: lift.ago(m.days), n: num(m.hard_sets) })
}
/** Under a ring there is room for one short word: the muscles with a long name have a shorter one for it. */
const ringName = (m: Muscle) => (te(`screens.stats.strengthTab.ringName.${m}`) ? t(`screens.stats.strengthTab.ringName.${m}`) : words.muscleLabel(m))
const rings = computed<MuscleRing[]>(() =>
  props.page.muscles
    .filter((m) => m.pinned)
    .map((m) => ({
      key: m.muscle,
      name: ringName(m.muscle),
      value: arcOf(m.hard_sets, bounds.value.full_sets),
      display: m.days === null ? undefined : num(m.days),
      fade: m.state ?? undefined,
      label: reading(m),
    })),
)
const sheetOpen = ref(false)

/* ---- rows ----------------------------------------------------------------------------------------- */
function row(e: OverviewExercise, aged: boolean) {
  const set = lift.setParts(e.top, { added: e.added_load, side: 'words' })
  return {
    id: e.user_exercise_id,
    bind: {
      title: liftName(e),
      sub: aged ? lift.age(e.days, e.last_date, props.page.today, bounds.value.date_after_days) : undefined,
      value: set.value,
      unit: set.unit,
      valueSub: set.sub,
      trend: e.trend,
      direction: e.direction,
      trendLabel: lift.direction(e.direction),
      selected: !!props.beside && e.user_exercise_id === props.openId,
      to: exerciseLink(e.user_exercise_id, props.beside, muscle.value),
    },
  }
}
const aged = (list: OverviewExercise[]) => list.map((e) => row(e, true))

const lists = computed(() => pageLists(props.page.exercises, props.page.last_session?.user_exercise_ids ?? []))
const lastRows = computed(() => lists.value.last.map((e) => row(e, false)))
const regularRows = computed(() => aged(lists.value.regular))
const otherRows = computed(() => aged(lists.value.other))
const otherOpen = defineModel<boolean>('otherOpen', { default: false })

const session = computed(() => {
  const s = props.page.last_session
  if (!s) return null
  const day = dateWeekday(s.local_date)
  return { when: s.time ? `${day} · ${time(`${s.local_date}T${s.time}:00`)}` : day, to: sessionLink(s) }
})

const records = computed(() =>
  props.page.new_records.map((r) => {
    const set = lift.setParts(r.set, { added: props.page.exercises.find((e) => e.user_exercise_id === r.user_exercise_id)?.added_load, side: 'slash', shortReps: true })
    return { key: r.user_exercise_id, name: liftName(r), date: liftDate(r.local_date, props.page.today), value: set.value, unit: set.unit, note: set.sub, to: exerciseLink(r.user_exercise_id, props.beside, muscle.value) }
  }),
)

/* ---- a muscle's exercises ------------------------------------------------------------------------- */
const byMuscle = computed(() => {
  if (!muscle.value) return null
  const split = muscleLists(props.page.exercises, muscle.value)
  return { name: words.muscleLabel(muscle.value), primary: aged(split.primary), secondary: aged(split.secondary) }
})

/* ---- search ----------------------------------------------------------------------------------------- */
const query = defineModel<string>('search', { default: '' })
const searching = computed(() => foldText(query.value) !== '')
const found = computed(() => aged(searchExercises(props.page.exercises, query.value, words.muscleLabel)))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-3 lg:gap-4">
    <MpInputGroup icon="regular-magnifying-glass" size="lg" tone="strength">
      <MpInput v-model="query" type="search" size="lg" autocomplete="off" enterkeyhint="search" :aria-label="t('screens.stats.strengthTab.search')" />
      <template v-if="query" #trailing>
        <MpButton variant="ghost" size="sm" icon="regular-x" :label="t('screens.stats.strengthTab.clear')" @click="query = ''" />
      </template>
    </MpInputGroup>

    <template v-if="searching">
      <MpList v-if="found.length">
        <MpLiftRow v-for="r in found" :key="r.id" v-bind="r.bind" />
      </MpList>
      <MpEmpty v-else variant="dashed" size="sm" icon="duotone-magnifying-glass" tone="strength" :title="t('screens.stats.strengthTab.noMatch')" />
    </template>

    <template v-else>
      <MpSection variant="rule" :eyebrow="t('screens.stats.strengthTab.muscles')" :action-label="t('screens.stats.strengthTab.all')" @action="sheetOpen = true" />
      <MpMuscles :items="rings" :label="t('screens.stats.strengthTab.muscles')" :unit="t('screens.stats.strengthTab.day')" :selected="muscle" @select="toggleMuscle" />

      <template v-if="byMuscle">
        <div class="flex"><MpChip removable :text="byMuscle.name" @remove="muscle = null" /></div>
        <template v-if="byMuscle.primary.length">
          <MpSection variant="rule" :eyebrow="t('screens.stats.strengthTab.primary')" />
          <MpList>
            <MpLiftRow v-for="r in byMuscle.primary" :key="r.id" v-bind="r.bind" />
          </MpList>
        </template>
        <template v-if="byMuscle.secondary.length">
          <MpSection variant="rule" :eyebrow="t('screens.stats.strengthTab.secondary')" />
          <MpList>
            <MpLiftRow v-for="r in byMuscle.secondary" :key="r.id" v-bind="r.bind" />
          </MpList>
        </template>
        <MpEmpty v-if="!byMuscle.primary.length && !byMuscle.secondary.length" variant="dashed" size="sm" icon="duotone-barbell" tone="strength" :title="t('screens.stats.strengthTab.noMuscle')" />
      </template>

      <template v-else>
        <MpCard v-if="session" :title="t('screens.stats.strengthTab.gym')" :subtitle="session.when" icon="duotone-barbell" tone="strength" :action-label="session.to ? t('screens.stats.strengthTab.openSession') : undefined" :action-to="session.to">
          <MpList>
            <MpLiftRow v-for="r in lastRows" :key="r.id" v-bind="r.bind" />
          </MpList>
        </MpCard>

        <template v-if="records.length">
          <MpSection variant="rule" :eyebrow="t('screens.stats.strengthTab.newRecords')" />
          <MpRecords :label="t('screens.stats.strengthTab.newRecords')">
            <MpRecord v-for="r in records" :key="r.key" :name="r.name" :date="r.date" :value="r.value" :unit="r.unit" :note="r.note" :to="r.to" />
          </MpRecords>
        </template>

        <template v-if="regularRows.length || otherRows.length">
          <MpSection variant="rule" :eyebrow="t('screens.stats.strengthTab.exercises')" />
          <MpList>
            <MpLiftRow v-for="r in regularRows" :key="r.id" v-bind="r.bind" />
            <MpFold v-if="otherRows.length" v-model:open="otherOpen" variant="rows" :title="t('screens.stats.strengthTab.other')">
              <MpLiftRow v-for="r in otherRows" :key="r.id" v-bind="r.bind" />
            </MpFold>
          </MpList>
        </template>
      </template>
    </template>

    <StrengthMuscleSheet v-model:open="sheetOpen" :page="page" @select="(m) => (muscle = m)" />
  </div>
</template>
