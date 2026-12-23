<script setup lang="ts">
import { computed } from 'vue'
import { bool, type Tone } from './types'
import MpButton from './MpButton.vue'
import MpIcon from './MpIcon.vue'

/**
 * theme: `.mp-planweeks` (chat.css) - a whole plan on one table: a row a week (number in its kind's
 * tone, title, dates, what it adds up to) with its seven days as columns, a chip a session in its
 * sport's tone, the key ones filled. Where the table is narrow the days go under the week's name.
 * Nothing has to be opened to read the plan; a week pressed shows its sessions in words under it
 * (v-model:open, the keys of the open weeks), and `all` / `none` name the button that opens or
 * closes every one. A day is `out` (not in the plan) or has no chips (a rest day).
 */
const props = defineProps<{
  /** the weekdays' short names, in the athlete's order */
  days: string[]
  weeks: Array<{
    key: number
    title: string
    sub: string
    /** a short word on what changed */
    mark?: string
    tone?: Tone
    /** formatted, or null: a dash; `note` is a second figure under it */
    sum: string | null
    note?: string
    /** what a screen reader says for the row */
    label: string
    days: Array<{ key: string; out?: boolean; chips: Array<{ key: string; text: string; tone?: Tone; strong?: boolean }> }>
    purpose?: string
    rows: Array<{ key: string; day: string; name: string; detail?: string; dose: string | null; tone?: Tone }>
  }>
  legend: Array<{ key: string; label: string; tone?: Tone; strong?: boolean }>
  /** the last column's name */
  total: string
  all: string
  none: string
}>()
const open = defineModel<number[]>('open', { default: () => [] })
const every = computed(() => props.weeks.every((w) => open.value.includes(w.key)))
function toggle(key: number): void {
  open.value = open.value.includes(key) ? open.value.filter((k) => k !== key) : [...open.value, key]
}
</script>

<template>
  <div class="mp-planweeks">
    <div class="mp-planweeks__top">
      <span class="mp-planweeks__legend"><span v-for="item in legend" :key="item.key" :data-tone="item.tone" :data-strong="item.strong ? '' : undefined">{{ item.label }}</span></span>
      <MpButton variant="ghost" size="sm" @click="open = every ? [] : weeks.map((w) => w.key)">{{ every ? none : all }}</MpButton>
    </div>
    <div class="mp-planweeks__head" aria-hidden="true"><span class="mp-planweeks__days"><span v-for="day in days" :key="day">{{ day }}</span></span><span class="mp-planweeks__total">{{ total }}</span></div>
    <section v-for="week in weeks" :key="week.key" class="mp-planweek" :data-tone="week.tone" :data-changed="week.mark ? '' : undefined">
      <button class="mp-planweek__row" type="button" :aria-expanded="bool(open.includes(week.key))" :aria-label="week.label" @click="toggle(week.key)">
        <span class="mp-planweek__n">{{ week.key }}</span>
        <span class="mp-planweek__name">
          <span class="mp-planweek__title">{{ week.title }}</span>
          <span class="mp-planweek__sub">{{ week.sub }}</span>
          <span v-if="week.mark" class="mp-planweek__mark">{{ week.mark }}</span>
        </span>
        <span class="mp-planweeks__days">
          <span v-for="day in week.days" :key="day.key" class="mp-planweek__day" :data-state="day.out ? 'out' : day.chips.length ? undefined : 'rest'">
            <span v-for="chip in day.chips" :key="chip.key" class="mp-planweek__chip" :data-tone="chip.tone" :data-strong="chip.strong ? '' : undefined">{{ chip.text }}</span>
          </span>
        </span>
        <span class="mp-planweek__sum">{{ week.sum ?? '—' }}<small v-if="week.note">{{ week.note }}</small></span>
        <MpIcon name="regular-caret-right" />
      </button>
      <div v-if="open.includes(week.key)" class="mp-planweek__body">
        <p v-if="week.purpose" class="mp-planweek__purpose">{{ week.purpose }}</p>
        <div v-for="row in week.rows" :key="row.key" class="mp-planweek__session" :data-tone="row.tone">
          <span class="mp-planweek__when">{{ row.day }}</span>
          <span>
            <span class="mp-planweek__what">{{ row.name }}</span>
            <span v-if="row.detail" class="mp-planweek__detail">{{ row.detail }}</span>
          </span>
          <span class="mp-planweek__dose">{{ row.dose ?? '—' }}</span>
        </div>
      </div>
    </section>
  </div>
</template>
