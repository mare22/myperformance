<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { InboxActivityItem, InboxFigure } from '../../../api/wellness'
import { MpButton, MpCard, MpCardNote } from '../../../components/ui'
import { climb, dateWeekday, distance, duration, hr, pace } from '../../../lib/format'
import { sportIcon, sportTone } from '../../../lib/sport'
import { useTrainingWords } from '../../training/shared'
import { carryRating, takeRating } from '../carry'
import RpeFields from '../rpe/RpeFields.vue'

/**
 * One session in Za upis: what it was (name, when, the figures the server lists for it, less what
 * the sport cannot have), the Borg scale and a note when it waits for a rating, the way to the gym
 * logger when it waits for its exercises. Save hands the rating to the sheet (which writes it and
 * then the `saved` mark); Preskoči is the sheet's (undoable). The draft lives here, so a skip and
 * its Vrati come back to what was entered; the way to the gym logger, which has no rating, carries
 * it to the next form that rates this session (this card again, or the activity's own).
 */
const props = defineProps<{ item: InboxActivityItem; shown: number; busy?: boolean }>()
const emit = defineEmits<{ save: [rating: { rpe: number | null; note: string | null }]; skip: []; leave: [] }>()
const { t } = useI18n()
const words = useTrainingWords()

const a = computed(() => props.item.activity)
const needsRpe = computed(() => props.item.needs.includes('rpe'))
const needsStrength = computed(() => props.item.needs.includes('strength'))
const carried = needsRpe.value ? takeRating(props.item.activity.id) : null
const rpe = ref<number | null>(carried?.rpe ?? (props.item.have.rpe_source === 'session' ? props.item.have.rpe : null))
const note = ref(carried?.note ?? props.item.have.note ?? '')
const ready = computed(() => rpe.value !== null || note.value.trim() !== (props.item.have.note ?? '').trim())

const when = computed(() => [dateWeekday(a.value.local_date), a.value.start_local].filter(Boolean).join(' · '))
function figure(f: InboxFigure): string | null {
  const x = a.value
  switch (f) {
    case 'distance':
      return x.distance_m ? `${distance(x.distance_m)} km` : null
    case 'moving_time':
      return x.moving_time_s ? duration(x.moving_time_s) : null
    case 'pace':
      return x.pace_s_per_km ? `${pace(x.pace_s_per_km)} /km` : null
    case 'elevation':
      return x.elevation_gain_m ? `${climb(x.elevation_gain_m)} m` : null
    case 'average_heartrate':
      return x.avg_hr ? `${hr(x.avg_hr)} bpm` : null
    case 'max_heartrate':
      return x.max_hr ? t('wellness.inbox.maxHr', { hr: hr(x.max_hr) }) : null
  }
  return null
}
const figures = computed(() =>
  props.item.figures
    .map(figure)
    .filter((v): v is string => v !== null)
    .slice(0, props.shown)
    .join(' · '),
)

function toLogger(): void {
  if (needsRpe.value) {
    carryRating(a.value.id, {
      ...(rpe.value !== null ? { rpe: rpe.value } : {}),
      ...(note.value.trim() !== (props.item.have.note ?? '').trim() ? { note: note.value } : {}),
    })
  }
  emit('leave')
}

function save(): void {
  emit('save', { rpe: rpe.value, note: note.value.trim() || null })
}
</script>

<template>
  <MpCard :title="words.title(a)" :subtitle="when" :icon="sportIcon(a.sport_type)" :tone="sportTone(a.sport_type)" size="sm">
    <MpCardNote v-if="figures">{{ figures }}</MpCardNote>
    <RpeFields v-if="needsRpe" v-model:rpe="rpe" v-model:note="note" />
    <template v-if="needsStrength">
      <MpCardNote>{{ item.have.strength_line ? t('wellness.inbox.strengthWaiting', { line: item.have.strength_line }) : t('wellness.inbox.strengthNone') }}</MpCardNote>
      <MpButton variant="soft" tone="strength" icon="bold-barbell" block :to="{ name: 'strength-new', query: { activity: String(a.id) } }" @click="toLogger">
        {{ t('wellness.inbox.logExercises') }}
      </MpButton>
    </template>
    <template #footer>
      <div class="flex w-full items-center justify-between gap-2">
        <MpButton variant="ghost" :disabled="busy" @click="emit('skip')">{{ t('wellness.inbox.skip') }}</MpButton>
        <MpButton v-if="needsRpe" variant="primary" icon="bold-check" :disabled="!ready" :loading="busy" @click="save">{{ t('wellness.save') }}</MpButton>
      </div>
    </template>
  </MpCard>
</template>
