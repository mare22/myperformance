<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { Tone } from './types'
import { useAction } from './useAction'

/**
 * theme: `.mp-session` (sport.css) - a planned session. States: planned · today (hero) · done ·
 * missed · moved · skipped · unknown (the watch has not synced past the day: never drawn as missed)
 * · rest (counts and words, never an adherence %). `variant="card"` is the
 * Danas hero: no day column, bigger title, `desc` (the coach's sentence) or `steps` (a proportional
 * strip of the workout's parts, each in its zone). Stack a week in MpSessionList.
 */
const props = defineProps<{
  title: string
  target?: string
  icon: IconName
  tone: Tone
  state?: 'planned' | 'today' | 'done' | 'missed' | 'moved' | 'skipped' | 'unknown' | 'rest'
  variant?: 'card'
  /** the day column (list variant): "Čet" + "12" */
  day?: { wd: string; d: string }
  /** "~50" + unit "min" */
  minutes?: string
  minutesUnit?: string
  stateLabel?: string
  desc?: string
  steps?: Array<{ share: number; zone: 1 | 2 | 3 | 4 | 5 }>
  to?: RouteLocationRaw
  href?: string
}>()
const action = useAction(props, 'div')
</script>

<template>
  <component :is="action.tag.value" class="mp-session" :href="action.href.value" :data-state="state" :data-variant="variant" @click="action.navigate">
    <span v-if="day && variant !== 'card'" class="mp-session__day"><span class="mp-session__wd">{{ day.wd }}</span><span class="mp-session__d mp-num">{{ day.d }}</span></span>
    <MpIconTile :icon="icon" :tone="tone" :size="variant === 'card' ? 'lg' : 'md'" />
    <span class="mp-session__main"><span class="mp-session__title">{{ title }}</span><span v-if="target" class="mp-session__target">{{ target }}</span></span>
    <span v-if="minutes || stateLabel" class="mp-session__meta">
      <span v-if="minutes" class="mp-session__minutes mp-num">{{ minutes }}<span class="mp-num__unit">{{ minutesUnit ?? 'min' }}</span></span>
      <span v-if="stateLabel" class="mp-session__state">{{ stateLabel }}</span>
    </span>
    <span v-if="desc" class="mp-session__desc">{{ desc }}</span>
    <span v-if="steps?.length" class="mp-session__steps" :data-tone="`zone-${steps[0]!.zone}`" aria-hidden="true">
      <i v-for="(step, i) in steps" :key="i" :style="{ '--mp-progress': step.share, '--tone': `var(--zone-${step.zone})` }" />
    </span>
  </component>
</template>
