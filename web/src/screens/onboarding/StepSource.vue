<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import type { SourceProvider, SourcesStatus } from '../../api/sources'
import { MpAlert, MpButton, MpCard, MpField, MpInput, MpOption, MpSegmented, MpWizardCommand, MpWizardFields } from '../../components/ui'
import { num } from '../../lib/format'
import { useGarminKeyForm } from '../settings/garminKeyForm'
import { stravaCode, stravaView } from '../settings/strava'
import { useStravaConnect } from '../settings/stravaConnect'
import StepInfo from './StepInfo.vue'
import { useWizardStep, type WizardFoot } from './wizardStep'

/**
 * Step 4 of the first-run setup, "Odakle stižu treninzi?": Garmin (the personal API key and
 * how long it is valid) or Strava (its connect page, when this install has Strava's application
 * set up; otherwise the one command that sets it up). The logic is the one of Podešavanja ->
 * Garmin and -> Strava (`useGarminKeyForm`, `useStravaConnect`). Strava's page sends the browser
 * back to the callback screen, which returns here: connected, or with the refusal's code in
 * `?strava=`, said in words under the button.
 * Activities come from one source: with the other one live the server refuses (`source_in_use`),
 * the refusal is shown and the button then asks for the switch itself.
 * The step is done by its own buttons, so it has "Preskoči" until a source is connected and
 * "Dalje" after.
 */
const props = defineProps<{ sources: SourcesStatus; refreshing?: boolean }>()
const emit = defineEmits<{ refresh: [] }>()
const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()

const garmin = computed(() => props.sources.providers.garmin)
const strava = computed(() => props.sources.providers.strava)
const live = computed<SourceProvider | null>(() => (garmin.value.connected ? 'garmin' : strava.value.connected ? 'strava' : null))

// the source whose card is open: the one tapped, else the connected one, else the first
const picked = ref<SourceProvider | null>(null)
const source = computed<SourceProvider>(() => picked.value ?? live.value ?? 'garmin')
/** "Promeni" on a connected Garmin: the key's form is open again (Strava has nothing to retype; the other option is the way to switch) */
const changing = ref(false)
function pick(value: string | number | null | undefined): void {
  if (value !== 'garmin' && value !== 'strava') return
  picked.value = value
  changing.value = false
}
const connected = computed(() => live.value === source.value && !changing.value)

// ------------------------------------------------------------------ Garmin: the key
const key = useGarminKeyForm(computed(() => props.sources))
const days = computed(() => key.dayOptions.value.map((option) => ({ value: option.value, label: num(option.value) })))
const keyInfo = ref(false)
const garminSwitch = computed(() => key.code.value === 'source_in_use')
const keyError = computed(() => (key.code.value === 'key_invalid' ? t('onboarding.source.keyRefused') : key.error.value))
async function connectGarmin(): Promise<void> {
  const done = garmin.value.connected ? await key.replaceKey() : (await key.connect(garminSwitch.value)) !== null
  if (done) changing.value = false
}

// ------------------------------------------------------------------ Strava: its page, or the command first
const view = computed(() => stravaView(strava.value))
const toStrava = useStravaConnect('onboarding')
const stravaSwitch = computed(() => toStrava.code.value === 'source_in_use')
/** what the callback screen came back with, in words */
const returned = ref('')
const stravaError = computed(() => toStrava.error.value || returned.value)
/** "Proveri ponovo" was pressed and Strava is still not set up */
const rechecked = ref(false)
function recheck(): void {
  rechecked.value = true
  emit('refresh')
}

onMounted(() => {
  const code = typeof route.query.strava === 'string' ? route.query.strava : null
  if (!code) return
  picked.value = 'strava'
  returned.value = code === 'network' ? t('common.network') : stravaCode(code, t, te)
  // said once: a reload of this step starts clean
  void router.replace({ name: 'onboarding', params: { step: 'source' } })
})

useWizardStep({
  foot: computed<WizardFoot>(() => (live.value ? 'next' : 'skip')),
  // not while the browser is on its way to Strava: if it never gets there, "Preskoči" is the way on
  busy: computed(() => key.saving.value || toStrava.pending.value),
})
</script>

<template>
  <MpWizardFields variant="stack" role="radiogroup" :aria-label="t('onboarding.source.choose')">
    <MpOption :model-value="source" name="onboarding-source" value="garmin" :title="t('garminSettings.title')" @update:model-value="pick" />
    <MpOption :model-value="source" name="onboarding-source" value="strava" :title="t('stravaSettings.title')" @update:model-value="pick" />
  </MpWizardFields>

  <MpAlert v-if="connected" tone="ok" :title="t(source === 'garmin' ? 'onboarding.source.garminConnected' : 'onboarding.source.stravaConnected')">
    <template v-if="source === 'garmin'" #end><MpButton variant="ghost" @click="changing = true">{{ t('onboarding.source.change') }}</MpButton></template>
  </MpAlert>

  <template v-else-if="source === 'garmin'">
    <MpAlert v-if="!garmin.available" tone="info" variant="compact" :text="t('garminSettings.errors.not_enabled')" />
    <MpCard v-else>
      <MpWizardFields>
        <MpButton variant="secondary" :href="garmin.key_page" target="_blank" rel="noopener noreferrer" icon-end="regular-arrow-square-out">{{ t('onboarding.source.openGarmin') }}</MpButton>
        <MpField :label="t('onboarding.source.key')" :info="t('onboarding.info')" :info-open="keyInfo" :error="keyError || undefined" @info="keyInfo = true">
          <MpInput v-model="key.key.value" type="password" mono autocomplete="off" autocapitalize="off" spellcheck="false" :placeholder="t('onboarding.source.keyPlaceholder')" />
        </MpField>
        <MpField :label="t('onboarding.source.validDays')" label-tag="span">
          <MpSegmented v-model="key.days.value" :label="t('onboarding.source.validDays')" :options="days" block />
        </MpField>
        <MpButton :variant="key.key.value.trim() ? 'primary' : 'secondary'" size="lg" :loading="key.saving.value" :disabled="!key.key.value.trim() || key.saving.value" @click="connectGarmin">
          {{ garminSwitch ? t('garminSettings.key.switchConfirm') : t('onboarding.source.connectGarmin') }}
        </MpButton>
      </MpWizardFields>
    </MpCard>
    <StepInfo v-model:open="keyInfo" :term="t('onboarding.source.key')" :text="t('onboarding.source.keyInfo')" />
  </template>

  <MpCard v-else-if="view === 'not_configured'">
    <MpWizardFields>
      <MpWizardCommand :label="t('onboarding.source.stravaCommand')">./mp strava</MpWizardCommand>
      <MpAlert v-if="rechecked && !refreshing" tone="watch" variant="compact" :text="t('onboarding.source.stravaNotReady')" />
      <MpButton variant="secondary" :loading="refreshing" :disabled="refreshing" @click="recheck">{{ t('onboarding.source.recheck') }}</MpButton>
    </MpWizardFields>
  </MpCard>

  <MpWizardFields v-else>
    <MpButton variant="primary" size="lg" :loading="toStrava.pending.value || toStrava.leaving.value" :disabled="toStrava.pending.value || toStrava.leaving.value" @click="toStrava.connect(stravaSwitch)">
      {{ stravaSwitch ? t('stravaSettings.switch.confirm') : t('onboarding.source.connectStrava') }}
    </MpButton>
    <MpAlert v-if="stravaError" tone="watch" variant="compact" :text="stravaError" />
  </MpWizardFields>
</template>
