<script setup lang="ts">
/**
 * theme: `.mp-shell` (shell.css) - the app frame: sidebar (from 1024 px) + main column + phone tab
 * bar. `--page-max` is applied once, on the main column; no screen sets its own width. Slots:
 * `sidebar`, default (top bar + page), `tabbar`, `overlay` (FAB, toasts - inside the shell so the
 * page keeps its last row clear).
 */
</script>

<template>
  <div class="mp-shell">
    <slot name="sidebar" />
    <div class="mp-shell__main"><slot /></div>
    <slot name="tabbar" />
    <slot name="overlay" />
  </div>
</template>
