<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useForgetAiSecretMutation, useUpdateAiSettingsMutation, type AiSettingsPayload } from '../../api/ai'
import { toApiError } from '../../api/errors'
import { MpAlert, MpButton, MpCard, MpField, MpInput, MpOption, MpWizardCommand, MpWizardFields } from '../../components/ui'
import { describeCommonError } from '../auth/describeError'
import { useAiCredential } from '../settings/aiCredential'
import StepInfo from './StepInfo.vue'
import { unprovedCredential } from './unproved'
import { useWizardStep, type WizardFoot } from './wizardStep'

/**
 * Step 5 of the first-run setup, "AI trener": whose account runs the coach (a Claude
 * subscription's token, or an API key), the credential, and the proof that it works. The logic
 * is the one of Podešavanja -> AI (`useAiCredential`); here "Poveži" is all of it in one press:
 * the kind of account is stored (only now: a new kind wipes the credential on file), then the
 * credential, then "Test veze" runs and is followed to its end. The coach is connected when the
 * test answered. A credential Claude refused is forgotten again, so the account never holds one
 * that is known not to work; any other failure keeps it and says why. The shell's ways out wait
 * only while the credential is being stored. The test can take long (it waits for the worker), so
 * the step can be left while it runs, and a step that is left then takes the unproved credential
 * with it. One that is on file unproved is not a connected coach: the form stays open.
 * The step is done by its own button, so it has "Preskoči" until the coach is connected and
 * "Dalje" after.
 */
type Kind = 'subscription' | 'api_key'
const props = defineProps<{ settings: AiSettingsPayload }>()
const { t } = useI18n()
const update = useUpdateAiSettingsMutation()
const forget = useForgetAiSecretMutation()
const credential = useAiCredential()
const unproved = unprovedCredential(() => forget.mutateAsync())
onBeforeUnmount(unproved.leave)

const kind = ref<Kind>(props.settings.provider === 'api_key' ? 'api_key' : 'subscription')
const secret = ref('')
const error = ref('')
const phase = ref<'idle' | 'saving' | 'testing'>('idle')
const busy = computed(() => phase.value !== 'idle')
/** "Promeni" on the connected coach: the form is open again */
const changing = ref(false)
const info = ref(false)

/** the test answered just now (the settings say so too once they are read again) */
const answered = ref(false)
/** Claude has answered on the credential on file, and nothing here said otherwise since */
const ready = computed(() => props.settings.ready && (answered.value || props.settings.secret.proved) && !busy.value && error.value === '')
const connected = computed(() => ready.value && props.settings.provider === kind.value && !changing.value)

function pick(value: string | number | null | undefined): void {
  if (busy.value || (value !== 'subscription' && value !== 'api_key')) return
  kind.value = value
  changing.value = false
  secret.value = ''
  error.value = ''
}

async function connect(): Promise<void> {
  if (busy.value || secret.value.trim() === '') return
  error.value = ''
  answered.value = false
  phase.value = 'saving'
  try {
    if (props.settings.provider !== kind.value) await update.mutateAsync({ provider: kind.value })
  } catch (e) {
    error.value = describeCommonError(toApiError(e), t)
    phase.value = 'idle'
    return
  }
  if (unproved.left()) return
  if (!(await credential.saveSecret(secret.value))) {
    error.value = credential.secretError.value || t('common.error')
    phase.value = 'idle'
    return
  }
  if (!unproved.stored()) return
  phase.value = 'testing'
  const refused = await credential.runTest()
  if (refused) {
    unproved.settled()
    error.value = refused
    phase.value = 'idle'
  }
}

watch(credential.testState, async (state) => {
  if (phase.value !== 'testing' || (state !== 'ok' && state !== 'failed')) return
  unproved.settled()
  if (state === 'ok') {
    answered.value = true
    secret.value = ''
    changing.value = false
  } else if (credential.testRun.data.value?.error?.kind === 'auth_failed') {
    error.value = t(kind.value === 'subscription' ? 'onboarding.coach.tokenRefused' : 'onboarding.coach.keyRefused')
    try {
      await forget.mutateAsync()
    } catch {
      // it stays on file; Podešavanja -> AI shows it and can forget it
    }
  } else {
    error.value = t('aiSettings.test.failed', { why: credential.errorText(credential.testRun.data.value) })
  }
  credential.resetTest()
  phase.value = 'idle'
})

useWizardStep({ foot: computed<WizardFoot>(() => (ready.value ? 'next' : 'skip')), busy: computed(() => phase.value === 'saving') })
</script>

<template>
  <MpWizardFields variant="stack" role="radiogroup" :aria-label="t('onboarding.coach.choose')">
    <MpOption :model-value="kind" name="onboarding-coach" value="subscription" :title="t('onboarding.coach.subscription')" :disabled="busy" @update:model-value="pick" />
    <MpOption :model-value="kind" name="onboarding-coach" value="api_key" :title="t('onboarding.coach.apiKey')" :disabled="busy" @update:model-value="pick" />
  </MpWizardFields>

  <MpAlert v-if="connected" tone="ok" :title="t('onboarding.coach.connected')">
    <template #end><MpButton variant="ghost" @click="changing = true">{{ t('onboarding.coach.change') }}</MpButton></template>
  </MpAlert>

  <MpCard v-else>
    <MpWizardFields>
      <MpWizardCommand v-if="kind === 'subscription'" :label="t('onboarding.coach.command')">claude setup-token</MpWizardCommand>
      <MpField :label="t(kind === 'subscription' ? 'onboarding.coach.token' : 'onboarding.coach.apiKey')" :info="t('onboarding.info')" :info-open="info" :error="error || undefined" @info="info = true">
        <MpInput v-model="secret" type="password" mono autocomplete="off" autocapitalize="off" spellcheck="false" :placeholder="kind === 'subscription' ? 'sk-ant-oat…' : 'sk-ant-api…'" />
      </MpField>
      <MpButton :variant="secret.trim() ? 'primary' : 'secondary'" size="lg" :loading="busy" :disabled="!secret.trim() || busy" @click="connect">
        {{ phase === 'testing' ? t('aiSettings.test.running') : t('onboarding.coach.connect') }}
      </MpButton>
    </MpWizardFields>
  </MpCard>
  <StepInfo
    v-model:open="info"
    :term="t(kind === 'subscription' ? 'onboarding.coach.token' : 'onboarding.coach.apiKey')"
    :text="t(kind === 'subscription' ? 'onboarding.coach.tokenInfo' : 'onboarding.coach.keyInfo')"
  />
</template>
