<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpBadge, MpField, MpInfoSheet, MpInput, MpInputGroup, MpList, MpRow, MpSegmented, MpSheet, MpToggle, MpZonebar } from '../../components/ui'
import { dateLong, num, pct } from '../../lib/format'
import { beats } from '../../lib/hrZones'
import { zoneTone } from '../training/shared'
import type { HrZonesForm } from './hrZonesForm'

/**
 * The fields of "Puls i zone", given the form (`useHrZonesForm`): the maximum heart rate, the
 * switch "Izmeni zone ručno", a thin bar of the zones and their list. With the switch off the list
 * reads the zones the maximum gives, as it is typed; with it on every zone but the top one ends in
 * a field for its last beat. Explanations are behind the "i" buttons; under the fields there are
 * only errors. The button that saves belongs to whoever shows these fields.
 */
const props = defineProps<{ form: HrZonesForm }>()
const { t } = useI18n()
const info = ref<'max' | 'zones' | 'mode' | null>(null)
const unit = computed(() => t('screens.feed.units.hr'))
const ERROR_ID = 'hr-zones-error'

const profile = computed(() => props.form.profile.value)
const shares = computed(() => profile.value.zones.hr.scheme.shares)
/** the default labels and the "i" are those of the scheme's zones: a set with another count keeps to what is on file */
const standard = computed(() => props.form.count.value === shares.value.length + 1)

const rows = computed(() => {
  const form = props.form
  const zones = form.zones.value
  const ends = form.ends.value
  const count = form.count.value
  const floor = profile.value.zones.hr.zones[0]?.lo ?? 0
  return Array.from({ length: count }, (_, i) => {
    const onFile = form.onFileText(i)
    const name = onFile.name ?? `Z${i + 1}`
    const label = onFile.label ?? (standard.value ? t(`profileSettings.heart.labels.z${i + 1}`) : null)
    const title = label ? `${name} ${label}` : name
    const zone = zones?.[i]
    const top = i === count - 1
    // a typed zone starts a beat above the last beat of the zone below, whatever the other fields say
    const below = form.manual.value && i > 0 ? beats(ends[i - 1]) : null
    const start = zone?.lo ?? (i === 0 ? (form.manual.value ? floor : null) : below !== null && !Number.isNaN(below) ? below + 1 : null)
    const lowest = i === 0 && start === 0
    let range: string | null = null
    if (top) range = start === null ? null : t('profileSettings.heart.from', { n: num(start) })
    else if (zone && zone.hi !== null) range = lowest ? t('profileSettings.heart.upTo', { n: num(zone.hi - 1) }) : `${num(zone.lo)}–${num(zone.hi - 1)}`
    return {
      key: i,
      tone: zoneTone(i),
      title,
      range,
      entry: form.manual.value && !top,
      prefix: lowest ? t('profileSettings.heart.upToPrefix') : `${start === null ? '' : num(start)}–`,
    }
  })
})
const barLabel = computed(() =>
  rows.value
    .filter((row) => row.range !== null)
    .map((row) => `${row.title} ${row.range}`)
    .join(', '),
)

/** The zones in words, each beside the share of the maximum it covers (the API's shares, as the list computes with them). */
const bands = computed(() =>
  rows.value.map((row, i) => {
    const from = shares.value[i - 1]
    const to = shares.value[i]
    const share = from === undefined ? t('profileSettings.heart.info.zones.under', { n: pct(to) }) : to === undefined ? t('profileSettings.heart.from', { n: pct(from) }) : `${num(from * 100)}–${pct(to)}`
    return { label: t('profileSettings.heart.info.zones.line', { zone: row.title, text: t(`profileSettings.heart.info.zones.z${i + 1}`) }), value: share, tone: row.tone }
  }),
)

const estimate = computed(() => profile.value.max_hr_estimate)
/** how the estimate came about; the rule's constant is the estimate plus the age it was taken from, both from the API */
const estimateText = computed(() => {
  const e = estimate.value
  return e ? t('profileSettings.heart.info.max.estimate', { base: num(e.bpm + e.age), age: num(e.age), bpm: num(e.bpm) }) : null
})
const modes = computed(() => [
  { value: 'new' as const, label: t('profileSettings.heart.mode.new') },
  { value: 'replace' as const, label: t('profileSettings.heart.mode.replace') },
])
const modeNotes = computed(() => [
  t('profileSettings.heart.info.mode.new'),
  t('profileSettings.heart.info.mode.replace', { date: dateLong(profile.value.zones.hr.valid_from) }),
])

function close(open: boolean): void {
  if (!open) info.value = null
}
</script>

<template>
  <div class="flex flex-col gap-4 min-w-0">
    <MpField id="hr-zones-max" :label="t('profileSettings.heart.max')" :error="form.errors.value.max" :info="t('profileSettings.heart.info.max.label')" :info-open="info === 'max'" @info="info = 'max'">
      <template v-if="form.estimated.value" #badge>
        <MpBadge size="sm">{{ t('profileSettings.heart.estimate') }}</MpBadge>
      </template>
      <MpInputGroup :unit="unit" tone="hr">
        <MpInput v-model="form.max.value" num inputmode="numeric" autocomplete="off" :disabled="form.manual.value" />
      </MpInputGroup>
    </MpField>

    <MpToggle v-model="form.manual.value" layout="row" tone="accent" :label="t('profileSettings.heart.manual')" :disabled="form.saving.value" />

    <div class="flex flex-col gap-2 min-w-0">
      <MpZonebar size="sm" :zones="form.bar.value" :label="barLabel || t('profileSettings.zones.title.hr')" />
      <MpList
        variant="plain"
        :title="t('profileSettings.heart.zones')"
        :info="standard ? t('profileSettings.heart.info.zones.label') : undefined"
        :info-open="info === 'zones'"
        :error="form.errors.value.zones"
        :error-id="ERROR_ID"
        @info="info = 'zones'"
      >
        <MpRow v-for="row in rows" :key="row.key" size="sm" :dot="row.tone" :title="row.title" :trailing="row.range" :entry-prefix="row.prefix">
          <template v-if="row.entry" #entry>
            <MpInput
              :model-value="form.ends.value[row.key]"
              num
              inputmode="numeric"
              autocomplete="off"
              :invalid="form.endInvalid.value[row.key]"
              :aria-label="t('profileSettings.heart.endLabel', { zone: row.title })"
              :aria-describedby="form.errors.value.zones ? ERROR_ID : undefined"
              @update:model-value="form.setEnd(row.key, String($event ?? ''))"
            />
          </template>
        </MpRow>
      </MpList>
    </div>

    <MpField
      v-if="form.needsMode.value"
      id="hr-zones-mode"
      label-tag="span"
      :label="t('profileSettings.heart.mode.label')"
      :info="t('profileSettings.heart.info.mode.label')"
      :info-open="info === 'mode'"
      @info="info = 'mode'"
    >
      <MpSegmented v-model="form.mode.value" :label="t('profileSettings.heart.mode.label')" :options="modes" size="sm" block />
    </MpField>

    <MpSheet :open="info === 'max'" variant="info" :title="t('profileSettings.heart.max')" @update:open="close">
      <MpInfoSheet :term="t('profileSettings.heart.max')" icon="duotone-heartbeat" tone="hr" :def="t('profileSettings.heart.info.max.def')" :how-label="t('profileSettings.heart.info.max.estimateLabel')">
        <template v-if="estimateText" #how>{{ estimateText }}</template>
      </MpInfoSheet>
    </MpSheet>
    <MpSheet :open="info === 'zones'" variant="info" :title="t('profileSettings.zones.title.hr')" @update:open="close">
      <MpInfoSheet v-if="standard" :term="t('profileSettings.zones.title.hr')" icon="duotone-heartbeat" tone="hr" :def="t('profileSettings.heart.info.zones.def')" :bands="bands" />
    </MpSheet>
    <MpSheet :open="info === 'mode'" variant="info" :title="t('profileSettings.heart.mode.label')" @update:open="close">
      <MpInfoSheet :term="t('profileSettings.heart.mode.label')" icon="duotone-heartbeat" tone="hr" :caveats="modeNotes" />
    </MpSheet>
  </div>
</template>
