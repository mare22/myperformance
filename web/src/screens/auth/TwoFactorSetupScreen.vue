<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import * as api from '../../api/auth'
import { toApiError } from '../../api/errors'
import {
  MpAlert,
  MpAuth,
  MpAuthCard,
  MpAuthCodes,
  MpAuthForm,
  MpAuthKey,
  MpAuthQr,
  MpAuthStep,
  MpButton,
  MpCheck,
  MpCode,
  MpField,
  MpInput,
  MpInputGroup,
  MpLink,
  MpLoading,
} from '../../components/ui'
import { safeRedirect } from '../../router/guards'
import { useAuthStore } from '../../stores/auth'
import { describeCommonError } from './describeError'
import { useAuthScreen } from './useAuthScreen'
import { useCopy } from './useCopy'

/**
 * Turning two-factor on (opened from Podešavanja): the password -> secret -> QR code (and the
 * key, and an otpauth:// link for the phone the app is on) -> confirm with a code -> the recovery
 * codes, shown once. Fortify wants a recent password confirmation for these calls and signing in
 * is not one: a 423 asks for the password and carries on. Leaving before the code is confirmed
 * changes nothing: two-factor stays off.
 */
type Step = 'loading' | 'password' | 'scan' | 'codes' | 'failed'

const { t, locales, locale, legal } = useAuthScreen()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const keyCopy = useCopy()
const codesCopy = useCopy()

const step = ref<Step>('loading')
const error = ref('')
const busy = ref(false)

const qr = ref<{ svg: string; url: string } | null>(null)
const secretKey = ref('')
const code = ref('')
const codeInvalid = ref(false)
const password = ref('')
const passwordInvalid = ref(false)
const codes = ref<string[]>([])
const saved = ref(false)

/** What to do once the password is confirmed (each handles its own errors). */
let afterPassword: (() => Promise<void> | void) | null = null
/** What "try again" does on the failed step. */
let retry: () => Promise<void> = () => start()

const groupedKey = computed(() => secretKey.value.match(/.{1,4}/g)?.join(' ') ?? '')
const digits = computed(() => code.value.replace(/\D/g, ''))
const title = computed(() =>
  step.value === 'codes' ? t('auth.setup.codesTitle') : step.value === 'password' ? t('auth.setup.passwordTitle') : t('auth.setup.title'),
)
const lead = computed(() =>
  step.value === 'codes' ? t('auth.setup.codesLead') : step.value === 'password' ? t('auth.setup.passwordLead') : step.value === 'scan' ? t('auth.setup.lead') : '',
)

async function focusHeading(): Promise<void> {
  await nextTick()
  document.getElementById('setup-title')?.focus()
}

function needPassword(resume: () => Promise<void> | void): void {
  afterPassword = resume
  error.value = ''
  step.value = 'password'
  void focusHeading()
}

function fail(e: unknown, again: () => Promise<void>): void {
  error.value = describeCommonError(toApiError(e), t)
  retry = again
  step.value = 'failed'
}

/** Creates the secret (or keeps the pending one; `force` makes a new one) and shows the QR. */
async function start(force = false): Promise<void> {
  step.value = 'loading'
  error.value = ''
  try {
    await api.enableTwoFactor(force)
    const [qrCode, key] = await Promise.all([api.twoFactorQrCode(), api.twoFactorSecretKey()])
    qr.value = qrCode
    secretKey.value = key
    code.value = ''
    step.value = 'scan'
  } catch (e) {
    if (toApiError(e).status === 423) return needPassword(() => start(force))
    fail(e, () => start(force))
  }
}

async function submitPassword(): Promise<void> {
  if (busy.value || !password.value) return
  busy.value = true
  error.value = ''
  passwordInvalid.value = false
  try {
    await api.confirmPassword(password.value)
  } catch (e) {
    const apiError = toApiError(e)
    passwordInvalid.value = apiError.status === 422
    error.value = passwordInvalid.value ? t('auth.setup.wrongPassword') : describeCommonError(apiError, t)
    return
  } finally {
    busy.value = false
  }
  password.value = ''
  const resume = afterPassword
  afterPassword = null
  await resume?.()
}

async function submitCode(): Promise<void> {
  if (busy.value || digits.value.length !== 6) return
  busy.value = true
  error.value = ''
  codeInvalid.value = false
  try {
    await api.confirmTwoFactor(digits.value)
  } catch (e) {
    const apiError = toApiError(e)
    if (apiError.status === 423) {
      // back to this step afterwards; the code is probably still valid
      needPassword(() => {
        step.value = 'scan'
      })
      return
    }
    codeInvalid.value = apiError.status === 422
    error.value = codeInvalid.value ? t('auth.setup.invalidCode') : describeCommonError(apiError, t)
    if (codeInvalid.value) code.value = ''
    return
  } finally {
    busy.value = false
  }
  auth.markTwoFactorEnabled()
  await loadCodes()
}

async function loadCodes(): Promise<void> {
  step.value = 'loading'
  error.value = ''
  try {
    codes.value = await api.recoveryCodes()
    step.value = 'codes'
    await focusHeading()
  } catch (e) {
    if (toApiError(e).status === 423) return needPassword(loadCodes)
    fail(e, loadCodes)
  }
}

async function finish(): Promise<void> {
  await router.replace(safeRedirect(route.query.redirect))
}

/** Back to where the setup was opened from; nothing is on until a code was confirmed. */
async function cancel(): Promise<void> {
  await router.replace(safeRedirect(route.query.redirect))
}

onMounted(() => {
  // Reached again after confirming (back button): the codes are not shown twice.
  if (auth.user?.two_factor_enabled) void finish()
  // always a new secret: one left behind by a setup that was abandoned (here or in another
  // session) may have been seen, and is never the one this setup confirms
  else void start(true)
})
</script>

<template>
  <MpAuth compact :legal="legal()" :locales="locales" :locale="locale.current" @update:locale="locale.set">
    <MpAuthCard :title="title" :lead="lead || undefined" :error="step === 'scan' || step === 'password' || step === 'failed' ? error : ''" title-id="setup-title" error-id="setup-error">
      <MpLoading v-if="step === 'loading'" :text="t('common.loading')" />

      <MpButton v-else-if="step === 'failed'" @click="retry()">{{ t('common.retry') }}</MpButton>

      <!-- The password, before the secret is made or shown -->
      <MpAuthForm v-else-if="step === 'password'" @submit="submitPassword">
        <MpField id="setup-password" :label="t('auth.setup.password')">
          <MpInputGroup icon="regular-lock-simple">
            <MpInput v-model="password" type="password" autocomplete="current-password" required :invalid="passwordInvalid" aria-describedby="setup-error" />
          </MpInputGroup>
        </MpField>
        <MpButton type="submit" variant="primary" size="lg" :loading="busy" :disabled="busy || !password">{{ t('auth.setup.passwordSubmit') }}</MpButton>
      </MpAuthForm>

      <!-- Scan, then confirm with a code -->
      <template v-else-if="step === 'scan' && qr">
        <MpAuthStep :n="1" :title="t('auth.setup.scanTitle')" :lead="t('auth.setup.scanLead')">
          <MpAuthQr :svg="qr.svg" :label="t('auth.setup.qrLabel')" />
          <MpButton :href="qr.url" icon="regular-link">{{ t('auth.setup.openApp') }}</MpButton>
          <MpField v-slot="{ labelId }" :label="t('auth.setup.manualKey')" label-tag="span">
            <div class="flex items-center gap-2">
              <MpAuthKey class="flex-1" :labelledby="labelId">{{ groupedKey }}</MpAuthKey>
              <MpButton size="sm" icon="regular-copy" @click="keyCopy.copy(secretKey)">{{ t('auth.setup.copyKey') }}</MpButton>
            </div>
          </MpField>
          <MpAlert v-if="keyCopy.state.value" variant="compact" :tone="keyCopy.state.value === 'copied' ? 'ok' : 'watch'" :text="keyCopy.state.value === 'copied' ? t('common.copied') : t('common.copyFailed')" />
        </MpAuthStep>
        <MpAuthStep as="form" :n="2" :title="t('auth.setup.codeTitle')" novalidate @submit.prevent="submitCode">
          <MpCode id="setup-code" v-model="code" :label="t('auth.setup.code')" :invalid="codeInvalid" :disabled="busy" describedby="setup-error" />
          <MpButton type="submit" variant="primary" size="lg" :loading="busy" :disabled="busy || digits.length !== 6">
            {{ busy ? t('auth.setup.confirming') : t('auth.setup.confirm') }}
          </MpButton>
        </MpAuthStep>
      </template>

      <!-- Recovery codes, once -->
      <template v-else-if="step === 'codes'">
        <MpAlert tone="ok" variant="compact" :text="t('auth.setup.enabled')" />
        <MpAuthCodes :codes="codes" :label="t('auth.setup.codesList')" />
        <MpButton icon="regular-copy" @click="codesCopy.copy(codes.join('\n'))">{{ t('auth.setup.copyCodes') }}</MpButton>
        <MpAlert v-if="codesCopy.state.value" variant="compact" :tone="codesCopy.state.value === 'copied' ? 'ok' : 'watch'" :text="codesCopy.state.value === 'copied' ? t('common.copied') : t('common.copyFailed')" />
        <MpCheck v-model="saved" :label="t('auth.setup.saved')" />
        <MpButton variant="primary" size="lg" :disabled="!saved" @click="finish">{{ t('auth.setup.done') }}</MpButton>
      </template>

      <template v-if="step === 'scan'" #foot>
        <MpLink variant="muted" @click="start(true)">{{ t('auth.setup.newQr') }}</MpLink> · <MpLink variant="muted" @click="cancel">{{ t('auth.setup.cancel') }}</MpLink>
      </template>
      <template v-else-if="step !== 'codes'" #foot>
        <MpLink variant="muted" @click="cancel">{{ t('auth.setup.cancel') }}</MpLink>
      </template>
    </MpAuthCard>
  </MpAuth>
</template>
