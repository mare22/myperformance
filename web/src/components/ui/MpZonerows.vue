<script setup lang="ts">
import { computed } from 'vue'
import { isMissing, pctShares } from '../../lib/format'

/**
 * theme: `.mp-zonerows` / `.mp-zonerow` (sport.css) - the stacked detail view: name, bar, time,
 * share. The printed shares add up to 100 (`pctShares`: largest remainder, "<1 %" for a sliver).
 */
const props = defineProps<{
  rows: Array<{ zone: 1 | 2 | 3 | 4 | 5; name?: string; share: number | null; time: string | null }>
}>()
const shares = computed(() => pctShares(props.rows.map((r) => r.share)))
</script>

<template>
  <div class="mp-zonerows">
    <div v-for="(row, i) in rows" :key="row.zone" class="mp-zonerow" :data-tone="`zone-${row.zone}`" :style="{ '--mp-progress': row.share ?? 0 }">
      <span class="mp-zonerow__name">{{ row.name ?? `Z${row.zone}` }}</span>
      <span class="mp-zonerow__bar" />
      <span class="mp-zonerow__time"><span v-if="isMissing(row.time)" class="mp-dash">—</span><template v-else>{{ row.time }}</template></span>
      <span class="mp-zonerow__pct"><span v-if="row.share === null" class="mp-dash">—</span><template v-else>{{ shares[i] }}</template></span>
    </div>
  </div>
</template>
