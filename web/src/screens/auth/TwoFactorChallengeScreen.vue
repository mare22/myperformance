<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { toApiError } from '../../api/errors'
import { MpAuth, MpAuthCard, MpAuthForm, MpButton, MpCode, MpCodeHint, MpField, MpInput, MpLink } from '../../components/ui'
import { safeRedirect } from '../../router/guards'
import { useAuthStore } from '../../stores/auth'
import { describeCommonError } from './describeError'
import { useAuthScreen } from './useAuthScreen'

/** Potvrda prijave (theme tpl-prijava, second frame): the six-digit code, or a recovery code. */
const { t, locales, locale, legal } = useAuthScreen()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const mode = ref<'code' | 'recovery'>('code')
const code = ref('')
const recoveryCode = ref('')
const busy = ref(false)
const error = ref('')
const invalid = ref(false)
const codeInput = ref<InstanceType<typeof MpCode> | null>(null)

const digits = computed(() => code.value.replace(/\D/g, ''))
const ready = computed(() => (mode.value === 'code' ? digits.value.length === 6 : recoveryCode.value.trim() !== ''))

async function submit(): Promise<void> {
  if (busy.value || !ready.value) return
  busy.value = true
  error.value = ''
  invalid.value = false

  try {
    await auth.completeChallenge(
      mode.value === 'code' ? { code: digits.value } : { recovery_code: recoveryCode.value.trim() },
    )
    await router.replace(safeRedirect(route.query.redirect))
  } catch (e) {
    const apiError = toApiError(e)
    invalid.value = apiError.status === 422
    if (invalid.value) {
      error.value = mode.value === 'code' ? t('auth.challenge.invalidCode') : t('auth.challenge.invalidRecovery')
      code.value = ''
      await nextTick()
      codeInput.value?.focus()
    } else {
      error.value = describeCommonError(apiError, t)
    }
  } finally {
    busy.value = false
  }
}

// Six digits typed (or pasted, or filled in by the phone): send without a tap.
watch(digits, (value) => {
  if (mode.value === 'code' && value.length === 6) void submit()
})

async function switchMode(): Promise<void> {
  mode.value = mode.value === 'code' ? 'recovery' : 'code'
  error.value = ''
  invalid.value = false
  await nextTick()
  if (mode.value === 'code') codeInput.value?.focus()
  else document.getElementById('challenge-recovery')?.focus()
}

async function backToLogin(): Promise<void> {
  auth.cancelChallenge()
  await router.replace({ name: 'login', query: route.query })
}
</script>

<template>
  <MpAuth compact :legal="legal()" :locales="locales" :locale="locale.current" @update:locale="locale.set">
    <MpAuthCard
      :title="t('auth.challenge.title')"
      :lead="mode === 'code' ? t('auth.challenge.leadCode') : t('auth.challenge.leadRecovery')"
      :error="error"
      title-id="challenge-title"
      error-id="challenge-error"
    >
      <MpAuthForm @submit="submit">
        <template v-if="mode === 'code'">
          <MpCode
            id="challenge-code"
            ref="codeInput"
            v-model="code"
            :label="t('auth.challenge.code')"
            :invalid="invalid"
            :disabled="busy"
            describedby="challenge-error"
            autofocus
          />
          <MpCodeHint>
            <span />
            <MpLink @click="switchMode">{{ t('auth.challenge.useRecovery') }}</MpLink>
          </MpCodeHint>
        </template>
        <template v-else>
          <MpField id="challenge-recovery" :label="t('auth.challenge.recoveryCode')">
            <MpInput
              v-model="recoveryCode"
              mono
              name="recovery_code"
              autocomplete="off"
              autocapitalize="off"
              spellcheck="false"
              required
              :invalid="invalid"
              aria-describedby="challenge-error"
            />
          </MpField>
          <MpLink @click="switchMode">{{ t('auth.challenge.useCode') }}</MpLink>
        </template>
        <MpButton type="submit" variant="primary" size="lg" :loading="busy" :disabled="busy || !ready">
          {{ busy ? t('auth.challenge.submitting') : t('auth.challenge.submit') }}
        </MpButton>
      </MpAuthForm>
      <template #foot><MpLink variant="muted" @click="backToLogin">{{ t('auth.challenge.back') }}</MpLink></template>
    </MpAuthCard>
  </MpAuth>
</template>
