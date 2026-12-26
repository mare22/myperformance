<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { MpBadge, MpButton, MpCardNote, MpChipRow, MpSection, MpSheet, type IconName } from '../../../components/ui'
import { MEAL_SLOTS, type MealSlot } from '../../../api/nutrition'
import { addDays, todayIso } from '../../../lib/calendar'
import { kcal as fmtKcal } from '../../../lib/format'
import { gramsText, MACROS, usePantryWords, type MacroGrams } from './pantry'

/**
 * "Dodaj u dnevnik" for a food or a recipe: how much (the default slot: a stepper or an amount with
 * its unit), which day (today or yesterday - people log in batches), then one tap on the meal slot
 * logs it. The slot is the user's choice, never derived from the clock, so there is no default:
 * the four slot buttons are the submit. The preview is what the server will freeze, worked out the
 * same way (amount x composition); the diary shows the server's numbers once it answers.
 */
const props = defineProps<{
  title: string
  subtitle?: string
  icon?: IconName
  /** the preview of what will be logged; null = unknown (a dash) */
  kcal: number | null
  macros?: MacroGrams | null
  /** the amount cannot be logged as it stands (empty, zero, unreadable) */
  invalid?: boolean
  busy?: boolean
  error?: string | null
}>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ log: [slot: MealSlot, date: string | undefined] }>()
const { t } = useI18n()
const words = usePantryWords()

type Day = 'today' | 'yesterday'
const day = ref<Day>('today')
watch(open, (o) => {
  if (o) day.value = 'today'
})
const dayOptions = computed(() => [
  { value: 'today' as Day, label: t('nutrition.pantry.log.today') },
  { value: 'yesterday' as Day, label: t('nutrition.pantry.log.yesterday') },
])
const pending = ref<MealSlot | null>(null)
watch(
  () => props.busy,
  (b) => {
    if (!b) pending.value = null
  },
)

function log(slot: MealSlot): void {
  if (props.invalid || props.busy) return
  pending.value = slot
  emit('log', slot, day.value === 'yesterday' ? addDays(todayIso(), -1) : undefined)
}
</script>

<template>
  <MpSheet v-model:open="open" :title="title" :subtitle="subtitle" :icon="icon ?? 'duotone-fork-knife'" tone="kcal">
    <div class="flex flex-col gap-4">
      <slot />
      <div class="flex flex-wrap items-center gap-2" aria-live="polite">
        <MpBadge tone="kcal" size="lg">{{ kcal === null ? '—' : t('nutrition.pantry.log.kcal', { kcal: fmtKcal(kcal) }) }}</MpBadge>
        <template v-if="macros">
          <MpBadge v-for="m in MACROS" :key="m" :tone="m" size="lg">{{ words.macroShort(m) }} {{ gramsText(macros[m]) }}</MpBadge>
        </template>
      </div>
      <MpChipRow v-model="day" :label="t('nutrition.pantry.log.day')" :options="dayOptions" />
      <MpSection size="sm" :eyebrow="t('nutrition.pantry.log.which')" eyebrow-tone="kcal" />
      <MpCardNote v-if="error" tone="watch">{{ error }}</MpCardNote>
    </div>
    <template #footer>
      <div class="grid grid-cols-2 gap-2 w-full">
        <MpButton
          v-for="slot in MEAL_SLOTS"
          :key="slot"
          :variant="pending === slot ? 'primary' : 'secondary'"
          block
          :loading="busy && pending === slot"
          :disabled="invalid || (busy && pending !== slot)"
          @click="log(slot)"
        >
          {{ words.slot(slot) }}
        </MpButton>
      </div>
    </template>
  </MpSheet>
</template>
