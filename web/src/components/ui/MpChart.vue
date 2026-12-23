<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { loadCharts, type ChartOptions, type ChartPreset, type MpCharts } from '../../lib/charts'

/**
 * theme: `.mp-chart` frame + the ECharts presets of theme/src/charts. The one chart
 * wrapper: it loads ECharts lazily (lib/charts.ts), waits for the fonts, draws `preset` with `data`
 * and `opts`, redraws when they change, resizes with its container (the preset's ResizeObserver) and
 * disposes on unmount. `data` undefined = loading (shimmer at the real height); `empty` (or data the
 * preset finds empty) = the em-dash with words - never a zero line. Slot `head` holds an
 * MpChartAverages row, slot default an MpRange under the chart. Numbers in `opts.averages` are
 * already formatted; chart values stay numbers (never formatted text). `group`: charts with the
 * same group share one axis pointer (an activity's heart rate, pace and altitude on one km axis);
 * `axis` emits the x under the pointer (km or s), null when it leaves.
 */
const props = defineProps<{
  preset: ChartPreset
  data?: unknown
  opts?: ChartOptions
  /** canvas height: xs 72 · sm 120 · md 200 · lg 300 · xl 400 */
  h?: 'xs' | 'sm' | 'md' | 'lg' | 'xl'
  /** draw the empty state with these words instead of the chart */
  empty?: string
  /** what the chart shows, for screen readers */
  label?: string
  /** one axis pointer across every chart of this group */
  group?: string
}>()
const emit = defineEmits<{ axis: [x: number | null] }>()
const { locale, t } = useI18n()
const frame = ref<HTMLElement | null>(null)
const charts = shallowRef<MpCharts | null>(null)
let disposed = false

function draw(): void {
  const el = frame.value
  const mp = charts.value
  if (!el || !mp) return
  if (props.empty !== undefined) {
    mp.loading(el, false)
    mp.empty(el, props.empty)
    return
  }
  if (props.data === undefined) {
    mp.loading(el, true)
    return
  }
  mp.loading(el, false)
  mp.draw(props.preset, el, props.data, {
    empty: t('ui.noData'),
    ...props.opts,
    group: props.group,
    onAxis: (x: number | null) => emit('axis', x),
  })
}

onMounted(async () => {
  if (frame.value && props.data === undefined && props.empty === undefined) frame.value.dataset.state = 'loading'
  const mp = await loadCharts()
  if (disposed) return
  charts.value = mp
  draw()
})
watch(() => [props.preset, props.data, props.opts, props.empty, props.group, locale.value], draw, { deep: true })
onBeforeUnmount(() => {
  disposed = true
  if (frame.value && charts.value) charts.value.dispose(frame.value)
})
</script>

<template>
  <div ref="frame" class="mp-chart" :data-h="h" role="figure" :aria-label="label">
    <div v-if="$slots.head" class="mp-chart__head"><slot name="head" /></div>
    <div class="mp-chart__canvas" />
    <slot />
  </div>
</template>
