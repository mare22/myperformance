<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import { MpAlert, MpButton, MpCard, MpCardNote, MpEmpty, MpSkeleton, MpTopbarButton } from '../../components/ui'
import { PageDetail } from '../../layouts/templates'
import { useActivityQuery } from '../../api/training/queries'
import { toApiError } from '../../api/errors'
import ActivityCharts from './activity/ActivityCharts.vue'
import ActivityDay from './activity/ActivityDay.vue'
import ActivityEditSheet from './activity/ActivityEditSheet.vue'
import ActivityEfforts from './activity/ActivityEfforts.vue'
import ActivityHero from './activity/ActivityHero.vue'
import ActivityMetrics from './activity/ActivityMetrics.vue'
import ActivitySplits from './activity/ActivitySplits.vue'
import ActivityZones from './activity/ActivityZones.vue'
import ExerciseEditorDialogs from './exercises/ExerciseEditorDialogs.vue'
import ExerciseEditorScreen from './exercises/ExerciseEditorScreen.vue'
import ExercisesSection from './exercises/ExercisesSection.vue'
import { provideExercises } from './exercises/useExercises'
import { useTrainingWords } from './shared'
import { isGym } from '../../lib/sport'
import { beforeActivity, strengthBeforeActivity } from '../../router/previous'
import { useStepBack } from '../strength/stepBack'
import RpeCard from '../wellness/rpe/RpeCard.vue'
import { useInboxQuery } from '../../api/wellness'

/**
 * One session (theme tpl-activity), `/training/:id`: the route map hero with a one-tap map/numbers
 * switch (`?view=stats`), the headline numbers, the medals, the exercises of a gym session across the
 * whole width (their editor, `?edit=exercises`, stands in place of this page on the phone, which is
 * only hidden meanwhile and found again as it was left), then two columns from 1024 px - the
 * kilometres, the heart rate / pace / altitude charts on one pointer that moves a marker on the map,
 * the laps; and the zones, best efforts, metrics with their explanations, how it felt and that day.
 * Older / newer sessions at the bottom. Keyed by id: the next session never shows the previous one's
 * numbers while it loads.
 */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const words = useTrainingWords()
const route = useRoute()
const router = useRouter()

const id = computed(() => Number(props.id))
const query = useActivityQuery(id)
const payload = computed(() => query.data.value)
const a = computed(() => payload.value?.activity)
const notFound = computed(() => query.isError.value && toApiError(query.error.value).status === 404)

const view = computed<'map' | 'stats'>({
  get: () => (route.query.view === 'stats' ? 'stats' : 'map'),
  set: (v) => void router.replace({ query: { ...route.query, view: v === 'stats' ? 'stats' : undefined } }),
})
const marker = ref<[number, number] | null>(null)
watch(id, () => (marker.value = null))
/**
 * "How was it?" leads the session while To log asks for its rating (48 h from its start, the
 * server's rule: today first), else it sits with how it felt. Decided once per activity, so a
 * rating does not move the card under the thumb.
 */
const inbox = useInboxQuery()
const rateFirst = ref<{ id: number; first: boolean } | null>(null)
watch(
  [payload, () => inbox.data.value, () => inbox.isError.value],
  ([p, box, failed]) => {
    if (!p || rateFirst.value?.id === p.activity.id || (!box && !failed)) return
    rateFirst.value = { id: p.activity.id, first: !!box?.items.some((i) => i.key === `activity/${p.activity.id}` && i.needs.includes('rpe')) }
  },
  { immediate: true },
)
const rpeFirst = computed(() => rateFirst.value?.id === id.value && rateFirst.value.first)
const rpePlaced = computed(() => rateFirst.value?.id === id.value)

/** The address the screen was opened from. */
const opener = () => (typeof window !== 'undefined' ? ((window.history.state?.back as string | null | undefined) ?? null) : null)
/** Back to the feed as the user left it (its filters are in its URL), else the plain feed. */
const back = computed<RouteLocationRaw>(() => {
  const prev = opener()
  return prev && beforeActivity(prev) ? prev : { name: 'feed' }
})
/**
 * Opened from the Strength page or one exercise of it (a session, a record), the arrow is a step
 * back in the history instead: that screen is found as it was left, and its own arrow, a step back
 * too, still leads where it led.
 */
const fromStrength = strengthBeforeActivity(opener() ?? '')
const stepBack = useStepBack(back)
const title = computed(() => (a.value ? words.title(a.value) : t('screens.activity.title')))
const sub = computed(() => (a.value ? `${words.when(a.value)} · ${words.sport(a.value.sport_type)}` : undefined))
const gym = computed(() => !!payload.value && isGym(payload.value.activity.sport_type))
const exercises = provideExercises(() => id.value, () => gym.value)
const phoneEditor = computed(() => exercises.editing.value && !exercises.desktop.value)
/** "Edit": a treadmill session's name, distance and climb, from its display. */
const editOpen = ref(false)
watch(id, () => (editOpen.value = false))
const neighbour = (n: number | null | undefined) => (n ? { name: 'activity', params: { id: n }, query: route.query.view ? { view: route.query.view } : {} } : undefined)
</script>

<template>
  <div :class="phoneEditor ? 'hidden' : 'contents'">
    <PageDetail :title="title" :sub="sub" :back="back">
      <template v-if="fromStrength" #lead><MpTopbarButton icon="regular-caret-left" :label="t('ui.back')" @click="stepBack" /></template>
      <template v-if="payload" #actions>
        <MpButton v-if="payload.edit.editable" variant="ghost" size="sm" icon="regular-pencil-simple" @click="editOpen = true">{{ t('screens.activity.edit.button') }}</MpButton>
        <div class="hidden lg:flex items-center gap-2">
          <MpButton variant="ghost" size="sm" icon="regular-caret-left" :to="neighbour(payload.neighbours.prev_id)" :disabled="!payload.neighbours.prev_id">{{ t('screens.activity.nav.prev') }}</MpButton>
          <MpButton variant="ghost" size="sm" icon-end="regular-caret-right" :to="neighbour(payload.neighbours.next_id)" :disabled="!payload.neighbours.next_id">{{ t('screens.activity.nav.next') }}</MpButton>
        </div>
      </template>

      <template #hero>
        <template v-if="query.isPending.value">
          <MpSkeleton shape="card" />
          <MpSkeleton shape="row" />
        </template>
        <MpEmpty v-else-if="notFound" variant="card" tone="run" icon="duotone-path" :title="t('screens.activity.notFound.title')" :text="t('screens.activity.notFound.text')">
          <template #actions><MpButton variant="secondary" :to="{ name: 'feed' }">{{ t('screens.activity.notFound.back') }}</MpButton></template>
        </MpEmpty>
        <MpEmpty v-else-if="query.isError.value" variant="card" tone="danger" icon="duotone-wifi-slash" :title="t('screens.activity.error.title')" :text="t('screens.activity.error.text')">
          <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('screens.activity.error.retry') }}</MpButton></template>
        </MpEmpty>
        <ActivityHero v-else-if="payload" v-model:view="view" :payload="payload" :marker="marker" />
      </template>

      <template v-if="payload" #headline>
        <MpAlert v-if="payload.derived.pending" tone="info" variant="compact" :text="t('screens.activity.pending')" />
        <ActivityEfforts :efforts="payload.best_efforts" part="medals" />
        <ExercisesSection v-if="gym" />
      </template>

      <template v-if="payload">
        <RpeCard v-if="rpeFirst" :activity-id="id" />
        <ActivitySplits :payload="payload" />
        <ActivityCharts :payload="payload" @marker="(p) => (marker = p)" />
        <MpCard v-if="payload.activity.description" size="sm">
          <MpCardNote>{{ payload.activity.description }}</MpCardNote>
        </MpCard>
      </template>

      <template v-if="payload" #aside>
        <ActivityZones :zones="payload.zones.hr" kind="hr" />
        <ActivityZones :zones="payload.zones.pace" kind="pace" />
        <ActivityEfforts :efforts="payload.best_efforts" part="list" />
        <ActivityMetrics :payload="payload" />
        <RpeCard v-if="rpePlaced && !rpeFirst" :activity-id="id" />
        <ActivityDay :payload="payload" part="day" />
        <div class="grid grid-cols-2 gap-2" role="navigation" :aria-label="t('screens.activity.nav.label')">
          <MpButton variant="secondary" icon="regular-caret-left" :to="neighbour(payload.neighbours.prev_id)" :disabled="!payload.neighbours.prev_id">{{ t('screens.activity.nav.prev') }}</MpButton>
          <MpButton variant="secondary" icon-end="regular-caret-right" :to="neighbour(payload.neighbours.next_id)" :disabled="!payload.neighbours.next_id">{{ t('screens.activity.nav.next') }}</MpButton>
        </div>
        <ActivityEditSheet v-if="payload.edit.editable" v-model:open="editOpen" :payload="payload" />
      </template>
    </PageDetail>
  </div>
  <ExerciseEditorScreen v-if="phoneEditor" />
  <ExerciseEditorDialogs v-if="gym" />
</template>
