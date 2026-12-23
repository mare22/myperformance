<script setup lang="ts">
import { computed } from 'vue'
import { pctShares } from '../../lib/format'

/**
 * theme: `.mp-zonebar` (sport.css) - five heart-rate zones, each segment printing its share. `zones`
 * are the shares 0-1 of Z1..Z5 (null = unknown, drawn as nothing); a segment under 5 % keeps its
 * colour and hides its text. `size="sm"` (8 px, no labels) for feed cards. The printed shares add
 * up to 100 (`pctShares`: largest remainder, "<1 %" for a sliver, never 100 % beside another zone).
 */
const props = defineProps<{
  zones: Array<number | null>
  size?: 'sm' | 'lg'
  /** accessible summary; default "Z1 1 %, Z2 47 %..." */
  label?: string
}>()
const segments = computed(() => {
  const text = pctShares(props.zones)
  return props.zones.map((share, i) => ({ zone: i + 1, share: share ?? 0, known: share !== null && share !== undefined, text: text[i] }))
})
const summary = computed(() => props.label ?? segments.value.filter((s) => s.known).map((s) => `Z${s.zone} ${s.text}`).join(', '))
</script>

<template>
  <div class="mp-zonebar" :data-size="size" role="img" :aria-label="summary">
    <template v-for="s in segments" :key="s.zone">
      <span
        v-if="s.known && s.share > 0"
        class="mp-zonebar__seg"
        :data-tone="`zone-${s.zone}`"
        :data-state="s.share < 0.05 ? 'tiny' : undefined"
        :style="{ '--mp-progress': s.share }"
      >
        <span v-if="size !== 'sm'" class="mp-zonebar__pct">{{ s.text }}</span>
      </span>
    </template>
  </div>
</template>
