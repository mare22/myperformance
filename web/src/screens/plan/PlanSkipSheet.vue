<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { usePatchPlanSessionMutation, type PlanSession, type SkipReason } from '../../api/plans'
import { MpAlert, MpButton, MpChipRow, MpField, MpInput, MpSheet } from '../../components/ui'
import { toast } from '../../lib/toast'
import { refusal, usePlanWords } from './plan'

/**
 * Skip a session with a reason (travel, illness, work...) and an optional note, on any day: a
 * missed session marked "illness" later is still the truth. Undo is one tap away (the toast, and
 * "Put back" on the session). The reasons are the API's closed set (`vocab.skip_reasons`).
 */
const props = defineProps<{ session: PlanSession | null; reasons: SkipReason[] }>()
const open = defineModel<boolean>('open', { default: false })
const w = usePlanWords()
const { t } = w
const patch = usePatchPlanSessionMutation()

const reason = ref<SkipReason | null>(null)
const note = ref('')
const error = ref<string | null>(null)
watch(open, (o) => {
  if (!o) return
  reason.value = props.session?.skip_reason ?? null
  note.value = props.session?.skip_note ?? ''
  error.value = null
})
const options = computed(() => props.reasons.map((r) => ({ value: r, label: t(`plan.skip.${r}`) })))

async function save(): Promise<void> {
  const s = props.session
  if (!s || !reason.value || patch.isPending.value) return
  error.value = null
  const text = note.value.trim()
  try {
    const r = await patch.mutateAsync({ id: s.id, patch: { version: s.version, skip_reason: reason.value, skip_note: text || null }, label: w.title(s) })
    const id = s.id
    toast({
      title: r.status === 'queued' ? t('plan.queued') : t('plan.skipSheet.done', { reason: t(`plan.skip.${reason.value}`) }),
      tone: 'info',
      action: { label: t('plan.undo'), run: () => void patch.mutateAsync({ id, patch: { skip_reason: null } }).catch(() => toast({ title: t('plan.writeError.write'), tone: 'watch' })) },
    })
    open.value = false
  } catch (e) {
    const r = refusal(e)
    error.value = r.stale ? t('plan.writeError.stale') : r.codes.includes('rest_session') ? t('plan.writeError.rest_session') : t('plan.writeError.write')
  }
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('plan.skipSheet.title')" :subtitle="session ? w.title(session) : undefined" icon="duotone-calendar-check" tone="time">
    <form class="flex flex-col gap-4" @submit.prevent="save">
      <MpField :label="t('plan.skipSheet.reason')" label-tag="span">
        <MpChipRow v-model="reason" :label="t('plan.skipSheet.reason')" :options="options" wrap />
      </MpField>
      <MpField :label="t('plan.skipSheet.note')" optional>
        <MpInput v-model="note" :placeholder="t('plan.skipSheet.notePlaceholder')" maxlength="500" enterkeyhint="done" autocomplete="off" />
      </MpField>
      <MpAlert v-if="error" tone="watch" variant="compact" :text="error" />
      <button type="submit" hidden />
    </form>
    <template #footer>
      <MpButton variant="ghost" @click="open = false">{{ t('plan.cancel') }}</MpButton>
      <MpButton variant="primary" icon="regular-prohibit" :disabled="!reason" :loading="patch.isPending.value" @click="save">{{ t('plan.skipSheet.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
