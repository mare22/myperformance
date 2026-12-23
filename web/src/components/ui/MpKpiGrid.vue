<script setup lang="ts">
/** theme: `.mp-kpi-grid` (kpi.css) - KPI tiles in 2/3/4 fixed columns (4 -> 2 under 480 px) or auto-fit. */
defineProps<{ cols?: 2 | 3 | 4 }>()
</script>

<template>
  <div class="mp-kpi-grid" :data-cols="cols"><slot /></div>
</template>
