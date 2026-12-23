<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import MpDelta from './MpDelta.vue'
import MpIconTile from './MpIconTile.vue'
import MpInfo from './MpInfo.vue'
import { isMissing } from '../../lib/format'
import type { IconName } from './icons'
import type { DeltaProps, Tone } from './types'
import { useRouter } from 'vue-router'

/**
 * theme: `.mp-readiness` (sport.css) - the Danas hero: a tone card with the big number (slot
 * `number`: an MpBignum), readiness put into words (slot `words`, the key phrase in <strong>), and
 * three doorway tiles (sleep, HRV, resting HR). `base` is printed once above the tiles; then their
 * pills hide their own baseline.
 */
defineProps<{
  title: string
  window?: string
  info?: string
  tone?: Tone
  icon?: IconName
  base?: string
  tiles: Array<{ key: string; label: string; value: string | null; unit?: string; icon: IconName; tone?: Tone; delta?: DeltaProps; to?: RouteLocationRaw }>
}>()
const emit = defineEmits<{ info: [] }>()
const router = useRouter()
</script>

<template>
  <section class="mp-readiness mp-card" data-variant="tone" :data-tone="tone ?? 'form'">
    <header class="mp-card__header">
      <MpIconTile :icon="icon ?? 'duotone-battery-charging'" size="sm" />
      <h3 class="mp-card__title">{{ title }}</h3>
      <span v-if="window" class="mp-card__window">{{ window }}</span>
      <MpInfo v-if="info" :label="info" @click="emit('info')" />
    </header>
    <slot name="number" />
    <p v-if="$slots.words" class="mp-readiness__words"><slot name="words" /></p>
    <div class="mp-readiness__tiles">
      <span v-if="base" class="mp-readiness__base">{{ base }}</span>
      <component
        :is="tile.to ? 'a' : 'div'"
        v-for="tile in tiles"
        :key="tile.key"
        class="mp-readiness__tile"
        :data-tone="tile.tone ?? 'recovery'"
        :href="tile.to ? router.resolve(tile.to).href : undefined"
        @click="tile.to && ($event.preventDefault(), router.push(tile.to))"
      >
        <MpIconTile :icon="tile.icon" size="sm" />
        <span class="mp-readiness__label">{{ tile.label }}</span>
        <span class="mp-readiness__value mp-num"><span v-if="isMissing(tile.value)" class="mp-dash">—</span><template v-else>{{ tile.value }}<span v-if="tile.unit" class="mp-num__unit">{{ tile.unit }}</span></template></span>
        <MpDelta v-if="tile.delta && !isMissing(tile.value)" v-bind="tile.delta" size="sm" :base-parent="!!base" />
      </component>
    </div>
  </section>
</template>
