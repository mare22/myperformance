<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { SessionPatch, SessionPayload } from '../../../api/strength'
import { MpButton, MpCardNote, MpDivider, MpField, MpInput, MpList, MpRow, MpSheet } from '../../../components/ui'
import { duration } from '../../../lib/format'
import { liftDate } from '../strength'

/**
 * The session's own sheet (the dots in the top bar): its day and time (a session tied to a watch
 * activity keeps that activity's day), its note, which watch activity it is (link one of the day's
 * gym activities, or untie it), and deleting it (asked twice).
 */
const props = defineProps<{ payload: SessionPayload | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ save: [patch: SessionPatch]; remove: [] }>()
const { t } = useI18n()

const day = ref('')
const at = ref('')
const note = ref('')
const confirming = ref(false)

watch(
  () => [open.value, props.payload] as const,
  ([isOpen, p]) => {
    if (!isOpen || !p) return
    day.value = p.session.local_date ?? ''
    at.value = p.session.time ?? ''
    note.value = p.session.note ?? ''
    confirming.value = false
  },
  { immediate: true },
)

const s = computed(() => props.payload?.session ?? null)
const linked = computed(() => !!s.value?.activity_id)
const candidates = computed(() => props.payload?.link.candidates ?? [])
const activity = computed(() => props.payload?.activity ?? null)

function activitySub(a: { start_time: string | null; moving_time_s: number | null; local_date: string | null }): string {
  return [a.local_date ? liftDate(a.local_date) : null, a.start_time, a.moving_time_s ? duration(a.moving_time_s) : null].filter(Boolean).join(' · ')
}

function save(): void {
  const p = s.value
  if (!p) return
  const patch: SessionPatch = {}
  if (!linked.value && day.value && day.value !== p.local_date) patch.local_date = day.value
  if ((at.value || null) !== (p.time ?? null)) patch.time = at.value || null
  if (note.value.trim() !== (p.note ?? '').trim()) patch.note = note.value.trim() || null
  if (Object.keys(patch).length) emit('save', patch)
  open.value = false
}
function link(id: number | null): void {
  emit('save', { activity_id: id })
  open.value = false
}
function remove(): void {
  if (!confirming.value) {
    confirming.value = true
    return
  }
  emit('remove')
  open.value = false
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('strength.sessionSheet.title')" icon="duotone-barbell" tone="strength">
    <div class="flex flex-col gap-4">
      <div class="grid grid-cols-2 gap-3">
        <MpField :label="t('strength.sessionSheet.day')" :hint="linked ? t('strength.sessionSheet.dayLinked') : undefined">
          <MpInput v-model="day" type="date" :disabled="linked || !s?.local_date" />
        </MpField>
        <MpField :label="t('strength.sessionSheet.time')" optional>
          <MpInput v-model="at" type="time" />
        </MpField>
      </div>
      <MpField :label="t('strength.sessionSheet.note')" optional>
        <MpInput v-model="note" multiline mono :rows="2" maxlength="1000" :placeholder="t('strength.sessionSheet.notePlaceholder')" />
      </MpField>

      <MpDivider :label="t('strength.sessionSheet.watch')" />
      <MpList v-if="linked" variant="plain">
        <MpRow
          :title="activity?.name || t('strength.sessionSheet.watchActivity')"
          :sub="activity ? activitySub(activity) : undefined"
          icon="duotone-barbell"
          tone="strength"
          :to="{ name: 'activity', params: { id: s!.activity_id! } }"
        />
      </MpList>
      <MpButton v-if="linked" variant="ghost" icon="regular-link-break" block @click="link(null)">{{ t('strength.sessionSheet.unlink') }}</MpButton>
      <template v-else>
        <MpList v-if="candidates.length" variant="plain">
          <MpRow v-for="c in candidates" :key="c.id" as="button" :title="c.name || t('strength.sessionSheet.watchActivity')" :sub="activitySub(c)" icon="regular-link" tone="strength" :trailing="t('strength.sessionSheet.link')" @click="link(c.id)" />
        </MpList>
        <MpCardNote v-else>{{ t('strength.sessionSheet.noCandidates') }}</MpCardNote>
      </template>
    </div>
    <template #footer>
      <MpButton v-if="s?.id && s.id > 0" :variant="confirming ? 'danger' : 'ghost'" icon="regular-trash" @click="remove">{{ confirming ? t('strength.sessionSheet.removeSure') : t('strength.sessionSheet.remove') }}</MpButton>
      <MpButton variant="primary" icon="bold-check" @click="save">{{ t('strength.sessionSheet.save') }}</MpButton>
    </template>
  </MpSheet>
</template>
