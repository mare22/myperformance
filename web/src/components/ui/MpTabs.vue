<script setup lang="ts" generic="T extends string | number">
import { useRouter, type RouteLocationRaw } from 'vue-router'
import { bool, flag, type Tone } from './types'

/**
 * theme: `.mp-tabs` (chips.css) - the sections of a screen (underline, scrolls) or views inside a
 * card (`variant="pill"`); `size="sm"` is the compact underline row for a narrow column. An item
 * with `to` is a routed tab (`<a role="tab">`); v-model (or the route) says which one is selected.
 */
defineProps<{
  label: string
  items: Array<{ value: T; label: string; count?: number; to?: RouteLocationRaw; disabled?: boolean }>
  variant?: 'pill'
  size?: 'sm'
  block?: boolean
  tone?: Tone
}>()
const model = defineModel<T>()
const router = useRouter()

function go(event: MouseEvent, to: RouteLocationRaw): void {
  if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return
  event.preventDefault()
  void router.push(to)
}
</script>

<template>
  <div class="mp-tabs" role="tablist" :aria-label="label" :data-variant="variant" :data-size="size" :data-block="flag(block)" :data-tone="tone">
    <template v-for="item in items" :key="item.value">
      <a
        v-if="item.to"
        class="mp-tabs__tab"
        role="tab"
        :href="router.resolve(item.to).href"
        :aria-selected="bool(item.value === model)"
        :aria-disabled="item.disabled ? 'true' : undefined"
        @click="go($event, item.to)"
      >
        {{ item.label }}<span v-if="item.count" class="mp-count" data-variant="soft">{{ item.count }}</span>
      </a>
      <button
        v-else
        class="mp-tabs__tab"
        type="button"
        role="tab"
        :aria-selected="bool(item.value === model)"
        :disabled="item.disabled"
        @click="model = item.value"
      >
        {{ item.label }}<span v-if="item.count" class="mp-count" data-variant="soft">{{ item.count }}</span>
      </button>
    </template>
  </div>
</template>
