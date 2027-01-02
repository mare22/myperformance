<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { MEAL_SLOTS, type MealSlot } from '../../../api/nutrition'
import { MpButton, MpCheck, MpCheckList, MpDatepicker, MpDaystrip, MpField, MpRow, MpSegmented, MpSheet, type Tone } from '../../../components/ui'
import { dateWeekday, toDate, weekday } from '../../../lib/format'
import { copyButtonLabel, copyDays, copyWhere, relativeDay, shiftDay } from './copy'

/**
 * Copy a food - or a whole slot - into a slot of any day (the diary's swipe "Copy", the edit
 * sheet's "Copy", a slot's "Copy meal"). What: the one row, or the slot's costed items, all ticked
 * (untick what should stay). Day: three weeks around the user's today on a strip, "Other date"
 * for any day the API takes (up to a year ahead). Meal: the four slots. It starts on the user's
 * TODAY - not the day on screen - and the slot the food came from, so "yesterday's breakfast again
 * today" is two taps. One button says where it goes; the copy itself is the screen's
 * (useDiaryWrites.copyItems: numbers as stored, the toast, the undo).
 */
export interface CopyRow {
  id: number
  name: string
  serving: string
  /** formatted; null = the dash */
  kcal: string | null
}
export interface CopyFrom {
  date: string
  slot: MealSlot | null
  rows: CopyRow[]
  /** the slot's "Copy meal": a checklist, and the title names the slot */
  whole: boolean
}
export interface CopyChosen {
  itemIds: number[]
  date: string
  slot: MealSlot
  /** for the toast: where it went ("večeru · sutra") and what went (a name, or "3 foods") */
  where: string
  what: string
}

const props = defineProps<{
  source: CopyFrom | null
  /** the user's today (DiaryPayload.today) */
  today: string
  weekStart: number
  /** logged days: a dot on the strip and in the picker */
  dots: Record<string, Tone>
}>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ copy: [chosen: CopyChosen] }>()
const { t } = useI18n()

const picked = ref(new Set<number>())
const day = ref('')
const slot = ref<MealSlot | null>(null)
const otherOpen = ref(false)
const otherDay = ref<string | null>(null)
const stripBox = ref<HTMLElement | null>(null)

watch(open, (isOpen) => {
  if (!isOpen || !props.source) return
  picked.value = new Set(props.source.rows.map((r) => r.id))
  day.value = props.today
  slot.value = props.source.slot
  otherOpen.value = false
  otherDay.value = null
  void centre()
})

/** the chosen day in the middle of the strip (it scrolls sideways; nothing else moves) */
async function centre(): Promise<void> {
  await nextTick()
  const strip = stripBox.value?.querySelector<HTMLElement>('.mp-daystrip')
  const chosen = strip?.querySelector<HTMLElement>('[aria-selected="true"]')
  if (strip && chosen) strip.scrollLeft = chosen.offsetLeft - strip.clientWidth / 2 + chosen.offsetWidth / 2
}

function capital(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1)
}

const strip = computed(() =>
  copyDays(props.today, day.value).map((iso) => ({
    key: iso,
    name: capital(weekday(iso)),
    num: String(toDate(iso)?.getDate() ?? ''),
    dots: props.dots[iso] ? [props.dots[iso]!] : [],
    today: iso === props.today,
    selected: iso === day.value,
    future: iso > props.today,
  })),
)
function pickDay(iso: string): void {
  day.value = iso
  otherOpen.value = false
}
watch(otherDay, (iso) => {
  if (!iso) return
  day.value = iso
  otherOpen.value = false
  void centre()
})

const slotOptions = computed(() => MEAL_SLOTS.map((s) => ({ value: s, label: t(`nutrition.diary.slot.${s}`) })))
const slotModel = computed({
  get: () => slot.value ?? undefined,
  set: (v: MealSlot | undefined) => {
    slot.value = v ?? null
  },
})

function toggle(id: number, on: unknown): void {
  const next = new Set(picked.value)
  if (on) next.add(id)
  else next.delete(id)
  picked.value = next
}
function hintOf(row: CopyRow): string {
  return row.kcal === null ? row.serving : [row.serving, `${row.kcal} kcal`].filter(Boolean).join(' · ')
}

const dayWords = (iso: string) => {
  const rel = relativeDay(iso, props.today)
  return rel ? t(`nutrition.diary.copy.when.${rel}`) : dateWeekday(iso)
}
const title = computed(() => {
  const s = props.source
  if (!s?.whole || !s.slot) return t('nutrition.diary.copy.title')
  return t('nutrition.diary.copy.titleSlot', { slot: t(`nutrition.diary.slotInto.${s.slot}`) })
})
const subtitle = computed(() => {
  const s = props.source
  if (!s) return undefined
  const from = t(`nutrition.diary.slot.${s.slot ?? 'none'}`).toLocaleLowerCase(t('ui.intlLocale'))
  return t('nutrition.diary.copy.from', { slot: from, day: dayWords(s.date) })
})

const chosenIds = computed(() => (props.source?.rows ?? []).filter((r) => picked.value.has(r.id)).map((r) => r.id))
const label = computed(() =>
  copyButtonLabel({ chosen: chosenIds.value.length, total: props.source?.rows.length ?? 0, slot: slot.value, date: day.value, today: props.today }, t, dateWeekday),
)
const ready = computed(() => chosenIds.value.length > 0 && slot.value !== null && !!day.value)
const maxDay = computed(() => shiftDay(props.today, 366))

function go(): void {
  const s = props.source
  if (!s || !ready.value || !slot.value) return
  const ids = chosenIds.value
  const one = ids.length === 1 ? s.rows.find((r) => r.id === ids[0]) : undefined
  emit('copy', {
    itemIds: ids,
    date: day.value,
    slot: slot.value,
    where: copyWhere(slot.value, day.value, props.today, t, dateWeekday),
    what: one ? one.name : t('nutrition.diary.toast.copiedItems', { n: ids.length }, ids.length),
  })
  open.value = false
}
</script>

<template>
  <MpSheet v-model:open="open" :title="title" :subtitle="subtitle" icon="duotone-copy" tone="kcal">
    <div v-if="source" class="flex flex-col gap-4">
      <MpField :label="t('nutrition.diary.copy.what')" label-tag="span">
        <MpRow v-if="!source.whole && source.rows[0]" :title="source.rows[0].name" :sub="source.rows[0].serving" :trailing="source.rows[0].kcal" trailing-unit="kcal" />
        <MpCheckList v-else>
          <MpCheck v-for="row in source.rows" :key="row.id" :model-value="picked.has(row.id)" layout="row" :label="row.name" :hint="hintOf(row)" @update:model-value="toggle(row.id, $event)" />
        </MpCheckList>
      </MpField>

      <MpField :label="t('nutrition.diary.copy.day')" label-tag="span">
        <div ref="stripBox"><MpDaystrip :label="t('nutrition.diary.copy.day')" :days="strip" @select="pickDay" /></div>
        <MpButton class="self-start" variant="ghost" size="sm" icon="regular-calendar-blank" :aria-expanded="otherOpen" @click="otherOpen = !otherOpen">{{ t('nutrition.diary.copy.otherDate') }}</MpButton>
        <MpDatepicker v-if="otherOpen" v-model="otherDay" variant="inline" :week-start="weekStart" :today="today" :dots="dots" :max="maxDay" :footer="false" />
      </MpField>

      <MpField :label="t('nutrition.diary.copy.meal')" label-tag="span">
        <MpSegmented v-model="slotModel" :label="t('nutrition.diary.copy.meal')" :options="slotOptions" variant="accent" tone="accent" block />
      </MpField>
    </div>
    <template #footer>
      <MpButton variant="primary" icon="regular-copy" :disabled="!ready" @click="go">{{ label }}</MpButton>
    </template>
  </MpSheet>
</template>
