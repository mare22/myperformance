<script setup lang="ts">
import { computed } from 'vue'
import { isMissing } from '../../lib/format'
import { tileColumns, tilesTight } from './strengthLayout'
import type { SetTile, Tone } from './types'

/**
 * theme: `.mp-settiles` (strength.css) - the sets of one session, each a tile: the weight (or the
 * seconds, or the count) large with a small unit, what it was done for under it ("× 5",
 * "ponavljanja"). All strings arrive formatted; a null value is the dash. `state`: `top` tints the
 * heaviest set in the tone, `warmup` draws a set that does not count dashed and quiet. The grid
 * holds at most five tiles in a row with the rows evened out (7 is 4 + 3, 10 is 5 + 5) and sets
 * long numbers smaller by itself; `cols` overrides the count of columns. `label` names the list.
 */
const props = withDefaults(
  defineProps<{
    sets: ReadonlyArray<SetTile>
    label: string
    cols?: 1 | 2 | 3 | 4 | 5
    tone?: Tone
  }>(),
  { tone: 'strength' },
)
const columns = computed(() => props.cols ?? tileColumns(props.sets.length))
const tight = computed(() => tilesTight(props.sets.map((set) => set.value), columns.value))
</script>

<template>
  <div class="mp-settiles" :data-cols="columns" :data-fit="tight ? 'tight' : undefined" :data-tone="tone" role="list" :aria-label="label">
    <div v-for="(set, index) in sets" :key="index" class="mp-settiles__tile" role="listitem" :data-state="set.state">
      <span class="mp-settiles__value mp-num">
        <span v-if="isMissing(set.value)" class="mp-dash">—</span>
        <template v-else>{{ set.value }}<span v-if="set.unit" class="mp-num__unit">{{ set.unit }}</span></template>
      </span>
      <span v-if="set.sub" class="mp-settiles__sub">{{ set.sub }}</span>
    </div>
  </div>
</template>
