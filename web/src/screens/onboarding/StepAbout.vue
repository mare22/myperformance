<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '../../api/errors'
import { profileKeys, staleAbout, usePutAboutMutation, type AboutPayload } from '../../api/profile'
import { MpAlert, MpCard, MpField, MpInput, MpWizardFields } from '../../components/ui'
import { i18n, LOCALES } from '../../i18n'
import { aboutBytes, readFields, writeFields, type AboutField } from '../../lib/about'
import { describeCommonError } from '../auth/describeError'
import { useWizardStep } from './wizardStep'

/**
 * Step 6 of the first-run setup, "What should the coach know?": three plain text areas over the
 * "About me" text the coach reads (GET/PUT /profile/about). Nobody types Markdown here: each area
 * is one `##` section of that text, found by its heading in either language (and, for the
 * second, the name Settings -> About me suggests for it), so a text already on file fills the
 * areas whose headings match and keeps every other section as it is. A filled area without a
 * section adds one under this language's heading; an emptied one takes its section away.
 */
const props = defineProps<{ about: AboutPayload }>()
const { t } = useI18n()
const qc = useQueryClient()
const put = usePutAboutMutation()

const KEYS = ['goals', 'limits', 'other'] as const
type Key = (typeof KEYS)[number]

/** A message of one given language, whatever the screen's is. */
function word(locale: (typeof LOCALES)[number], key: string): string | null {
  const text = key.split('.').reduce<unknown>((node, part) => (node as Record<string, unknown> | undefined)?.[part], i18n.global.getLocaleMessage(locale))
  return typeof text === 'string' ? text : null
}
/** Every name a field's section may have: this language's first (a new section is written under it). */
function headings(...keys: string[]): string[] {
  const own = i18n.global.locale.value
  const locales = [own, ...LOCALES.filter((locale) => locale !== own)]
  return keys.flatMap((key) => locales.map((locale) => word(locale, key))).filter((text): text is string => text !== null)
}
const fields = computed<AboutField[]>(() => [
  { key: 'goals', headings: headings('onboarding.about.goals.label', 'aboutSettings.suggest.headings.goals') },
  { key: 'limits', headings: headings('onboarding.about.limits.label', 'aboutSettings.suggest.headings.limits') },
  { key: 'other', headings: headings('onboarding.about.other.label') },
])

// what the text on file says under each area, and what is typed; an area the athlete has not
// touched follows the text when it changes under the step (a save on another device)
const loaded = reactive<Record<Key, string>>({ goals: '', limits: '', other: '' })
const text = reactive<Record<Key, string>>({ goals: '', limits: '', other: '' })
const touched = (key: Key): boolean => text[key].trim() !== loaded[key].trim()
watch(
  () => props.about.text,
  (value) => {
    const now = readFields(value, fields.value)
    for (const key of KEYS) {
      const next = now[key] ?? ''
      if (!touched(key)) text[key] = next
      loaded[key] = next
    }
  },
  { immediate: true },
)

const dirty = computed(() => KEYS.some(touched))
const failure = ref('')

async function save(): Promise<boolean> {
  failure.value = ''
  // only the areas that were touched are written, so a newer text keeps what it says elsewhere
  const changed = fields.value.filter((field) => touched(field.key as Key))
  let about = props.about
  // a save that named an older version is put on top of the newer text once, then it is a failure
  for (let attempt = 0; attempt < 2; attempt++) {
    const next = writeFields(about.text, changed, text)
    if (aboutBytes(next) > about.max_bytes) {
      failure.value = t('onboarding.about.tooLong')
      return false
    }
    try {
      await put.mutateAsync({ text: next, version: about.version })
      return true
    } catch (error) {
      const current = staleAbout(error)
      if (!current) {
        const api = toApiError(error)
        failure.value = api.fields.text?.includes('too_long') ? t('onboarding.about.tooLong') : api.status === 422 ? t('aboutSettings.failed') : describeCommonError(api, t)
        return false
      }
      qc.setQueryData(profileKeys.about(), current)
      about = current
    }
  }
  failure.value = t('onboarding.about.stale')
  return false
}

useWizardStep({ form: { dirty, saving: put.isPending, save } })
</script>

<template>
  <MpCard>
    <MpWizardFields>
      <MpField v-for="key in KEYS" :key="key" :label="t(`onboarding.about.${key}.label`)">
        <MpInput v-model="text[key]" multiline :rows="3" :placeholder="t(`onboarding.about.${key}.placeholder`)" autocapitalize="sentences" />
      </MpField>
    </MpWizardFields>
  </MpCard>
  <MpAlert v-if="failure" tone="watch" variant="compact" :text="failure" />
</template>
