<script setup lang="ts">
import { computed } from 'vue'
import { isMissing } from '../../lib/format'

/**
 * theme: `.mp-macro` (sport.css) - one macro against its goal. `progress` 0-1 of the goal; `over`
 * fills the bar hatched and the note says it in words (never red); `floor` (a meal still waits)
 * hatches the bar - print "≥" in `value`; `value` null = the dash and an empty bar;
 * `plan` 0-1 draws the meal plan's hairline. Stack in MpMacroList, or three in MpMacroCols.
 */
const props = defineProps<{
  tone: 'protein' | 'carbs' | 'fat' | 'kcal'
  label: string
  value: string | null
  /** "/ 164 g" */
  goal?: string
  progress?: number
  plan?: number
  note?: string
  over?: boolean
  floor?: boolean
  size?: 'sm'
}>()
const missing = computed(() => isMissing(props.value))
</script>

<template>
  <div
    class="mp-macro"
    :data-tone="tone"
    :data-size="size"
    :data-state="missing ? 'empty' : over ? 'over' : undefined"
    :data-floor="floor && !missing ? '' : undefined"
    :style="{ '--mp-progress': missing ? 0 : over ? 1 : (progress ?? 0) }"
  >
    <span class="mp-macro__label">{{ label }}</span>
    <span class="mp-macro__value"><span v-if="missing" class="mp-dash">—</span><b v-else class="mp-num">{{ value }}</b>{{ goal }}</span>
    <span class="mp-macro__bar" :data-plan="plan !== undefined ? '' : undefined" :style="plan !== undefined ? { '--mp-plan': plan } : undefined" />
    <span v-if="note" class="mp-macro__note">{{ note }}</span>
  </div>
</template>
