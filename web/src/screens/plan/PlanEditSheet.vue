<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { usePatchPlanSessionMutation, type PlanSession, type PlanSessionPatch } from '../../api/plans'
import { MpAlert, MpButton, MpField, MpInput, MpSheet } from '../../components/ui'
import { num, parseDecimal } from '../../lib/format'
import { toast } from '../../lib/toast'
import { isRest, refusal, usePlanWords } from './plan'

/**
 * Edit a session by hand: the dose ("13km", "6-8km", "<=8km", "90min", "1h") and the planned load
 * of a day that is not over (empty load = a dash: not costed, never 0), and the athlete's own note on any
 * day. Sends only the fields that changed (an untouched field is never sent, so another device's
 * edit survives), with the version it was made on.
 */
const props = defineProps<{ session: PlanSession | null }>()
const open = defineModel<boolean>('open', { default: false })
const w = usePlanWords()
const { t } = w
const patch = usePatchPlanSessionMutation()

const dose = ref('')
const load = ref('')
const note = ref('')
const errors = ref<{ dose?: string; load?: string; other?: string }>({})
const start = { dose: '', load: '', note: '' }
watch(open, (o) => {
  const s = props.session
  if (!o || !s) return
  start.dose = s.dose_text ?? ''
  start.load = s.load_planned === null ? '' : num(s.load_planned, 0)
  start.note = s.note ?? ''
  dose.value = start.dose
  load.value = start.load
  note.value = start.note
  errors.value = {}
})
const canDose = computed(() => !!props.session?.editable.dose && !!props.session && !isRest(props.session))

const changes = computed<PlanSessionPatch>(() => {
  const out: PlanSessionPatch = {}
  if (canDose.value && dose.value.trim() !== start.dose.trim()) out.dose = dose.value.trim() || null
  if (canDose.value && load.value.trim() !== start.load.trim()) {
    const v = parseDecimal(load.value)
    out.load_planned = load.value.trim() === '' ? null : v === null || Number.isNaN(v) ? load.value.trim() : v
  }
  if (note.value.trim() !== start.note.trim()) out.note = note.value.trim() || null
  return out
})
const dirty = computed(() => Object.keys(changes.value).length > 0)

async function save(): Promise<void> {
  const s = props.session
  if (!s || !dirty.value || patch.isPending.value) return
  errors.value = {}
  try {
    const r = await patch.mutateAsync({ id: s.id, patch: { version: s.version, ...changes.value }, label: w.title(s) })
    toast({ title: r.status === 'queued' ? t('plan.queued') : t('plan.edit.done'), tone: r.status === 'queued' ? 'info' : 'ok' })
    open.value = false
  } catch (e) {
    const r = refusal(e)
    if (r.stale) errors.value = { other: t('plan.writeError.stale') }
    else if (r.fields.dose?.length) errors.value = { dose: t('plan.edit.doseFormat') }
    else if (r.fields.load_planned?.length) errors.value = { load: t('plan.edit.loadFormat') }
    else errors.value = { other: r.codes.includes('day_is_over') ? t('plan.writeError.day_is_over') : t('plan.writeError.write') }
  }
}
</script>

<template>
  <MpSheet v-model:open="open" :title="canDose ? t('plan.edit.title') : t('plan.edit.noteTitle')" :subtitle="session ? w.title(session) : undefined" icon="duotone-notebook" tone="volume">
    <form class="flex flex-col gap-4" @submit.prevent="save">
      <template v-if="canDose">
        <MpField :label="t('plan.edit.dose')" :hint="t('plan.edit.doseHint')" :error="errors.dose">
          <MpInput v-model="dose" :placeholder="t('plan.edit.dosePlaceholder')" autocomplete="off" autocapitalize="off" enterkeyhint="done" />
        </MpField>
        <MpField :label="t('plan.edit.load')" :hint="t('plan.edit.loadHint')" :error="errors.load">
          <MpInput v-model="load" inputmode="decimal" num :placeholder="'—'" autocomplete="off" enterkeyhint="done" />
        </MpField>
      </template>
      <MpField :label="t('plan.edit.note')" :hint="t('plan.edit.noteHint')" optional>
        <MpInput v-model="note" multiline mono :rows="3" maxlength="1000" />
      </MpField>
      <MpAlert v-if="errors.other" tone="watch" variant="compact" :text="errors.other" />
      <button type="submit" hidden />
    </form>
    <template #footer>
      <MpButton variant="ghost" @click="open = false">{{ t('plan.cancel') }}</MpButton>
      <MpButton variant="primary" icon="regular-check" :disabled="!dirty" :loading="patch.isPending.value" @click="save">{{ t('plan.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
