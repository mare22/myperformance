<script setup lang="ts">
import { useRouter, type RouteLocationRaw } from 'vue-router'
import MpAvatar from './MpAvatar.vue'
import MpIcon from './MpIcon.vue'
import type { NavItem, NavLink } from './types'

/**
 * theme: `.mp-sidebar` (shell.css) - desktop navigation (264 px, from 1024 px): the logo (slot
 * `logo`), the main destinations (both icon weights, like the tab bar), a group of secondary links
 * under `groupLabel`, and the profile in the footer. The current item gets the lime bar.
 */
defineProps<{
  label: string
  items: NavItem[]
  groupLabel?: string
  links?: NavLink[]
  profile?: { to: RouteLocationRaw; name: string; sub?: string; initials: string; label: string; current?: boolean }
}>()
const router = useRouter()

function go(event: MouseEvent, to: RouteLocationRaw): void {
  if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return
  event.preventDefault()
  void router.push(to)
}
</script>

<template>
  <aside class="mp-sidebar">
    <div class="mp-sidebar__logo"><slot name="logo" /></div>
    <nav class="mp-sidebar__nav" :aria-label="label">
      <a
        v-for="item in items"
        :key="item.label"
        class="mp-sidebar__item"
        :href="router.resolve(item.to).href"
        :aria-current="item.current ? 'page' : undefined"
        @click="go($event, item.to)"
      >
        <MpIcon :name="`regular-${item.icon}`" class="mp-tabbar__icon" data-weight="regular" />
        <MpIcon :name="`bold-${item.icon}`" class="mp-tabbar__icon" data-weight="bold" />
        <span class="mp-sidebar__label">{{ item.label }}</span>
        <span v-if="item.kbd" class="mp-sidebar__kbd">{{ item.kbd }}</span>
      </a>
      <template v-if="links?.length">
        <span v-if="groupLabel" class="mp-sidebar__group mp-eyebrow">{{ groupLabel }}</span>
        <a
          v-for="link in links"
          :key="link.label"
          class="mp-sidebar__item"
          :href="router.resolve(link.to).href"
          :aria-current="link.current ? 'page' : undefined"
          @click="go($event, link.to)"
        >
          <MpIcon :name="link.icon" />
          <span class="mp-sidebar__label">{{ link.label }}</span>
        </a>
      </template>
    </nav>
    <span class="mp-sidebar__spacer" />
    <div v-if="profile" class="mp-sidebar__footer">
      <a
        class="mp-sidebar__profile"
        :href="router.resolve(profile.to).href"
        :aria-label="profile.label"
        :aria-current="profile.current ? 'page' : undefined"
        @click="go($event, profile.to)"
      >
        <MpAvatar size="md" tone="accent" :initials="profile.initials" />
        <span class="mp-sidebar__profile-text">
          <span class="mp-sidebar__profile-name">{{ profile.name }}</span>
          <span v-if="profile.sub" class="mp-sidebar__profile-sub">{{ profile.sub }}</span>
        </span>
        <MpIcon name="regular-gear" />
      </a>
    </div>
  </aside>
</template>
