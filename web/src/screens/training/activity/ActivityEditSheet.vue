<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useQueryClient } from '@tanstack/vue-query'
import { toApiError } from '../../../api/errors'
import { trainingKeys, useEditActivityMutation, type ActivityEditBody, type ActivityPayload } from '../../../api/training'
import { MpButton, MpField, MpInput, MpSheet, MpStepper } from '../../../components/ui'
import { toast } from '../../../lib/toast'

/**
 * "Izmeni trening": the name, distance and
 * climb of a treadmill session, as its display showed them. Opens on the figures in force; only
 * what changed is sent, and an emptied field takes Strava's value back. The session is derived
 * again on the server, so the screen is asked again once that has had time to finish.
 */
const props = defineProps<{ payload: ActivityPayload }>()
const open = defineModel<boolean>('open', { default: false })
const { t, te } = useI18n()
const qc = useQueryClient()

const name = ref('')
const km = ref<number | null>(null)
const climb = ref<number | null>(null)
const error = ref<string | null>(null)

const a = computed(() => props.payload.activity)
const startKm = computed(() => (a.value.distance_m == null ? null : Math.round(a.value.distance_m / 10) / 100))
const startClimb = computed(() => (a.value.elevation_gain_m == null ? null : Math.round(a.value.elevation_gain_m)))

watch(open, (isOpen) => {
  if (!isOpen) return
  name.value = a.value.name ?? ''
  km.value = startKm.value
  climb.value = startClimb.value
  error.value = null
})

const body = computed<ActivityEditBody>(() => {
  const out: ActivityEditBody = {}
  const n = name.value.trim()
  if (n !== (a.value.name ?? '')) out.name = n === '' ? null : n
  if (km.value !== startKm.value) out.distance_m = km.value == null || km.value <= 0 ? null : Math.round(km.value * 1000)
  if (climb.value !== startClimb.value) out.elevation_gain_m = climb.value == null ? null : Math.max(0, Math.round(climb.value))
  return out
})
const changed = computed(() => Object.keys(body.value).length > 0)

const edit = useEditActivityMutation()

async function save(): Promise<void> {
  if (!changed.value) {
    open.value = false
    return
  }
  error.value = null
  try {
    await edit.mutateAsync({ id: a.value.id, body: body.value })
    toast({ title: t('screens.activity.edit.saved'), tone: 'ok' })
    open.value = false
    // the load and the charts follow once the server has derived the session again
    window.setTimeout(() => void qc.invalidateQueries({ queryKey: trainingKeys.activity(a.value.id) }), 4000)
  } catch (err) {
    const e = toApiError(err)
    const code = Object.values(e.fields)[0]?.[0] ?? e.code
    error.value = code && te(`screens.activity.edit.errors.${code}`) ? t(`screens.activity.edit.errors.${code}`) : t('screens.activity.edit.failed')
  }
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('screens.activity.edit.title')" :subtitle="t('screens.activity.edit.subtitle')" icon="duotone-person-simple-walk" tone="run">
    <div class="flex flex-col gap-4">
      <MpField :label="t('screens.activity.edit.name')">
        <MpInput v-model="name" maxlength="255" :placeholder="t('screens.activity.edit.name')" />
      </MpField>
      <MpField :label="t('screens.activity.edit.distance')" :error="error ?? undefined">
        <MpStepper v-model="km" :label="t('screens.activity.edit.distance')" :step="0.1" :min="0" :max="200" :digits="2" trim :unit="t('screens.activity.edit.km')" tone="run" size="lg" block />
      </MpField>
      <MpField :label="t('screens.activity.edit.climb')" :hint="t('screens.activity.edit.hint')">
        <MpStepper v-model="climb" :label="t('screens.activity.edit.climb')" :step="10" :min="0" :max="10000" :unit="t('screens.activity.edit.m')" tone="run" size="lg" block />
      </MpField>
    </div>
    <template #footer>
      <MpButton variant="ghost" @click="open = false">{{ t('screens.activity.edit.cancel') }}</MpButton>
      <MpButton variant="primary" icon="bold-check" :loading="edit.isPending.value" @click="save">{{ t('screens.activity.edit.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
