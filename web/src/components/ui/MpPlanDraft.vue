<script setup lang="ts">
import { useId } from 'vue'
import MpStatus from './MpStatus.vue'
import type { Tone } from './types'

/**
 * theme: `.mp-plandraft` (chat.css) - a whole plan the coach drafted, printed in its answer: what it
 * is, `lead`, `facts` (its figures at a glance), the season as a bar a week in its kind's tone
 * (`season`; a value null is a week that gives no figure, an empty bar), slot `weeks` (MpPlanWeeks),
 * `notes`, then the foot: slot `result` (what became of it, or why not) and slot `actions`. In the
 * chat the foot stays in sight above the composer while the plan is read. `fold`: one quiet line (rejected, replaced).
 */
defineProps<{
  state: 'pending' | 'busy' | 'accepted' | 'rejected' | 'superseded'
  eyebrow: string
  title: string
  sub?: string
  status?: { label: string; tone?: Exclude<Tone, 'danger' | 'worse'> }
  lead?: { label: string; text: string }
  facts?: Array<{ key: string; label: string; value: string; sub?: string }>
  season?: { label: string; aria: string; bars: Array<{ key: string; value: number | null; tone?: Tone }>; legend: Array<{ key: string; label: string; tone?: Tone }> }
  notes?: Array<{ label: string; text: string }>
  fold?: boolean
}>()
const titleId = `draft-${useId()}`
</script>

<template>
  <section class="mp-plandraft" :data-state="state" :data-fold="fold ? '' : undefined" :aria-labelledby="titleId">
    <header class="mp-plandraft__head">
      <span class="mp-plandraft__eyebrow">{{ eyebrow }}</span>
      <MpStatus v-if="status" :tone="status.tone" size="sm">{{ status.label }}</MpStatus>
    </header>
    <div>
      <h4 :id="titleId" class="mp-plandraft__title">{{ title }}</h4>
      <p v-if="sub" class="mp-plandraft__sub">{{ sub }}</p>
    </div>
    <template v-if="!fold">
      <p v-if="lead" class="mp-plandraft__text"><b>{{ lead.label }}</b> {{ lead.text }}</p>
      <dl v-if="facts?.length" class="mp-plandraft__facts">
        <div v-for="f in facts" :key="f.key"><dt>{{ f.label }}</dt><dd>{{ f.value }}<small v-if="f.sub">{{ f.sub }}</small></dd></div>
      </dl>
      <div v-if="season">
        <div class="mp-plandraft__season-head">{{ season.label }}</div>
        <div class="mp-splitbars" data-size="sm" role="img" :aria-label="season.aria">
          <span v-for="bar in season.bars" :key="bar.key" class="mp-splitbars__bar" :data-tone="bar.tone" :data-state="bar.value === null ? 'empty' : undefined" :style="{ '--mp-progress': bar.value ?? 0.06 }"><span class="mp-splitbars__track"><span class="mp-splitbars__fill" /></span></span>
        </div>
        <div v-if="season.legend.length" class="mp-plandraft__legend"><span v-for="item in season.legend" :key="item.key" :data-tone="item.tone">{{ item.label }}</span></div>
      </div>
      <slot name="weeks" />
      <p v-for="n in notes ?? []" :key="n.label" class="mp-plandraft__text"><b>{{ n.label }}</b> {{ n.text }}</p>
      <div v-if="$slots.actions || $slots.result" class="mp-plandraft__foot">
        <div v-if="$slots.result" class="mp-plandraft__result" role="status"><slot name="result" /></div>
        <div v-if="$slots.actions" class="mp-plandraft__actions"><slot name="actions" /></div>
      </div>
    </template>
  </section>
</template>
