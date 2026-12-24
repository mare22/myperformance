<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { isMissing } from '../../lib/format'
import MpSetBars from './MpSetBars.vue'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-row[data-variant="session"]` (lists.css) - an earlier session of one exercise: the
 * date (`when`, formatted), a bar per set (`bars`: numbers in one unit, `barsMax` what they are
 * measured against, `barsLabel` their reading: "3 serije") and the best set - `value` with its
 * `unit` and a `note` beside it ("× 5"). A null value is the dash. A row with `to`/`href` is a
 * link to that session.
 */
const props = withDefaults(
  defineProps<{
    when: string
    bars: ReadonlyArray<number | null>
    barsLabel: string
    barsMax?: number | null
    value: string | null
    unit?: string
    note?: string
    tone?: Tone
    to?: RouteLocationRaw
    href?: string
  }>(),
  { tone: 'strength' },
)
const action = useAction(props, 'div')
</script>

<template>
  <component :is="action.tag.value" class="mp-row" data-variant="session" :href="action.href.value" @click="action.navigate">
    <span class="mp-row__when">{{ when }}</span>
    <MpSetBars :values="bars" :max="barsMax" :label="barsLabel" :tone="tone" />
    <span class="mp-row__trailing mp-num">
      <span v-if="isMissing(value)" class="mp-dash">—</span>
      <template v-else>{{ value }}<span v-if="unit" class="mp-num__unit">{{ unit }}</span></template>
      <span v-if="note" class="mp-row__trailing-note">{{ note }}</span>
    </span>
  </component>
</template>
