<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { useStrengthOverviewQuery, type StrengthOverviewPayload } from '../../api/strength'
import { MpButton, MpEmpty, MpPage, MpSkeleton, MpTopbarButton } from '../../components/ui'
import { PageAnalytics, PageTopbar } from '../../layouts/templates'
import { useStepBack } from '../strength/stepBack'
import { liftName } from '../strength/strength'
import { fromBreakpoint, useMedia } from '../training/useMedia'
import StatsTabs from './StatsTabs.vue'
import StrengthColumn from './StrengthColumn.vue'
import StrengthExercise from './StrengthExercise.vue'
import { STRENGTH_TAB } from './strengthTab'

/**
 * Statistika -> Snaga (`/statistika/snaga`, theme tpl-snaga) and one exercise
 * (`/snaga/vezba/:id`): both addresses are this one screen, so what was typed and opened on the
 * page is still there when an exercise is left.
 * On a phone the exercise is a screen of its own, and its back arrow returns to wherever it was
 * opened from (the page, a session's exercise sheet); an address opened directly goes back to the
 * page. On a wide window the page stands in a column and the exercise beside it: the one in the
 * address, else the first of the last session; choosing another changes only that pane.
 * "Wide" is the theme's `xl`, in script (which markup there is) and in the `xl:` classes below
 * (how it is laid out), so the two can never disagree about a window; from the theme's `2xl` the
 * pane holds its last session and its records side by side.
 */
const { t } = useI18n()
const route = useRoute()
const panes = useMedia(fromBreakpoint('xl'))
const paneRow = useMedia(fromBreakpoint('2xl'))

const query = useStrengthOverviewQuery()
const page = computed<StrengthOverviewPayload | undefined>(() => query.data.value)
const empty = computed(() => !!page.value && page.value.exercises.length === 0)

/** The exercise the address names. */
const routeId = computed(() => (route.name === 'strength-exercise' ? Number(route.params.id) : null))
/** The exercise beside the list: the address's, else the first of the last session. */
const paneId = computed(() => routeId.value ?? page.value?.last_session?.user_exercise_ids[0] ?? page.value?.exercises[0]?.user_exercise_id ?? null)
/** The exercise fills the screen: the phone, and any window too narrow for two panes. */
const alone = computed(() => routeId.value !== null && !panes.value)

/* what the page holds while an exercise is open in its place */
const search = ref('')
const otherOpen = ref(false)

/* ---- the exercise as its own screen ---------------------------------------------------------------- */
const named = ref<string | null>(null)
const title = computed(() => {
  const row = page.value?.exercises.find((e) => e.user_exercise_id === routeId.value)
  return row ? liftName(row) : (named.value ?? t('strength.exercise.title'))
})
const back = useStepBack(STRENGTH_TAB)

/* ---- the row the pane's exercise has in the list --------------------------------------------------- */
/** The id the open exercise's payload carries: an address may name another book entry of the same exercise. */
const shownId = ref<number | null>(null)

/* ---- the pane: another exercise starts at its top ---------------------------------------------------- */
const pane = ref<HTMLElement | null>(null)
watch(paneId, async () => {
  await nextTick()
  pane.value?.scrollTo({ top: 0 })
})
</script>

<template>
  <template v-if="alone && routeId !== null">
    <PageTopbar :title="title">
      <template #lead><MpTopbarButton icon="regular-caret-left" :label="t('ui.back')" @click="back" /></template>
    </PageTopbar>
    <MpPage>
      <StrengthExercise :id="routeId" @named="named = $event" />
    </MpPage>
  </template>

  <PageAnalytics v-else :title="t('screens.stats.title')" :eyebrow="t('screens.stats.title')" eyebrow-tone="strength" :heading="t('screens.stats.strength')">
    <template #tabs><StatsTabs current="snaga" /></template>
    <template #hero>
      <MpEmpty v-if="query.isError.value && !page" variant="card" tone="strength" icon="duotone-wifi-slash" :title="t('screens.stats.error.title')" :text="t('screens.stats.error.text')">
        <template #actions><MpButton variant="secondary" icon="regular-arrow-clockwise" @click="query.refetch()">{{ t('common.retry') }}</MpButton></template>
      </MpEmpty>
      <div v-else-if="!page" class="flex min-w-0 flex-col gap-3 lg:gap-4 xl:grid xl:grid-cols-[400px_minmax(0,1fr)] xl:items-start xl:gap-8" aria-busy="true">
        <div class="flex min-w-0 flex-col gap-3 lg:gap-4">
          <MpSkeleton shape="btn" />
          <MpSkeleton shape="card" />
          <MpSkeleton shape="card" />
        </div>
        <div class="hidden min-w-0 flex-col gap-4 xl:flex">
          <MpSkeleton shape="card" />
          <MpSkeleton shape="chart" />
        </div>
      </div>
      <MpEmpty v-else-if="empty" variant="card" tone="strength" icon="duotone-barbell" :title="t('screens.stats.strengthTab.empty')">
        <template #actions><MpButton variant="secondary" icon="bold-plus" :to="{ name: 'strength-new' }">{{ t('strength.new.title') }}</MpButton></template>
      </MpEmpty>
      <div v-else class="min-w-0 xl:grid xl:grid-cols-[400px_minmax(0,1fr)] xl:items-start xl:gap-8">
        <StrengthColumn v-model:search="search" v-model:other-open="otherOpen" :page="page" :beside="panes" :open-id="shownId ?? paneId" />
        <div
          v-if="panes && paneId !== null"
          ref="pane"
          class="min-w-0 xl:sticky xl:top-[calc(var(--topbar-h)+20px)] xl:max-h-[calc(100dvh-var(--topbar-h)-40px)] xl:overflow-y-auto"
        >
          <StrengthExercise :id="paneId" pane :row="paneRow" @shown="shownId = $event" />
        </div>
      </div>
    </template>
  </PageAnalytics>
</template>
