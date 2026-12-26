<script setup lang="ts">
import { isMissing } from '../../lib/format'
import MpIcon from './MpIcon.vue'
import MpSection from './MpSection.vue'
import { bool } from './types'
import type { MuscleGroup, MuscleRow, Tone } from './types'

/**
 * theme: `.mp-musclelist` (strength.css) - every muscle in its group, for the sheet "Muscles": a
 * star that pins the muscle to the page, its name, a meter with the number of hard sets and the
 * days since. `heads` are the three column heads, `pins` the line above them ("5 of 5 on
 * the page"). A row: `sets` and `days` formatted (null = a muscle never trained: dashes),
 * `progress` 0-1 the meter, `fade` how old the work is, `starLabel` the star's name ("Quadriceps
 * on the page"), `label` the whole reading of the row for its name button.
 * A tap on a star emits `pin` with the key and the wanted state; with `full` (no more can be
 * pinned) the stars of unpinned muscles are aria-disabled and emit nothing. A tap on a name emits
 * `select`.
 */
const props = withDefaults(
  defineProps<{
    groups: ReadonlyArray<MuscleGroup>
    heads: { name: string; sets: string; days: string }
    pins?: string
    unit?: string
    full?: boolean
    tone?: Tone
  }>(),
  { tone: 'strength' },
)
const emit = defineEmits<{ pin: [key: string, pinned: boolean]; select: [key: string] }>()

const blocked = (row: MuscleRow) => props.full && !row.pinned
function star(row: MuscleRow): void {
  if (!blocked(row)) emit('pin', row.key, !row.pinned)
}
const meter = (row: MuscleRow) => Math.min(1, Math.max(0, row.progress ?? 0))
</script>

<template>
  <div class="mp-musclelist" :data-tone="tone">
    <p v-if="pins" class="mp-musclelist__pins"><MpIcon name="fill-star" />{{ pins }}</p>
    <div class="mp-musclelist__cols" aria-hidden="true"><span /><span>{{ heads.name }}</span><span>{{ heads.sets }}</span><span>{{ heads.days }}</span></div>
    <template v-for="group in groups" :key="group.key">
      <MpSection variant="rule" :eyebrow="group.title" />
      <ul class="mp-musclelist__group" :aria-label="group.title">
        <li v-for="row in group.rows" :key="row.key" class="mp-musclelist__row" :data-fade="isMissing(row.days) ? undefined : row.fade" :data-state="isMissing(row.days) ? 'empty' : undefined">
          <button type="button" class="mp-musclelist__star" :aria-pressed="bool(row.pinned)" :aria-disabled="blocked(row) ? 'true' : undefined" :aria-label="row.starLabel" @click="star(row)">
            <MpIcon :name="row.pinned ? 'fill-star' : 'regular-star'" />
          </button>
          <button type="button" class="mp-musclelist__name" :aria-label="row.label" @click="emit('select', row.key)"><span>{{ row.name }}</span></button>
          <span class="mp-musclelist__sets">
            <span class="mp-musclelist__meter" :style="{ '--mp-progress': meter(row) }" />
            <span class="mp-musclelist__num mp-num"><span v-if="isMissing(row.sets)" class="mp-dash">—</span><template v-else>{{ row.sets }}</template></span>
          </span>
          <span class="mp-musclelist__days mp-num">
            <span v-if="isMissing(row.days)" class="mp-dash">—</span>
            <template v-else>{{ row.days }}<span v-if="unit" class="mp-num__unit">{{ unit }}</span></template>
          </span>
        </li>
      </ul>
    </template>
  </div>
</template>
