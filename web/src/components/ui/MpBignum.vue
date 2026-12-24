<script setup lang="ts">
import { computed } from 'vue'
import { isMissing } from '../../lib/format'
import MpDelta from './MpDelta.vue'
import MpInfo from './MpInfo.vue'
import MpStatus from './MpStatus.vue'
import type { DeltaProps, Tone } from './types'

/**
 * theme: `.mp-bignum` (kpi.css) - the hero number: label, the number (null = the dash
 * in the disabled tier), its unit or goal ("/ 2.137 kcal"), a delta pill with its baseline and a
 * status chip, a basis line (`base`: "na osnovu 14 trčanja u 90 dana") and words (slot `words`:
 * over a target is said here, never in red). `info`: the number is a form's answer, so the label is
 * an eyebrow in the tone with the "i" at the end of its line (emits `info`). `prefix`: a quiet sign
 * before the number ("≈": the number is an estimate).
 */
const props = defineProps<{
  value: string | null
  label?: string
  unit?: string
  goal?: string
  prefix?: string
  size?: 'sm' | 'lg' | 'xl'
  variant?: 'tone'
  layout?: 'row'
  delta?: DeltaProps
  status?: { text: string; tone?: Exclude<Tone, 'danger' | 'worse'> }
  base?: string
  /** the "i" button's accessible name; emits `info` */
  info?: string
  infoOpen?: boolean
}>()
const emit = defineEmits<{ info: [] }>()
const missing = computed(() => isMissing(props.value))
</script>

<template>
  <div class="mp-bignum" :data-variant="variant" :data-size="size" :data-layout="layout" :data-state="missing ? 'empty' : undefined">
    <div v-if="info" class="mp-bignum__head">
      <span class="mp-bignum__label">{{ label }}</span>
      <MpInfo :label="info" :expanded="infoOpen" @click="emit('info')" />
    </div>
    <span v-else-if="label" class="mp-bignum__label">{{ label }}</span>
    <span class="mp-num">
      <span v-if="missing" class="mp-dash">—</span>
      <template v-else><span v-if="prefix" class="mp-bignum__prefix">{{ prefix }}</span>{{ value }}<span v-if="goal" class="mp-bignum__goal">{{ goal }}</span><span v-else-if="unit" class="mp-num__unit">{{ unit }}</span></template>
    </span>
    <div v-if="(delta && !missing) || status || $slots.row" class="mp-bignum__row">
      <MpDelta v-if="delta && !missing" v-bind="delta" />
      <MpStatus v-if="status" :tone="status.tone">{{ status.text }}</MpStatus>
      <slot name="row" />
    </div>
    <span v-if="base" class="mp-bignum__base">{{ base }}</span>
    <p v-if="$slots.words" class="mp-bignum__words"><slot name="words" /></p>
  </div>
</template>
