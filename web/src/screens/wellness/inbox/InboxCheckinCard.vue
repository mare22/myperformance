<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { InboxCheckinItem } from '../../../api/wellness'
import { MpButton, MpCard, MpCardNote } from '../../../components/ui'
import { dateWeekday } from '../../../lib/format'
import { carryCheckin } from '../carry'
import CheckinFields from '../checkin/CheckinFields.vue'
import { useCheckinForm, type SaveOutcome } from '../checkin/useCheckinForm'

/**
 * The morning check-in as a Za upis card: sleep and the five 1-5 scales (5 is always good), the
 * same form as /checkin (`useCheckinForm`, written to the card's own date, so a card left open
 * past midnight still saves that morning). Resting HR, HRV, weight, flags and a note are one tap
 * away on the full form, which opens with what was answered here, still unsaved. Save writes the
 * morning (through the outbox) and hands the outcome to the sheet, which then writes the `saved`
 * mark.
 */
const props = defineProps<{ item: InboxCheckinItem }>()
const emit = defineEmits<{ start: []; saved: [outcome: SaveOutcome, answered: number]; failed: []; skip: []; leave: [] }>()
const { t } = useI18n()
const form = useCheckinForm(() => props.item.date)
const isToday = computed(() => form.payload.value?.is_today ?? true)

async function save(): Promise<void> {
  emit('start')
  const r = await form.submit()
  if (r === 'sent' || r === 'queued' || r === 'nothing') emit('saved', r, form.answered.value)
  else emit('failed')
}

function toFullForm(): void {
  carryCheckin(props.item.date, form.changes.value)
  emit('leave')
}

const problem = computed(() => {
  const o = form.outcome.value
  if (!form.dirty.value) return null
  if (o === 'conflict') return t('wellness.checkin.status.conflict')
  if (o === 'refused') return t('wellness.checkin.status.refused')
  if (o === 'failed') return t('wellness.checkin.status.failed')
  return null
})
</script>

<template>
  <MpCard
    :title="t('wellness.checkin.title')"
    :subtitle="t('wellness.checkin.answered', { answered: form.answered.value, of: form.scales.value.length || item.have.of })"
    :window="isToday ? t('wellness.inbox.thisMorning') : dateWeekday(item.date)"
    icon="duotone-sun-horizon"
    tone="recovery"
    size="sm"
  >
    <div v-if="form.registry.value" class="flex flex-col gap-5">
      <CheckinFields :form="form" compact />
    </div>
    <MpCardNote v-else>{{ form.query.isError.value ? t('wellness.checkin.loadFailed') : t('wellness.loading') }}</MpCardNote>
    <MpCardNote v-if="problem">{{ problem }}</MpCardNote>
    <MpButton variant="ghost" size="sm" icon-end="regular-caret-right" class="self-start" :to="{ name: 'checkin', query: isToday ? {} : { date: item.date } }" @click="toFullForm">
      {{ t('wellness.inbox.fullCheckin') }}
    </MpButton>
    <template #footer>
      <div class="flex w-full items-center justify-between gap-2">
        <MpButton variant="ghost" :disabled="form.saving.value" @click="emit('skip')">{{ t('wellness.inbox.skip') }}</MpButton>
        <MpButton variant="primary" icon="bold-check" :disabled="!form.dirty.value" :loading="form.saving.value" @click="save">{{ t('wellness.save') }}</MpButton>
      </div>
    </template>
  </MpCard>
</template>
