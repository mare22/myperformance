<script setup lang="ts">
import MpRing from './MpRing.vue'
import { bool } from './types'
import type { MuscleRing, Tone } from './types'

/**
 * theme: `.mp-muscles` (strength.css) - a row of muscle rings with a name under each (the muscles
 * pinned to the page). Each item: `value` 0-1 is the arc (how hard the muscle worked; null = never
 * trained, a dash), `display` the days since, already formatted, with the row's `unit` ("d"),
 * `fade` how old that is, `label` the whole reading for assistive technology ("Kvadriceps, pre 2
 * dana, 8 teških serija"). A cell is a button: a tap emits `select` with its key, and the cell
 * whose key is `selected` is drawn raised (aria-pressed). `label` names the group.
 */
withDefaults(
  defineProps<{
    items: ReadonlyArray<MuscleRing>
    label: string
    unit?: string
    selected?: string | null
    tone?: Tone
  }>(),
  { tone: 'strength' },
)
const emit = defineEmits<{ select: [key: string] }>()
</script>

<template>
  <div class="mp-muscles" :data-tone="tone" role="group" :aria-label="label">
    <button v-for="item in items" :key="item.key" type="button" class="mp-muscles__item" :aria-pressed="bool(item.key === selected)" :aria-label="item.label" @click="emit('select', item.key)">
      <MpRing variant="muscle" decorative :value="item.value" :display="item.display" :unit="unit" :fade="item.fade" :label="item.label" />
      <span class="mp-muscles__label">{{ item.name }}</span>
    </button>
  </div>
</template>
