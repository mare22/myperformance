<script setup lang="ts">
import MpRing from './MpRing.vue'
import type { Tone } from './types'

/**
 * theme: `.mp-energy` (sport.css) - the kcal equation of the day (goal − food + training = left),
 * MyFitnessPal's model, with the ring of what is left. Terms are already formatted with their sign
 * ("− 1,486"); `note` says where the goal comes from. `ring.floor`: food is a floor (a meal waits);
 * `ring.plan` 0-1: the meal plan's hairline on the ring (the Meal plan screen).
 */
defineProps<{
  ring: { value: number | null; display: string; sub: string; label: string; over?: boolean; floor?: boolean; plan?: number | null }
  terms: Array<{ value: string; label: string; tone?: Tone }>
  note?: string
  /** the ring: md (84 px, phone) or lg (120 px, a wide card) */
  ringSize?: 'md' | 'lg'
}>()
</script>

<template>
  <div class="mp-energy">
    <MpRing :size="ringSize ?? 'md'" tone="kcal" :value="ring.value" :display="ring.display" :sub="ring.sub" :label="ring.label" :over="ring.over" :floor="ring.floor" :plan="ring.plan" />
    <div class="mp-energy__eq">
      <span v-for="term in terms" :key="term.label" class="mp-energy__term" :data-tone="term.tone">
        <span class="mp-energy__term-value mp-num">{{ term.value }}</span><span class="mp-energy__term-label">{{ term.label }}</span>
      </span>
    </div>
    <span v-if="note" class="mp-energy__note">{{ note }}</span>
  </div>
</template>
