<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpCard, MpCardNote, MpEmpty, MpInfoSheet, MpLink, MpSheet, MpZonebar, MpZonerows } from '../../../components/ui'
import type { ActivityZones } from '../../../api/training/types'
import { date, duration } from '../../../lib/format'
import { zoneBoundText } from '../shared'

/**
 * Time in zone for one model (heart rate, or pace / GAP on a run): the bar where every segment
 * prints its share, and the rows with the time. Bounds are the set valid on the session's date
 * (`valid_from`). A model that does not apply to the sport is not drawn at all (blank); one that
 * applies but has no zone time says why (`reason`).
 */
const props = defineProps<{ zones: ActivityZones; kind: 'hr' | 'pace' }>()
const { t } = useI18n()
const info = ref(false)

const title = computed(() =>
  props.kind === 'hr'
    ? t('screens.activity.sections.hrZones')
    : props.zones.model === 'gap'
      ? t('screens.activity.sections.gapZones')
      : t('screens.activity.sections.paceZones'),
)
const shares = computed(() => {
  const out: Array<number | null> = [null, null, null, null, null]
  for (const z of props.zones.zones) {
    const i = Math.min(z.zone_index, 4)
    if (z.share_pct !== null) out[i] = (out[i] ?? 0) + z.share_pct / 100
  }
  return out
})
const rows = computed(() =>
  props.zones.zones.slice(0, 5).map((z) => ({
    zone: (Math.min(z.zone_index, 4) + 1) as 1 | 2 | 3 | 4 | 5,
    name: `Z${Math.min(z.zone_index, 4) + 1}`,
    share: z.share_pct === null ? null : z.share_pct / 100,
    time: z.seconds === null ? null : duration(z.seconds),
    bound: zoneBoundText(z),
  })),
)
/** The bounds and the date they hold from, under the rows (in the header the date squeezed the title onto two lines). */
const note = computed(() => {
  const parts = rows.value.map((r) => (r.bound ? `${r.name}\u00a0${r.bound}` : null)).filter(Boolean)
  const unit = props.kind === 'hr' ? t('screens.feed.units.hr') : '/km'
  const since = props.zones.valid_from ? t('screens.activity.zones.validFrom', { date: date(props.zones.valid_from) }) : null
  if (!parts.length) return since ?? undefined
  return [`${parts.join(' · ')}\u00a0${unit}`, since].filter(Boolean).join(' · ')
})
</script>

<template>
  <MpCard v-if="zones.applies" :title="title" :icon="kind === 'hr' ? 'duotone-heartbeat' : 'duotone-gauge'" :tone="kind === 'hr' ? 'hr' : 'pace'" :info="t('screens.activity.metrics.info.zones.term')" :info-open="info" @info="info = true">
    <template v-if="zones.available">
      <MpZonebar :zones="shares" />
      <MpZonerows :rows="rows" />
      <MpCardNote v-if="note">{{ note }}</MpCardNote>
    </template>
    <MpEmpty v-else size="sm" variant="dashed" :title="title" :text="zones.reason ? t(`screens.activity.zones.reasons.${zones.reason}`) : undefined">
      <template v-if="zones.reason === 'no_zones_configured'" #actions>
        <MpLink :to="{ name: 'settings-profile' }" icon="bold-arrow-right">{{ t('screens.activity.zones.setZones') }}</MpLink>
      </template>
    </MpEmpty>
  </MpCard>
  <MpSheet v-model:open="info" :title="t('screens.activity.metrics.info.zones.term')" variant="info">
    <MpInfoSheet :term="title" :icon="kind === 'hr' ? 'duotone-heartbeat' : 'duotone-gauge'" :tone="kind === 'hr' ? 'hr' : 'pace'" :def="t('screens.activity.metrics.info.zones.def')" :source="t(`screens.activity.zones.${zones.counts}`)" />
  </MpSheet>
</template>
