<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { toApiError } from '../../api/errors'
import { MpAuth, MpAuthCard, MpAuthForm, MpAuthRow, MpButton, MpCheck, MpField, MpInput, MpInputGroup } from '../../components/ui'
import { safeRedirect } from '../../router/guards'
import { useAuthStore } from '../../stores/auth'
import { describeCommonError } from './describeError'
import { useAuthScreen } from './useAuthScreen'

/** Prijava (theme tpl-prijava): email + password, "remember me"; a code follows on a new device. */
const { t, locales, locale, tagline, legal } = useAuthScreen()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const email = ref('')
const password = ref('')
const remember = ref(true)
const showPassword = ref(false)
const busy = ref(false)
const error = ref('')
const invalid = ref(false)

async function submit(): Promise<void> {
  if (busy.value) return
  busy.value = true
  error.value = ''
  invalid.value = false

  try {
    const result = await auth.login(email.value.trim(), password.value, remember.value)
    password.value = ''
    if (result === 'two_factor') {
      await router.push({ name: 'two-factor', query: route.query })
    } else {
      // The guard sends a user without two-factor to the setup first.
      await router.replace(safeRedirect(route.query.redirect))
    }
  } catch (e) {
    const apiError = toApiError(e)
    invalid.value = apiError.status === 422
    error.value = invalid.value ? t('auth.login.failed') : describeCommonError(apiError, t)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <MpAuth :tagline="tagline()" :legal="legal()" :locales="locales" :locale="locale.current" @update:locale="locale.set">
    <MpAuthCard :title="t('auth.login.title')" :lead="t('auth.login.lead')" :error="error" title-id="login-title" error-id="login-error">
      <MpAuthForm @submit="submit">
        <MpField :label="t('auth.login.email')" id="login-email">
          <MpInputGroup icon="regular-envelope-simple">
            <MpInput
              v-model="email"
              type="email"
              name="email"
              autocomplete="username"
              autocapitalize="off"
              spellcheck="false"
              inputmode="email"
              required
              :invalid="invalid"
              aria-describedby="login-error"
            />
          </MpInputGroup>
        </MpField>
        <MpField :label="t('auth.login.password')" id="login-password">
          <MpInputGroup icon="regular-lock-simple">
            <MpInput
              v-model="password"
              :type="showPassword ? 'text' : 'password'"
              name="password"
              autocomplete="current-password"
              required
              :invalid="invalid"
              aria-describedby="login-error"
            />
            <template #trailing>
              <MpButton
                variant="ghost"
                size="sm"
                :icon="showPassword ? 'regular-eye-slash' : 'regular-eye'"
                :label="t('common.showPassword')"
                :pressed="showPassword"
                aria-controls="login-password"
                @click="showPassword = !showPassword"
              />
            </template>
          </MpInputGroup>
        </MpField>
        <MpAuthRow>
          <MpCheck v-model="remember" name="remember" :label="t('auth.login.remember')" />
        </MpAuthRow>
        <MpButton type="submit" variant="primary" size="lg" :loading="busy" :disabled="busy || !email.trim() || !password">
          {{ busy ? t('auth.login.submitting') : t('auth.login.submit') }}
        </MpButton>
      </MpAuthForm>
      <template #foot>{{ t('auth.login.noAccount') }}</template>
    </MpAuthCard>
  </MpAuth>
</template>
