<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import { MpAlert, MpButton, MpCard, MpSegmented, MpWizard, MpWizardList } from '../../components/ui'
import { isLocale, LOCALES, type Locale } from '../../i18n'
import { useAuthStore } from '../../stores/auth'
import { describeCommonError } from '../auth/describeError'
import { stageRoute, STEP_LOOK, STEPS } from './steps'

/**
 * The first screen of the first-run setup: the language (the account's own, changed at once),
 * the six steps by name, "Počni", and "Preskoči sve" for whoever would rather set things up in
 * Podešavanja (`leave`: the shell marks the setup done and opens Danas).
 */
defineProps<{ leaving: boolean; error: string }>()
defineEmits<{ leave: [] }>()
const { t } = useI18n()
const auth = useAuthStore()

const steps = computed(() => STEPS.map((key) => ({ key, title: t(`onboarding.steps.${key}.name`), ...STEP_LOOK[key] })))

const languages = LOCALES.map((code) => ({ value: code as Locale, label: code.toUpperCase() }))
const savingLocale = ref(false)
const localeError = ref('')
const locale = computed<Locale | undefined>({
  get: () => auth.user?.locale,
  set: (value) => void setLocale(value),
})
async function setLocale(value: Locale | undefined): Promise<void> {
  if (!value || !isLocale(value) || value === auth.user?.locale || savingLocale.value) return
  savingLocale.value = true
  localeError.value = ''
  try {
    await auth.updateProfile({ locale: value })
  } catch (e) {
    localeError.value = describeCommonError(toApiError(e), t)
  } finally {
    savingLocale.value = false
  }
}
</script>

<template>
  <MpWizard variant="cover" :eyebrow="t('onboarding.title')" :title="t('onboarding.welcome.title')">
    <template #brand-end><MpSegmented v-model="locale" :label="t('locale.label')" :options="languages" /></template>
    <MpCard><MpWizardList :items="steps" /></MpCard>
    <MpAlert v-if="localeError || error" tone="watch" variant="compact" :text="localeError || error" />
    <template #foot>
      <MpButton variant="primary" size="lg" icon-end="bold-arrow-right" :to="stageRoute('profile')">{{ t('onboarding.welcome.start') }}</MpButton>
      <MpButton variant="ghost" :loading="leaving" :disabled="leaving" @click="$emit('leave')">{{ t('onboarding.skipAll') }}</MpButton>
    </template>
  </MpWizard>
</template>
