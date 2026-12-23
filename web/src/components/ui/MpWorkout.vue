<script setup lang="ts">
import MpIcon from './MpIcon.vue'
import type { WorkoutPart, WorkoutTarget } from './types'

/**
 * theme: `.mp-workout` (sport.css) - a session's parts as bars you tap. The screen
 * hands over the parts already on the plot's scale (share = minutes, progress 0-1, zone tone) and
 * the chosen part's pills; exactly one part is chosen (`v-model:selected`). `mode="done"` dims the
 * bars under `trace` (polyline points on a 0-100 box) and its `end` dot.
 */
defineProps<{
  parts: WorkoutPart[]
  guides?: Array<{ at: number; label: string }>
  ticks?: Array<{ at: number; label: string }>
  mode?: 'plan' | 'done'
  size?: 'sm'
  /** Minutes after the plan (the activity ran longer). */
  spacer?: number
  trace?: string | null
  end?: { x: number; y: number } | null
  name?: string | null
  targets?: WorkoutTarget[]
  label?: string
}>()
const selected = defineModel<number>('selected', { default: 0 })

function onKey(e: KeyboardEvent, i: number, count: number) {
  const to = e.key === 'ArrowRight' ? i + 1 : e.key === 'ArrowLeft' ? i - 1 : null
  if (to === null || to < 0 || to >= count) return
  e.preventDefault()
  selected.value = to
  const bars = (e.currentTarget as HTMLElement).parentElement?.querySelectorAll<HTMLButtonElement>('.mp-workout__step')
  bars?.[to]?.focus()
}
</script>

<template>
  <figure class="mp-workout" :data-mode="mode ?? 'plan'" :data-size="size">
    <div class="mp-workout__plot">
      <div class="mp-workout__area">
        <span v-for="g in guides" :key="g.label" class="mp-workout__guide" :style="{ '--mp-at': g.at }"><span>{{ g.label }}</span></span>
        <div class="mp-workout__bars" role="group" :aria-label="label">
          <button
            v-for="(p, i) in parts"
            :key="i"
            class="mp-workout__step"
            type="button"
            :data-tone="p.tone"
            :data-state="p.open ? 'open' : undefined"
            :aria-pressed="i === selected ? 'true' : 'false'"
            :aria-label="p.label"
            :tabindex="i === selected ? 0 : -1"
            :style="{ '--mp-share': p.share + (p.rangeShare ?? 0), '--mp-progress': p.progress }"
            @click="selected = i"
            @keydown="onKey($event, i, parts.length)"
          >
            <span class="mp-workout__bar" :style="p.rangeShare ? { '--mp-share': p.share } : undefined" />
            <span v-if="p.rangeShare" class="mp-workout__bar" data-part="range" :style="{ '--mp-share': p.rangeShare }" />
          </button>
          <span v-if="spacer" class="mp-workout__spacer" :style="{ '--mp-share': spacer }" />
        </div>
        <svg v-if="trace" class="mp-workout__trace" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true"><polyline :points="trace" /></svg>
        <span v-if="trace && end" class="mp-workout__end" :style="{ '--x': end.x, '--y': end.y }" />
      </div>
    </div>
    <div v-if="ticks?.length" class="mp-workout__axis" aria-hidden="true">
      <span v-for="tk in ticks" :key="tk.label" :style="{ '--mp-at': tk.at }">{{ tk.label }}</span>
    </div>
    <div v-if="name || targets?.length" class="mp-workout__pick" aria-live="polite">
      <span v-if="name" class="mp-workout__name">{{ name }}</span>
      <span v-for="tg in targets" :key="tg.icon + tg.main" class="mp-workout__target" :data-tone="tg.tone">
        <MpIcon :name="tg.icon" />{{ tg.main }}<small v-if="tg.small">{{ tg.small }}</small>
      </span>
    </div>
  </figure>
</template>
