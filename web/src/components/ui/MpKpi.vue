<script setup lang="ts">
import { computed } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { isMissing } from '../../lib/format'
import MpDelta from './MpDelta.vue'
import MpIcon from './MpIcon.vue'
import MpIconTile from './MpIconTile.vue'
import MpStatus from './MpStatus.vue'
import type { IconName } from './icons'
import { bool } from './types'
import type { DeltaProps, Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-kpi` (kpi.css) - one metric: label, value (already formatted; null or
 * "—" is drawn as the dash, never 0) with its unit, a delta that names its baseline, an optional
 * caption (`sub`), a status chip in words (`status`, tpl-statistika: "U ravnoteži"), icon tile and
 * sparkline (slot `spark`). With `to` it is a doorway (chevron).
 * Inside an MpCard it becomes a well by itself.
 */
const props = defineProps<{
  label: string
  value: string | null
  unit?: string
  tone?: Tone
  size?: 'sm' | 'lg'
  variant?: 'tone' | 'plain' | 'interactive'
  loading?: boolean
  delta?: DeltaProps
  sub?: string
  /** a status chip in words (never a verdict colour: ok | watch | info or a metric tone) */
  status?: { text: string; tone?: Exclude<Tone, 'danger' | 'worse'> }
  icon?: IconName
  pressed?: boolean
  to?: RouteLocationRaw
  href?: string
}>()
const action = useAction(props, 'div')
const missing = computed(() => isMissing(props.value))
</script>

<template>
  <component
    :is="action.tag.value"
    class="mp-kpi"
    :href="action.href.value"
    :data-tone="tone"
    :data-size="size"
    :data-variant="variant"
    :data-state="loading ? 'loading' : missing ? 'empty' : undefined"
    :aria-pressed="pressed === undefined ? undefined : bool(pressed)"
    @click="action.navigate"
  >
    <span class="mp-kpi__label">{{ label }}</span>
    <span class="mp-kpi__value mp-num">
      <span v-if="missing" class="mp-dash">—</span>
      <template v-else>{{ value }}<span v-if="unit" class="mp-num__unit">{{ unit }}</span></template>
    </span>
    <MpDelta v-if="delta && !missing" v-bind="delta" size="sm" />
    <MpStatus v-if="status && !missing" :tone="status.tone" size="sm">{{ status.text }}</MpStatus>
    <span v-if="sub" class="mp-kpi__sub">{{ sub }}</span>
    <span v-if="icon" class="mp-kpi__icon"><MpIconTile :icon="icon" size="sm" /></span>
    <span v-if="$slots.spark" class="mp-kpi__spark" aria-hidden="true"><slot name="spark" /></span>
    <MpIcon v-if="action.isLink.value" name="regular-caret-right" class="mp-kpi__chevron" />
  </component>
</template>
