<script setup lang="ts">
import type { Tone } from './types'

/**
 * theme: `.mp-daystrip` (sport.css) - scrollable days with sport dots; `today` is the accent,
 * `selected` the chosen day, `future` dimmed. Emits `select` with the day's key.
 */
defineProps<{
  label?: string
  days: Array<{ key: string; name: string; num: string; dots?: Tone[]; today?: boolean; selected?: boolean; future?: boolean }>
}>()
const emit = defineEmits<{ select: [key: string] }>()
</script>

<template>
  <div class="mp-daystrip" role="group" :aria-label="label">
    <button
      v-for="day in days"
      :key="day.key"
      type="button"
      class="mp-daystrip__day"
      :aria-current="day.today ? 'date' : undefined"
      :aria-selected="day.selected ? 'true' : undefined"
      :data-state="day.future ? 'future' : undefined"
      @click="emit('select', day.key)"
    >
      <span class="mp-daystrip__name">{{ day.name }}</span><span class="mp-daystrip__num mp-num">{{ day.num }}</span>
      <span class="mp-daystrip__dots"><i v-for="(tone, i) in day.dots ?? []" :key="i" :data-tone="tone" /></span>
    </button>
  </div>
</template>
