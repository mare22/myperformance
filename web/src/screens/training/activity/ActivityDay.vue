<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpBadge, MpBignum, MpCard, MpCardNote, MpKpi, MpKpiGrid, MpList, MpRow, MpStatus, type IconName, type Tone } from '../../../components/ui'
import type { ActivityPayload, CheckinFields, JournalEntryRow, JournalFollowupRow } from '../../../api/training/types'
import { date, hoursMinutes, kg, num } from '../../../lib/format'
import { bodyIcon, bodyTone, useBodyWords } from '../../wellness/body/words'
import { DESKTOP, useMedia } from '../useMedia'

/**
 * How the session felt (the session RPE, Borg CR10, from the journal or Strava, with its note and
 * the load it gives) and that day around it: journal entries, what was written that day under an
 * injury or an illness (its 0-10 rating, how training went, the text; a doorway to the record),
 * the morning check-in, the day's load. Read-only here; ratings are written in the journal.
 * Nothing on file = said in words, never a 0.
 */
const props = defineProps<{ payload: ActivityPayload; part: 'rpe' | 'day' }>()
const { t } = useI18n()
/** The check-in tiles: 3 across in the desktop aside, 2 on a phone (a 3-up tile is ~95 px there and breaks "Raspoloženje", the Serbian "Mood", mid-word). */
const desktop = useMedia(DESKTOP)

const rpe = computed(() => props.payload.rpe)
const rpeWords = computed(() => (rpe.value.value === null ? undefined : t(`screens.activity.rpe.words.${Math.round(rpe.value.value)}`)))

const day = computed(() => props.payload.day)
function journalIcon(e: JournalEntryRow): IconName {
  return e.type === 'weight' ? 'duotone-scales' : 'duotone-notebook'
}
function journalTone(e: JournalEntryRow): Tone {
  return e.type === 'injury' || e.type === 'illness' ? 'watch' : e.type === 'weight' ? 'weight' : 'coach'
}
function journalTitle(e: JournalEntryRow): string {
  const type = e.type ? t(`screens.activity.day.types.${e.type}`) : ''
  return [type, e.label ?? e.area].filter(Boolean).join(' · ') || type
}
function journalSub(e: JournalEntryRow): string | undefined {
  const parts: string[] = []
  if (e.severity !== null) parts.push(t('screens.activity.day.severity', { n: e.severity }))
  if (e.type === 'injury' || e.type === 'illness') parts.push(e.resolved && e.resolved_on ? t('screens.activity.day.resolved', { date: date(e.resolved_on) }) : t('screens.activity.day.ongoing'))
  return parts.join(' · ') || undefined
}

/** That day's rows under an injury or an illness; an answer that carries no list of them has none. */
const body = useBodyWords()
const followups = computed<JournalFollowupRow[]>(() => day.value.followups ?? [])
/** An injury or illness that began that day is said by its opening row, not twice. */
const journal = computed(() => day.value.journal.filter((e) => !followups.value.some((f) => f.entry_id === e.id)))
function followupTitle(f: JournalFollowupRow): string {
  return [body.title(f), f.kind === 'log' ? null : body.rowWord({ kind: f.kind, opens: false })].filter(Boolean).join(' · ')
}

type Field = { key: keyof CheckinFields; value: string | null; unit?: string }
const checkin = computed<Field[]>(() => {
  const c = day.value.checkin
  if (!c) return []
  const likert = (v: number | null) => (v === null ? null : t('screens.activity.day.likert', { v }))
  const list: Field[] = [
    { key: 'sleep_s', value: c.sleep_s === null ? null : hoursMinutes(c.sleep_s), unit: 'h' },
    { key: 'resting_hr', value: c.resting_hr === null ? null : num(c.resting_hr) },
    { key: 'hrv_rmssd_ms', value: c.hrv_rmssd_ms === null ? null : num(c.hrv_rmssd_ms), unit: 'ms' },
    { key: 'fatigue', value: likert(c.fatigue) },
    { key: 'soreness', value: likert(c.soreness) },
    { key: 'mood', value: likert(c.mood) },
  ]
  if (c.weight_kg !== null) list.push({ key: 'weight_kg', value: kg(c.weight_kg), unit: 'kg' })
  return list.filter((f) => f.value !== null)
})
const hasDay = computed(() => day.value.journal.length > 0 || followups.value.length > 0 || checkin.value.length > 0 || day.value.checkin?.note || day.value.load)
</script>

<template>
  <MpCard v-if="part === 'rpe'" :title="t('screens.activity.sections.rpe')" :window="t('screens.activity.rpe.scale')" icon="duotone-lightning" tone="fatigue">
    <template v-if="rpe.value !== null">
      <MpBignum :value="num(rpe.value, Number.isInteger(rpe.value) ? 0 : 1)" unit="/ 10" size="sm" layout="row">
        <template #row>
          <MpStatus tone="info">{{ rpeWords }}</MpStatus>
          <MpBadge v-if="rpe.source" size="sm">{{ t(`screens.activity.rpe.sources.${rpe.source}`) }}</MpBadge>
        </template>
      </MpBignum>
      <MpKpiGrid v-if="rpe.srpe_load !== null" :cols="2">
        <MpKpi size="sm" tone="fatigue" :label="t('screens.activity.rpe.srpe')" :value="num(rpe.srpe_load)" />
      </MpKpiGrid>
      <MpCardNote v-if="rpe.note">{{ rpe.note }}</MpCardNote>
    </template>
    <template v-else>
      <MpStatus>{{ t('screens.activity.rpe.none') }}</MpStatus>
      <MpCardNote>{{ t('screens.activity.rpe.noneText') }}</MpCardNote>
    </template>
  </MpCard>

  <MpCard v-else-if="part === 'day' && hasDay" :title="t('screens.activity.sections.day')" :window="date(day.date)" icon="duotone-calendar-dots" tone="recovery">
    <MpList v-if="day.journal.length || followups.length" variant="plain">
      <MpRow v-for="e in journal" :key="e.id" :icon="journalIcon(e)" :tone="journalTone(e)" :title="journalTitle(e)" :sub="journalSub(e) ?? e.note ?? undefined" :trailing="e.type === 'weight' && e.value !== null ? kg(e.value) : undefined" :trailing-unit="e.type === 'weight' ? 'kg' : undefined" />
      <MpRow
        v-for="f in followups"
        :key="`f${f.id}`"
        :icon="bodyIcon(f.type)"
        :tone="bodyTone(f.type)"
        :title="followupTitle(f)"
        :sub="f.note ?? body.rowMeta(f)"
        wrap
        :trailing="f.rating !== null ? num(f.rating) : undefined"
        :trailing-unit="f.rating !== null ? t('screens.activity.day.ratingOf') : undefined"
        :to="{ name: 'body-entry', params: { id: f.entry_id } }"
      />
    </MpList>
    <MpKpiGrid v-if="checkin.length" :cols="desktop ? 3 : 2">
      <MpKpi v-for="f in checkin" :key="f.key" size="sm" variant="plain" :label="t(`screens.activity.day.fields.${f.key}`)" :value="f.value" :unit="f.unit" />
    </MpKpiGrid>
    <MpCardNote v-if="day.checkin?.note">{{ day.checkin.note }}</MpCardNote>
    <MpKpiGrid v-if="day.load" :cols="2">
      <MpKpi size="sm" tone="fatigue" :label="t('screens.activity.day.load')" :value="num(day.load.load)" :sub="day.load.partial ? t('screens.feed.calendar.loadFloor') : undefined" />
    </MpKpiGrid>
  </MpCard>
</template>
