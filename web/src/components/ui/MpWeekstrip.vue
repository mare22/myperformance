<script setup lang="ts">
import { isMissing } from '../../lib/format'
import MpIcon from './MpIcon.vue'
import type { WeekDay } from './types'

/**
 * theme: `.mp-weekstrip` (sport.css) - the week with today in it (Runna). Day states: done (lime) ·
 * gym · today (lime ring) · planned (dashed) · rest (dash) · missed · moved · skipped · unknown (not
 * synced yet: never drawn as missed). Emits `select`.
 * The week total above it is MpWeekstripHead.
 */
defineProps<{ days: WeekDay[]; label?: string }>()
const emit = defineEmits<{ select: [day: WeekDay] }>()
</script>

<template>
  <div class="mp-weekstrip" role="group" :aria-label="label">
    <button
      v-for="day in days"
      :key="day.key"
      type="button"
      class="mp-weekstrip__day"
      :data-state="day.state"
      :aria-selected="day.selected ? 'true' : undefined"
      @click="emit('select', day)"
    >
      <span class="mp-weekstrip__name">{{ day.name }}</span>
      <span class="mp-weekstrip__dot"><MpIcon v-if="day.dotIcon" :name="day.dotIcon" /><template v-else>{{ day.dotText ?? '' }}</template></span>
      <span class="mp-weekstrip__km"><span v-if="isMissing(day.value)" class="mp-dash">—</span><template v-else>{{ day.value }}</template></span>
    </button>
  </div>
</template>
