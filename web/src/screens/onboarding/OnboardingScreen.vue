<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useAiSettingsQuery } from '../../api/ai'
import { toApiError } from '../../api/errors'
import { useAboutQuery, useNutritionGoalQuery, useTrainingProfileQuery } from '../../api/profile'
import { useSourcesQuery } from '../../api/sources'
import { MpAlert, MpButton, MpInfo, MpWizard } from '../../components/ui'
import { clearToasts } from '../../lib/toast'
import { useAuthStore } from '../../stores/auth'
import { describeCommonError } from '../auth/describeError'
import OnboardingDone from './OnboardingDone.vue'
import OnboardingWelcome from './OnboardingWelcome.vue'
import StepAbout from './StepAbout.vue'
import StepCoach from './StepCoach.vue'
import StepGoal from './StepGoal.vue'
import StepInfo from './StepInfo.vue'
import StepLoad from './StepLoad.vue'
import StepProfile from './StepProfile.vue'
import StepSource from './StepSource.vue'
import StepZones from './StepZones.vue'
import { after, before, stageOf, stageRoute, STEP_INFO, STEPS, type Stage, type StepKey } from './steps'
import { provideWizardStep } from './wizardStep'

/**
 * The first-run setup (`/onboarding/:step?`): the welcome, six steps, the end. A new account
 * is sent here by the router's guard until the setup is marked done ("Preskoči sve" on the
 * welcome and on the rail, "Otvori aplikaciju" at the end: POST /user/onboarding, then Danas);
 * an account that has been through it may open it by its address and finds it filled with what
 * is on file. The step is in the address, so back and a reload stay on it.
 *
 * This screen is the shell: where the run is, the step's title and "i", and the two buttons.
 * It loads what the steps work on once, on the way in, and hands each step its part; a step
 * tells the shell through `useWizardStep` whether it has something for "Dalje" to save and
 * which of the two buttons it has. "Dalje" saves a changed step and moves on only when the
 * save succeeded, and is off while the step's form cannot be saved as it stands; "Preskoči"
 * moves on and saves nothing. While a request of the step is under way both wait, and so do the
 * arrow and the rail.
 * The screen has no toast stack, and the forms shared with Podešavanja confirm a save with a
 * toast: those are dropped on every move, so none of them turns up on Danas later.
 */
const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const auth = useAuthStore()

const stage = computed<Stage>(() => stageOf(route.params.step))
const step = computed<StepKey | null>(() => (stage.value === 'welcome' || stage.value === 'done' ? null : stage.value))
const position = computed(() => (step.value ? STEPS.indexOf(step.value) + 1 : 0))

const profile = useTrainingProfileQuery()
const goal = useNutritionGoalQuery()
const sources = useSourcesQuery()
const ai = useAiSettingsQuery()
const about = useAboutQuery()
const loading = computed(() => [profile, goal, sources, ai, about].some((query) => query.data.value === undefined && query.isPending.value))

const rail = computed(() => STEPS.map((key) => ({ key, label: t(`onboarding.steps.${key}.name`), to: stageRoute(key) })))
const info = ref(false)

// ------------------------------------------------------------------ the two buttons
const open = provideWizardStep()
const foot = computed(() => open.value?.foot?.value ?? 'both')
const saving = ref(false)
const busy = computed(() => saving.value || (open.value?.form?.saving.value ?? false))
/** a request of the step is under way, from "Dalje" or from a button of its own: every way out waits for it */
const held = computed(() => busy.value || (open.value?.busy?.value ?? false))
/** what is typed cannot be saved as it stands: the fields say what is wrong and "Dalje" waits for it */
const blocked = computed(() => open.value?.form?.valid?.value === false)

async function go(to: Stage): Promise<void> {
  clearToasts()
  await router.push(stageRoute(to))
}
async function next(): Promise<void> {
  const current = step.value
  if (!current || held.value || blocked.value) return
  const form = open.value?.form
  if (form?.dirty.value) {
    saving.value = true
    try {
      if (!(await form.save())) return
    } finally {
      saving.value = false
    }
  }
  await go(after(current))
}
function skip(): void {
  if (step.value && !held.value) void go(after(step.value))
}

// ------------------------------------------------------------------ out of the setup, into the app
const leaving = ref(false)
const leaveError = ref('')
async function leave(): Promise<void> {
  if (leaving.value) return
  leaving.value = true
  leaveError.value = ''
  try {
    await auth.completeOnboarding()
    clearToasts()
    await router.replace({ name: 'today' })
  } catch (error) {
    leaveError.value = describeCommonError(toApiError(error), t)
  } finally {
    leaving.value = false
  }
}
watch(stage, () => {
  info.value = false
  leaveError.value = ''
})
onBeforeUnmount(clearToasts)
</script>

<template>
  <OnboardingWelcome v-if="stage === 'welcome'" :leaving="leaving" :error="leaveError" @leave="leave" />
  <OnboardingDone
    v-else-if="stage === 'done'"
    :profile="profile.data.value"
    :goal="goal.data.value"
    :sources="sources.data.value"
    :ai="ai.data.value"
    :about="about.data.value"
    :loading="loading"
    :leaving="leaving"
    :error="leaveError"
    @leave="leave"
  />
  <MpWizard
    v-else-if="step"
    :title="t(`onboarding.steps.${step}.title`)"
    :count="t('onboarding.count', { n: position, total: STEPS.length })"
    :total="STEPS.length"
    :done="position"
    :steps="rail"
    :steps-label="t('onboarding.title')"
    :back-to="stageRoute(before(step))"
    :back-label="t('ui.back')"
    :focus-key="step"
    :locked="held"
  >
    <template v-if="STEP_INFO.has(step)" #title-end><MpInfo :label="t('onboarding.info')" :expanded="info" @click="info = true" /></template>

    <StepLoad v-if="step === 'profile'" v-slot="{ data }" :data="profile.data.value" :pending="profile.isPending.value" @retry="profile.refetch()">
      <StepProfile :profile="data" />
    </StepLoad>
    <StepLoad v-else-if="step === 'zones'" v-slot="{ data }" :data="profile.data.value" :pending="profile.isPending.value" @retry="profile.refetch()">
      <StepZones :profile="data" />
    </StepLoad>
    <StepLoad v-else-if="step === 'goal'" v-slot="{ data }" :data="goal.data.value" :pending="goal.isPending.value" @retry="goal.refetch()">
      <StepGoal :goal="data" />
    </StepLoad>
    <StepLoad v-else-if="step === 'source'" v-slot="{ data }" :data="sources.data.value" :pending="sources.isPending.value" @retry="sources.refetch()">
      <StepSource :sources="data" :refreshing="sources.isFetching.value" @refresh="sources.refetch()" />
    </StepLoad>
    <StepLoad v-else-if="step === 'coach'" v-slot="{ data }" :data="ai.data.value" :pending="ai.isPending.value" @retry="ai.refetch()">
      <StepCoach :settings="data" />
    </StepLoad>
    <StepLoad v-else v-slot="{ data }" :data="about.data.value" :pending="about.isPending.value" @retry="about.refetch()">
      <StepAbout :about="data" />
    </StepLoad>

    <MpAlert v-if="leaveError" tone="watch" variant="compact" :text="leaveError" />
    <StepInfo v-if="STEP_INFO.has(step)" v-model:open="info" :term="t(`onboarding.steps.${step}.title`)" :text="t(`onboarding.steps.${step}.info`)" />

    <template #foot>
      <MpButton v-if="foot !== 'skip'" variant="primary" size="lg" :loading="busy" :disabled="held || blocked" @click="next">{{ t(after(step) === 'done' ? 'onboarding.finish' : 'onboarding.next') }}</MpButton>
      <MpButton v-if="foot !== 'next'" variant="ghost" :disabled="held" @click="skip">{{ t('onboarding.skip') }}</MpButton>
    </template>
    <template #rail-foot>
      <MpButton variant="ghost" :loading="leaving" :disabled="leaving || held" @click="leave">{{ t('onboarding.skipAll') }}</MpButton>
    </template>
  </MpWizard>
</template>
