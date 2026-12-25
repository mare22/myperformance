<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { isMissing } from '../../lib/format'
import MpIconTile from './MpIconTile.vue'
import { useAction } from './useAction'

/**
 * theme: `.mp-record` (strength.css) - a personal best, always in gold. Three shapes:
 * the card of a strip (default: a new record - medal tile and `date`, the exercise `name`, the
 * `value` with its `unit` and a `note` such as "× 5"), `variant="cell"` (one exercise's best at a
 * repetition count: the count in `pill`, the value, the date) and `variant="wide"` (an exercise
 * with a single record: medal, value with its `note`, date in one line). Strings arrive formatted; with `to` or
 * `href` the record is a link. Lay them out with MpRecords.
 */
const props = defineProps<{
  value: string | null
  unit?: string
  variant?: 'cell' | 'wide'
  name?: string
  date?: string
  note?: string
  pill?: string
  to?: RouteLocationRaw
  href?: string
}>()
const action = useAction(props, 'div')
</script>

<template>
  <component :is="action.tag.value" class="mp-record" :data-variant="variant" :href="action.href.value" @click="action.navigate">
    <template v-if="variant === 'cell'">
      <span v-if="pill" class="mp-record__pill">{{ pill }}</span>
    </template>
    <MpIconTile v-else-if="variant === 'wide'" icon="duotone-medal" tone="gold" size="md" />
    <template v-else>
      <span class="mp-record__top"><MpIconTile icon="duotone-medal" tone="gold" size="sm" /><span v-if="date" class="mp-record__date">{{ date }}</span></span>
      <span v-if="name" class="mp-record__name">{{ name }}</span>
    </template>
    <span class="mp-record__value mp-num">
      <span v-if="isMissing(value)" class="mp-dash">—</span>
      <template v-else>{{ value }}<span v-if="unit" class="mp-num__unit">{{ unit }}</span></template>
      <span v-if="note && variant !== 'cell'" class="mp-record__note">{{ note }}</span>
    </span>
    <span v-if="variant && date" class="mp-record__date">{{ date }}</span>
  </component>
</template>
