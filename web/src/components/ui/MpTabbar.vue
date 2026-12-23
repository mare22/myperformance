<script setup lang="ts">
import { useRouter, type RouteLocationRaw } from 'vue-router'
import MpIcon from './MpIcon.vue'
import type { NavItem } from './types'

/**
 * theme: `.mp-tabbar` (shell.css) - phone navigation, five tabs, fixed bottom with safe-area
 * padding, hidden from 1024 px. Each tab draws both icon weights (regular at rest, bold when
 * `current`); a lime strip marks the current tab.
 */
defineProps<{
  label: string
  items: NavItem[]
}>()
const router = useRouter()

function go(event: MouseEvent, to: RouteLocationRaw): void {
  if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return
  event.preventDefault()
  void router.push(to)
}
</script>

<template>
  <nav class="mp-tabbar" :aria-label="label">
    <a
      v-for="item in items"
      :key="item.label"
      class="mp-tabbar__item"
      :href="router.resolve(item.to).href"
      :aria-current="item.current ? 'page' : undefined"
      @click="go($event, item.to)"
    >
      <MpIcon :name="`regular-${item.icon}`" class="mp-tabbar__icon" data-weight="regular" />
      <MpIcon :name="`bold-${item.icon}`" class="mp-tabbar__icon" data-weight="bold" />
      {{ item.label }}
    </a>
  </nav>
</template>
