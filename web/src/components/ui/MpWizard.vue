<script setup lang="ts">
import { nextTick, onMounted, ref, watch } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import MpLogo from './MpLogo.vue'

/**
 * theme: `.mp-wizard` (wizard.css) - a run of steps on its own screen, outside the app's shell.
 * A step: the head (`backTo`, `count` "Korak 2 od 6", `total` segments of which `done` are
 * filled), the `title` (slot `title-end`: its "i"), the fields (default slot) and the foot (slot
 * `foot`: the primary button, then the quiet one). From 1024 px the head gives way to a rail
 * that lists `steps` (each a link; the open one is marked) with `stepsLabel` above them and slot
 * `rail-foot` at its bottom. `variant="cover"` is the screen before the first step and after
 * the last: the brand in a row (slot `brand-end`), above the title an `eyebrow` or the `check`
 * of a finished run, no head, no rail.
 * `locked`: something of the step is under way, so its links (the way back and the rail's steps)
 * are off until it ends; the buttons in the slots are the caller's to turn off.
 * The title takes the focus whenever `focusKey` changes, so a step that opens is announced.
 */
const props = defineProps<{
  variant?: 'cover'
  title: string
  eyebrow?: string
  check?: boolean
  count?: string
  total?: number
  done?: number
  steps?: Array<{ key: string; label: string; to: RouteLocationRaw }>
  stepsLabel?: string
  backTo?: RouteLocationRaw
  backLabel?: string
  focusKey?: string
  locked?: boolean
}>()

const heading = ref<HTMLElement | null>(null)

/** before the link's own handler, which follows no click that was prevented */
function hold(event: MouseEvent): void {
  if (props.locked) event.preventDefault()
}

function focusTitle(): void {
  void nextTick(() => heading.value?.focus({ preventScroll: true }))
}
onMounted(focusTitle)
watch(() => props.focusKey, focusTitle)
</script>

<template>
  <main class="mp-wizard" :data-variant="variant">
    <div class="mp-wizard__frame">
      <aside v-if="variant !== 'cover' && steps?.length" class="mp-wizard__rail">
        <MpLogo size="md" />
        <nav class="mp-wizard__nav" :aria-label="stepsLabel" @click.capture="hold">
          <span v-if="stepsLabel" class="mp-eyebrow" data-tone="accent">{{ stepsLabel }}</span>
          <ol class="mp-wizard__steps">
            <li v-for="(step, index) in steps" :key="step.key">
              <RouterLink class="mp-wizard__step" :to="step.to" :aria-disabled="locked ? 'true' : undefined" aria-current-value="step"><span class="mp-wizard__step-num">{{ index + 1 }}</span>{{ step.label }}</RouterLink>
            </li>
          </ol>
        </nav>
        <div v-if="$slots['rail-foot']" class="mp-wizard__rail-foot"><slot name="rail-foot" /></div>
      </aside>
      <div class="mp-wizard__main">
        <div v-if="variant === 'cover'" class="mp-wizard__brand"><MpLogo size="md" /><slot name="brand-end" /></div>
        <header v-else class="mp-wizard__head" @click.capture="hold">
          <RouterLink v-if="backTo" class="mp-wizard__back" :to="backTo" :aria-label="backLabel" :aria-disabled="locked ? 'true' : undefined"><MpIcon name="regular-caret-left" /></RouterLink>
          <span v-if="count" class="mp-wizard__count">{{ count }}</span>
          <span v-if="total" class="mp-wizard__progress" aria-hidden="true"><i v-for="n in total" :key="n" :data-state="n <= (done ?? 0) ? 'done' : undefined" /></span>
        </header>
        <div class="mp-wizard__body">
          <div v-if="check || eyebrow" class="mp-wizard__intro">
            <span v-if="check" class="mp-wizard__check"><MpIcon name="bold-check" /></span>
            <span v-if="eyebrow" class="mp-eyebrow" data-tone="accent">{{ eyebrow }}</span>
          </div>
          <div class="mp-wizard__heading">
            <h1 ref="heading" class="mp-wizard__title" tabindex="-1">{{ title }}</h1>
            <slot name="title-end" />
          </div>
          <slot />
        </div>
        <footer v-if="$slots.foot" class="mp-wizard__foot"><slot name="foot" /></footer>
      </div>
    </div>
  </main>
</template>
