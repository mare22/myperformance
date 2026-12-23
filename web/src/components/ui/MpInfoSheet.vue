<script setup lang="ts">
import MpIconTile from './MpIconTile.vue'
import type { IconName } from './icons'
import type { Tone } from './types'

/**
 * theme: `.mp-info-sheet` (cards.css) - the content of the "i" explanation, inside
 * `MpSheet variant="info"`: the term, its definition, how it is computed (slot `how`), the bands the
 * API sent (`bands`), its limits (`caveats`) and the evidence line (`source`). Bands and thresholds
 * come from the API, never from the screen.
 */
defineProps<{
  term: string
  def?: string
  icon?: IconName
  tone?: Tone
  howLabel?: string
  bandsLabel?: string
  bands?: Array<{ label: string; value: string; tone?: Tone }>
  caveatsLabel?: string
  caveats?: string[]
  source?: string
}>()
</script>

<template>
  <div class="mp-info-sheet">
    <div class="mp-info-sheet__head">
      <MpIconTile v-if="icon" :icon="icon" :tone="tone" size="md" />
      <h3 class="mp-info-sheet__term">{{ term }}</h3>
    </div>
    <p v-if="def || $slots.default" class="mp-info-sheet__def"><slot>{{ def }}</slot></p>
    <div v-if="$slots.how" class="mp-info-sheet__block">
      <span v-if="howLabel" class="mp-info-sheet__label">{{ howLabel }}</span>
      <div class="mp-info-sheet__how"><slot name="how" /></div>
    </div>
    <div v-if="$slots.formula" class="mp-info-sheet__formula"><slot name="formula" /></div>
    <div v-if="bands?.length" class="mp-info-sheet__block">
      <span v-if="bandsLabel" class="mp-info-sheet__label">{{ bandsLabel }}</span>
      <div class="mp-info-sheet__bands">
        <span v-for="band in bands" :key="band.label" class="mp-info-sheet__band" :data-tone="band.tone"><span>{{ band.label }}</span><span class="mp-num">{{ band.value }}</span></span>
      </div>
    </div>
    <div v-if="caveats?.length" class="mp-info-sheet__block">
      <span v-if="caveatsLabel" class="mp-info-sheet__label">{{ caveatsLabel }}</span>
      <ul class="mp-info-sheet__caveats"><li v-for="c in caveats" :key="c">{{ c }}</li></ul>
    </div>
    <span v-if="source" class="mp-info-sheet__source">{{ source }}</span>
  </div>
</template>
