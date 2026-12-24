<script setup lang="ts">
import { computed } from 'vue'
import type { MuscleFade, Tone } from './types'

/**
 * theme: `.mp-ring` (sport.css) - progress ring. `value` 0-1 (null = grey ring with a dash);
 * `over` fills it and the `sub` line says by how much (in words, in the tone colour). `label` is
 * the accessible reading ("651 kcal ostalo"). An empty ring with a `display` prints it in the
 * disabled tier (a figure not reached yet: the plan's kcal before anything is eaten). Sizes: sm 44 (value only) · md 84 · lg 120 · xl 160.
 * `over` is drawn hatched (segmented) in the same hue; `floor` (a meal still waits) segments the
 * track - the part that is not known yet. `plan` 0-1 draws the meal plan's hairline across the track
 * (where the plan sits against the goal; not drawn at 0 or from 1 on, where it would read as the arc's start).
 * `variant="muscle"`: the 52 px ring of a muscle - the arc is how hard it worked, `display` + `unit`
 * the days since ("8" + "d", in a smaller type from three digits on), `fade` how old that is (fresh =
 * the tone, fading = half of it, stale = grey); `value` null is a muscle never trained. `decorative` hides the ring from assistive
 * technology when the element around it carries the reading (a cell of MpMuscles).
 */
const props = defineProps<{
  value: number | null
  label: string
  /** the number inside, already formatted */
  display?: string
  /** a small unit after the number (the muscle ring's "d") */
  unit?: string
  sub?: string
  tone?: Tone
  size?: 'sm' | 'md' | 'lg' | 'xl'
  variant?: 'muscle'
  fade?: MuscleFade
  decorative?: boolean
  over?: boolean
  floor?: boolean
  /** the meal plan's hairline, 0-1 of the full ring */
  plan?: number | null
}>()
const empty = computed(() => props.value === null || props.value === undefined)
const planAt = computed(() => (typeof props.plan === 'number' && props.plan > 0.005 && props.plan < 0.995 ? props.plan : null))
</script>

<template>
  <span
    class="mp-ring"
    :data-tone="tone"
    :data-size="size"
    :data-variant="variant"
    :data-fade="empty ? undefined : fade"
    :data-state="empty ? 'empty' : over ? 'over' : (value ?? 0) <= 0 ? 'zero' : undefined"
    :data-floor="floor && !empty ? '' : undefined"
    :data-fit="(display ?? '').length >= (variant === 'muscle' ? 3 : 5) ? 'tight' : undefined"
    :style="{ '--mp-progress': empty ? 0 : over ? 1 : Math.min(1, Math.max(0, value ?? 0)), '--mp-plan': planAt ?? undefined }"
    :role="decorative ? undefined : 'img'"
    :aria-label="decorative ? undefined : label"
    :aria-hidden="decorative ? 'true' : undefined"
  >
    <svg viewBox="0 0 100 100" aria-hidden="true">
      <circle class="mp-ring__track" cx="50" cy="50" r="44" pathLength="100" />
      <circle class="mp-ring__fill" cx="50" cy="50" r="44" pathLength="100" />
      <circle v-if="planAt !== null" class="mp-ring__plan" cx="50" cy="50" r="44" pathLength="100" />
    </svg>
    <span class="mp-ring__label">
      <span class="mp-ring__value mp-num"><span v-if="empty && !display" class="mp-dash">—</span><template v-else>{{ display }}<span v-if="unit" class="mp-num__unit">{{ unit }}</span></template></span>
      <span v-if="sub && size !== 'sm'" class="mp-ring__sub">{{ sub }}</span>
    </span>
  </span>
</template>
