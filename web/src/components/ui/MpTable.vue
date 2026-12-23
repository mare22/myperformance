<script setup lang="ts" generic="R extends Record<string, unknown>">
import { isMissing } from '../../lib/format'
import MpIcon from './MpIcon.vue'
import { flag, type TableColumn, type TableSort } from './types'

/**
 * theme: `.mp-table` (lists.css) - a data table. `collapse` turns it into cards under 768 px (each
 * cell carries its label, the `title` column heads the card); up to four columns can stay a table on
 * phone. Sorting happens on the server: v-model:sort says which header is sorted, a click emits the
 * new sort. Cells: `cell-<key>` slots for custom content, otherwise `format(row)`; null = the dash.
 * `rowState(row)` marks `selected | dim | today`; `foot` is the summary row (same columns).
 */
defineProps<{
  columns: TableColumn<R>[]
  rows: R[]
  rowKey: (row: R) => string | number
  caption?: string
  collapse?: boolean
  density?: 'compact'
  rowState?: (row: R) => 'selected' | 'dim' | 'today' | undefined
  foot?: Partial<Record<string, string | null>>
}>()
const sort = defineModel<TableSort | null>('sort', { default: null })

function cell(row: R, column: TableColumn<R>): string | null {
  if (column.format) return column.format(row)
  const value = row[column.key]
  return value === null || value === undefined ? null : String(value)
}
function toggleSort(key: string): void {
  sort.value = { key, dir: sort.value?.key === key && sort.value.dir === 'descending' ? 'ascending' : 'descending' }
}
</script>

<template>
  <div class="mp-table" :data-collapse="flag(collapse)" :data-density="density">
    <table>
      <caption v-if="caption">{{ caption }}</caption>
      <thead>
        <tr>
          <th
            v-for="column in columns"
            :key="column.key"
            :data-num="column.num ? '' : undefined"
            :aria-sort="sort?.key === column.key ? sort.dir : undefined"
            scope="col"
          >
            <button v-if="column.sortable" class="mp-table__sort" type="button" @click="toggleSort(column.key)">{{ column.label }}<MpIcon name="bold-caret-down" /></button>
            <template v-else>{{ column.label }}</template>
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="rowKey(row)" :data-state="rowState?.(row) === 'selected' ? undefined : rowState?.(row)" :aria-selected="rowState?.(row) === 'selected' ? 'true' : undefined">
          <td
            v-for="column in columns"
            :key="column.key"
            :data-num="column.num ? '' : undefined"
            :data-role="column.title ? 'title' : undefined"
            :data-label="column.title ? undefined : column.label"
            :data-tone="column.tone?.(row)"
            :data-variant="column.variant"
          >
            <slot :name="`cell-${column.key}`" :row="row">
              <span v-if="isMissing(cell(row, column))" class="mp-dash">—</span>
              <template v-else>{{ cell(row, column) }}<span v-if="column.unit" class="mp-num__unit">{{ column.unit }}</span></template>
              <span v-if="column.sub?.(row)" class="mp-table__sub">{{ column.sub(row) }}</span>
              <span v-if="column.bar?.(row)" class="mp-table__bar" :data-tone="column.bar(row)?.tone" :style="{ '--mp-progress': column.bar(row)?.value }" />
            </slot>
          </td>
        </tr>
      </tbody>
      <tfoot v-if="foot">
        <tr>
          <td v-for="column in columns" :key="column.key" :data-num="column.num ? '' : undefined" :data-variant="column.variant">
            <span v-if="foot[column.key] === null" class="mp-dash">—</span>
            <template v-else>{{ foot[column.key] ?? '' }}</template>
          </td>
        </tr>
      </tfoot>
    </table>
  </div>
</template>
