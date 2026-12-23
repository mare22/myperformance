<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  MpAlert,
  MpButton,
  MpChip,
  MpChipRow,
  MpDivider,
  MpField,
  MpInput,
  MpInputGroup,
  MpSegmented,
  MpSheet,
  MpToggle,
} from '../../../components/ui'
import type { TrainingFilters } from '../../../api/training/filters'
import type { ExtentKey, FilterExtents } from '../../../api/training/types'
import { currentLocale, num, parseDecimal } from '../../../lib/format'
import { sportTone } from '../../../lib/sport'
import FeedFilterCount from './FeedFilterCount.vue'
import { DEFAULT_WINDOW, RANGE_KEYS, WINDOWS } from './feedQuery'

/**
 * The feed's whole filter contract in one sheet (bottom sheet on phone, a dialog from 1024 px):
 * sport (aliases first, then Strava's own types), session type, every range with the server's
 * extents as its hint, GPS and rating as three-way choices, commutes, the name search - and the
 * window presets at the bottom, in thumb reach, above "Show N". Nothing applies until the button:
 * the draft is counted live (FeedFilterCount) so the button says how many sessions it will show.
 */
const props = defineProps<{ filters: TrainingFilters; extents?: FilterExtents | null; focus?: 'q' | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ apply: [filters: TrainingFilters] }>()
const { t } = useI18n()

const ALIASES = ['runs', 'foot', 'strength'] as const
const SPORTS = ['Run', 'TrailRun', 'Walk', 'Hike', 'Ride', 'VirtualRide', 'WeightTraining', 'Workout', 'Swim', 'Yoga']
const DIGITS: Record<ExtentKey, number> = { km: 1, up: 0, min: 0, hr: 0, load: 0, if: 2, dcpl: 1 }

type Tri = 'any' | 'yes' | 'no'

/** A number back into its box as the user would type it: no grouping, the locale's decimal mark. */
function inputText(v: number): string {
  const s = String(Number(v.toFixed(2)))
  return currentLocale() === 'sr' ? s.replace('.', ',') : s
}
const draft = reactive({
  window: DEFAULT_WINDOW as string,
  sports: [] as string[],
  workout: 'any' as string,
  ranges: {} as Record<string, string>,
  gps: 'any' as Tri,
  rpe: 'any' as Tri,
  commute: false,
  q: '',
})
const customWindow = ref(false)

function load(): void {
  const f = props.filters
  customWindow.value = !!(f.start || f.end)
  draft.window = f.range ?? (customWindow.value ? 'custom' : DEFAULT_WINDOW)
  draft.sports = f.sport ? f.sport.split(',').map((s) => s.trim()).filter((s) => s && s !== 'all') : []
  draft.workout = f.workout_type === undefined ? 'any' : String(f.workout_type)
  draft.ranges = {}
  for (const [, lo, hi] of RANGE_KEYS) {
    for (const key of [lo, hi]) {
      const v = f[key]
      draft.ranges[key] = typeof v === 'number' ? inputText(v) : ''
    }
  }
  draft.gps = f.has_gps === undefined ? 'any' : f.has_gps ? 'yes' : 'no'
  draft.rpe = f.has_rpe === undefined ? 'any' : f.has_rpe ? 'yes' : 'no'
  draft.commute = f.include_commute === true
  draft.q = f.q ?? ''
}
watch(open, (isOpen) => isOpen && load(), { immediate: true })

const errors = computed(() => {
  const out: Record<string, boolean> = {}
  for (const [key, text] of Object.entries(draft.ranges)) {
    const v = parseDecimal(text)
    if (v !== null && Number.isNaN(v)) out[key] = true
  }
  return out
})
const invalid = computed(() => Object.keys(errors.value).length > 0)

/** The draft as filters (raw numbers; an unreadable box is left out and marked). */
const result = computed<TrainingFilters>(() => {
  const out: Record<string, unknown> = {}
  if (customWindow.value && draft.window === 'custom') {
    if (props.filters.start) out.start = props.filters.start
    if (props.filters.end) out.end = props.filters.end
  } else {
    // always said: 'all' is range=all, the feed's own default is dropped from the URL (feedQuery.ts)
    out.range = draft.window
  }
  if (draft.sports.length) out.sport = draft.sports.join(',')
  if (draft.workout !== 'any') out.workout_type = Number(draft.workout)
  for (const [key, text] of Object.entries(draft.ranges)) {
    const v = parseDecimal(text)
    if (v !== null && !Number.isNaN(v)) out[key] = v
  }
  if (draft.gps !== 'any') out.has_gps = draft.gps === 'yes'
  if (draft.rpe !== 'any') out.has_rpe = draft.rpe === 'yes'
  if (draft.commute) out.include_commute = true
  if (draft.q.trim()) out.q = draft.q.trim()
  return out as TrainingFilters
})

function toggleSport(value: string): void {
  draft.sports = draft.sports.includes(value) ? draft.sports.filter((s) => s !== value) : [...draft.sports, value]
}
function reset(): void {
  customWindow.value = false
  draft.window = DEFAULT_WINDOW
  draft.sports = []
  draft.workout = 'any'
  draft.ranges = {}
  draft.gps = 'any'
  draft.rpe = 'any'
  draft.commute = false
  draft.q = ''
}
function apply(): void {
  if (invalid.value) return
  emit('apply', result.value)
  open.value = false
}

const windowOptions = computed(() => [
  ...WINDOWS.map((w) => ({ value: w as string, label: t(`screens.feed.windowShort.${w}`) })),
  ...(customWindow.value ? [{ value: 'custom', label: t('screens.feed.windows.custom') }] : []),
])
const workoutOptions = computed(() => [
  { value: 'any', label: t('screens.feed.sheet.workoutAll') },
  { value: '0', label: t('screens.feed.sheet.workoutDefault') },
  { value: '1', label: t('screens.feed.workout.1') },
  { value: '2', label: t('screens.feed.workout.2') },
  { value: '3', label: t('screens.feed.workout.3') },
])
const triOptions = (yes: string, no: string) => [
  { value: 'any' as Tri, label: t('screens.feed.sheet.any') },
  { value: 'yes' as Tri, label: t(yes) },
  { value: 'no' as Tri, label: t(no) },
]

function hint(key: ExtentKey): string {
  const e = props.extents?.ranges[key]
  if (!e) return ''
  if (e.min === null || e.max === null) return t('screens.feed.sheet.noExtent')
  const unit = t(`screens.feed.units.${key}`)
  const span = t('screens.feed.sheet.extent', { min: num(e.min, DIGITS[key]), max: num(e.max, DIGITS[key]), unit }).trim()
  return e.missing > 0 ? `${span} · ${t('screens.feed.sheet.extentMissing', { n: e.missing })}` : span
}
function placeholder(key: ExtentKey, side: 'min' | 'max'): string {
  const v = props.extents?.ranges[key]?.[side]
  return v === null || v === undefined ? t(`screens.feed.sheet.${side === 'min' ? 'from' : 'to'}`) : num(v, DIGITS[key])
}
</script>

<template>
  <MpSheet v-model:open="open" :title="t('screens.feed.sheet.title')" icon="duotone-funnel" tone="accent">
    <div class="flex flex-col gap-5">
      <MpField :label="t('screens.feed.sheet.q')" label-tag="label">
        <template #default="{ id }">
          <MpInputGroup icon="regular-magnifying-glass">
            <MpInput :id="id" v-model="draft.q" type="search" enterkeyhint="search" :placeholder="t('screens.feed.sheet.qPlaceholder')" :autofocus="focus === 'q' ? true : undefined" @keydown.enter.prevent="apply" />
          </MpInputGroup>
        </template>
      </MpField>

      <div class="flex flex-col gap-2">
        <MpDivider :label="t('screens.feed.sheet.sport')" />
        <MpChipRow :label="t('screens.feed.sheet.sport')" wrap>
          <MpChip :pressed="draft.sports.length === 0" @click="draft.sports = []">{{ t('screens.feed.sportAlias.all') }}</MpChip>
          <MpChip v-for="a in ALIASES" :key="a" :pressed="draft.sports.includes(a)" :tone="a === 'strength' ? 'strength' : 'run'" dot @click="toggleSport(a)">{{ t(`screens.feed.sheet.aliases.${a}`) }}</MpChip>
        </MpChipRow>
        <MpChipRow :label="t('screens.feed.sheet.sportMore')" wrap>
          <MpChip v-for="s in SPORTS" :key="s" size="sm" variant="outline" :pressed="draft.sports.includes(s)" :tone="sportTone(s)" dot @click="toggleSport(s)">{{ t(`sport.${s}`) }}</MpChip>
        </MpChipRow>
      </div>

      <MpField :label="t('screens.feed.sheet.workout')" label-tag="span">
        <MpSegmented v-model="draft.workout" :label="t('screens.feed.sheet.workout')" :options="workoutOptions" block size="sm" />
      </MpField>

      <div class="flex flex-col gap-3">
        <MpDivider :label="t('screens.feed.sheet.ranges')" />
        <MpField v-for="[key, lo, hi] in RANGE_KEYS" :key="key" :label="t(`screens.feed.ranges.${key}`)" :hint="hint(key)" :error="errors[lo] || errors[hi] ? t('screens.feed.sheet.invalid') : undefined">
          <template #default="{ id }">
            <div class="grid grid-cols-2 gap-2">
              <MpInputGroup :unit="t(`screens.feed.units.${key}`) || undefined">
                <MpInput
                  :id="id"
                  v-model="draft.ranges[lo]"
                  num
                  inputmode="decimal"
                  autocomplete="off"
                  :invalid="errors[lo]"
                  :placeholder="placeholder(key, 'min')"
                  :aria-label="t('screens.feed.sheet.fromLabel', { name: t(`screens.feed.ranges.${key}`) })"
                />
              </MpInputGroup>
              <MpInputGroup :unit="t(`screens.feed.units.${key}`) || undefined">
                <MpInput
                  :id="`${id}-max`"
                  v-model="draft.ranges[hi]"
                  num
                  inputmode="decimal"
                  autocomplete="off"
                  :invalid="errors[hi]"
                  :placeholder="placeholder(key, 'max')"
                  :aria-label="t('screens.feed.sheet.toLabel', { name: t(`screens.feed.ranges.${key}`) })"
                />
              </MpInputGroup>
            </div>
          </template>
        </MpField>
      </div>

      <MpField :label="t('screens.feed.sheet.gps')" label-tag="span">
        <MpSegmented v-model="draft.gps" :label="t('screens.feed.sheet.gps')" :options="triOptions('screens.feed.sheet.gpsYes', 'screens.feed.sheet.gpsNo')" block size="sm" />
      </MpField>
      <MpField :label="t('screens.feed.sheet.rpe')" label-tag="span">
        <MpSegmented v-model="draft.rpe" :label="t('screens.feed.sheet.rpe')" :options="triOptions('screens.feed.sheet.rpeYes', 'screens.feed.sheet.rpeNo')" block size="sm" />
      </MpField>
      <MpToggle v-model="draft.commute" layout="row" :label="t('screens.feed.sheet.commute')" :hint="t('screens.feed.sheet.commuteHint')" />

      <div class="flex flex-col gap-2">
        <MpDivider :label="t('screens.feed.sheet.window')" />
        <MpChipRow v-model="draft.window" :label="t('screens.feed.sheet.window')" :options="windowOptions" wrap />
      </div>
      <MpAlert v-if="invalid" tone="watch" variant="compact" :text="t('screens.feed.sheet.invalid')" />
    </div>
    <template #footer>
      <MpButton variant="ghost" @click="reset">{{ t('screens.feed.sheet.reset') }}</MpButton>
      <FeedFilterCount :filters="result" :disabled="invalid" @apply="apply" />
    </template>
  </MpSheet>
</template>
