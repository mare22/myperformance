<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { useCheckinQuery, type LikertKey, type WellnessFlag } from '../../../api/wellness'
import { MpButton, MpCard, MpChip, MpChipRow, MpField, MpFieldRow, MpInput, MpInputGroup, MpScale } from '../../../components/ui'
import { hoursMinutes, num } from '../../../lib/format'
import type { CheckinForm, NumberKey } from './useCheckinForm'

/**
 * The morning form's fields, drawn from the registry: sleep with
 * a quick picker (half hours) and a box for the exact time ("7h20", "7:20"), then the five 1-5
 * scales as big tap rows with the words of both ends - 5 is ALWAYS good, soreness included - and
 * yesterday's answer as a faint dot; then (the whole form only) resting HR, HRV and weight, and
 * the flags and the note behind one tap. `compact` (the Za upis card) draws sleep and the scales.
 */
const props = defineProps<{ form: CheckinForm; compact?: boolean }>()
const { t, te } = useI18n()
const uid = useId()

const reg = computed(() => props.form.registry.value)
// yesterday, drawn faintly beside today's answers
const prevDay = computed(() => props.form.payload.value?.prev_date ?? null)
const yesterday = useCheckinQuery(prevDay)
const prev = computed(() => (prevDay.value ? (yesterday.data.value?.record ?? null) : null))

const SLEEP_PRESETS = [6, 6.5, 7, 7.5, 8, 8.5, 9].map((h) => hoursMinutes(h * 3600))
const sleepChoice = computed<string | null>({
  get: () => {
    const typed = props.form.draft.sleep.trim().replace(/h$/i, '')
    return SLEEP_PRESETS.includes(typed) ? typed : null
  },
  set: (v) => props.form.setText('sleep', v ?? ''),
})
const sleepOptions = SLEEP_PRESETS.map((v) => ({ value: v, label: v }))

function anchor(key: string, n: number): string {
  const path = `wellness.checkin.anchors.${key}.${n}`
  return te(path) ? t(path) : ''
}
function legend(key: string): [string, string] {
  return [anchor(key, 1), anchor(key, 5)]
}
function previousText(key: LikertKey): string | undefined {
  const v = prev.value?.[key]
  if (v === null || v === undefined) return undefined
  return t('wellness.checkin.yesterdayScale', { n: v, word: anchor(key, v) })
}

const numbers = computed(() =>
  (reg.value?.fields ?? [])
    .filter((f) => f.active && f.group === 'physiology')
    .map((f) => ({ key: f.key as NumberKey, unit: f.unit ?? undefined, tone: f.key === 'weight_kg' ? ('weight' as const) : ('hr' as const) })),
)
function errorText(key: string): string | undefined {
  const code = props.form.errors.value[key]
  if (!code) return undefined
  return te(`wellness.errors.${code}`) ? t(`wellness.errors.${code}`) : t('wellness.errors.invalid')
}
function numberHint(key: NumberKey): string | undefined {
  if (props.form.measured.value.includes(key)) return t('wellness.checkin.fromDevice')
  const v = prev.value?.[key]
  return v === null || v === undefined ? undefined : t('wellness.checkin.yesterdayValue', { value: num(v, Number.isInteger(v) ? 0 : 1) })
}

const sleepCard = computed(() => ({
  title: t('wellness.checkin.fields.sleep_s'),
  icon: 'duotone-moon-stars',
  tone: 'recovery',
  window: prev.value?.sleep_s ? t('wellness.checkin.yesterdayValue', { value: hoursMinutes(prev.value.sleep_s) }) : undefined,
}))
const feelCard = computed(() => ({ title: t('wellness.checkin.feel'), icon: 'duotone-sun-horizon', tone: 'recovery', window: t('wellness.checkin.fiveIsGood') }))

const flagsOpen = ref(false)
const flagCount = computed(() => Object.values(props.form.draft.flags).filter(Boolean).length + (props.form.draft.note.trim() ? 1 : 0))
const showMore = computed(() => flagsOpen.value || flagCount.value > 0)
</script>

<template>
  <template v-if="reg">
    <!-- sleep: a half-hour picker for the thumb, a box for the exact time -->
    <component :is="compact ? 'div' : MpCard" v-bind="compact ? {} : sleepCard">
      <MpChipRow v-if="!compact" v-model="sleepChoice" :label="t('wellness.checkin.sleepQuick')" :options="sleepOptions" />
      <MpField :id="`${uid}-sleep`" :label="compact ? t('wellness.checkin.fields.sleep_s') : t('wellness.checkin.sleepExact')" :hint="errorText('sleep') ? undefined : t('wellness.checkin.sleepHint')" :error="errorText('sleep')">
        <MpChipRow v-if="compact" v-model="sleepChoice" :label="t('wellness.checkin.sleepQuick')" :options="sleepOptions" />
        <MpInputGroup unit="h" tone="recovery">
          <MpInput
            :model-value="form.draft.sleep"
            num
            inputmode="text"
            enterkeyhint="done"
            autocomplete="off"
            :placeholder="t('wellness.checkin.sleepPlaceholder')"
            @update:model-value="(v) => form.setText('sleep', String(v ?? ''))"
          />
        </MpInputGroup>
      </MpField>
    </component>

    <!-- the five scales: 5 is always good -->
    <component :is="compact ? 'div' : MpCard" v-bind="compact ? {} : feelCard">
      <div class="flex flex-col gap-4">
        <MpField v-for="f in form.scales.value" :key="f.key" :label="t(`wellness.checkin.fields.${f.key}`)" label-tag="span" :error="errorText(f.key)">
          <MpScale
            :model-value="form.draft.likert[f.key as LikertKey] ?? null"
            :count="5"
            size="lg"
            tone="recovery"
            :label="t(`wellness.checkin.fields.${f.key}`)"
            :legend="legend(f.key)"
            :reading="(n) => anchor(f.key, n)"
            :previous="prev?.[f.key as LikertKey] ?? null"
            :previous-text="previousText(f.key as LikertKey)"
            @update:model-value="(v) => form.setScale(f.key as LikertKey, v)"
          />
        </MpField>
      </div>
    </component>

    <template v-if="!compact">
      <!-- measured, optional: resting HR, HRV, weight -->
      <MpCard :title="t('wellness.checkin.measuredTitle')" icon="duotone-heartbeat" tone="hr" :window="t('wellness.checkin.optional')">
        <MpFieldRow>
          <MpField v-for="n in numbers" :key="n.key" :id="`${uid}-${n.key}`" :label="t(`wellness.checkin.fields.${n.key}`)" :hint="errorText(n.key) ? undefined : numberHint(n.key)" :error="errorText(n.key)">
            <MpInputGroup :unit="n.unit ? t(`wellness.units.${n.unit}`) : undefined" :tone="n.tone">
              <MpInput
                :model-value="form.draft[n.key]"
                num
                align="end"
                inputmode="decimal"
                enterkeyhint="done"
                autocomplete="off"
                @update:model-value="(v) => form.setText(n.key, String(v ?? ''))"
              />
            </MpInputGroup>
          </MpField>
        </MpFieldRow>
      </MpCard>

      <!-- flags and the note: one morning in five, so one tap away -->
      <MpButton v-if="!showMore" variant="ghost" icon="regular-plus" class="self-start" @click="flagsOpen = true">{{ t('wellness.checkin.more') }}</MpButton>
      <MpCard v-else :title="t('wellness.checkin.moreTitle')" icon="duotone-notebook" tone="coach" :window="t('wellness.checkin.optional')">
        <div class="flex flex-wrap gap-2" role="group" :aria-label="t('wellness.checkin.flagsLabel')">
          <MpChip
            v-for="flag in reg.flags"
            :key="flag"
            :pressed="!!form.draft.flags[flag as WellnessFlag]"
            @click="form.toggleFlag(flag as WellnessFlag)"
          >
            {{ t(`wellness.checkin.flags.${flag}`) }}
          </MpChip>
        </div>
        <MpField :id="`${uid}-note`" :label="t('wellness.checkin.note')" optional :error="errorText('note')">
          <MpInput v-model="form.draft.note" multiline mono :rows="3" maxlength="2000" :placeholder="t('wellness.checkin.notePlaceholder')" />
        </MpField>
      </MpCard>
    </template>
  </template>
</template>
