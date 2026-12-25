<script setup lang="ts">
import { computed } from 'vue'
import { muscleArt, type MuscleName } from './muscleArt'

/**
 * theme: `.mp-muscleart` (exercise.css) - the picture of an exercise: the body cropped to a square
 * with the `muscle` it works lit (the catalogue's name; null = the body with nothing lit). 72 px with
 * square corners, as the head of an exercise card takes it; `size="sm"` is a rounded 44 px tile for
 * a row of a list (MpRow's slot `leading`). Decoration: the name beside it says the exercise.
 */
const props = defineProps<{ muscle: MuscleName | null | undefined; size?: 'sm' }>()
const art = computed(() => muscleArt(props.muscle))
</script>

<template>
  <span class="mp-muscleart" :data-size="size" aria-hidden="true">
    <svg :viewBox="art.box" preserveAspectRatio="xMidYMid slice">
      <path class="mp-muscleart__body" :d="art.body" />
      <path v-if="art.hair" class="mp-muscleart__hair" :d="art.hair" />
      <path v-if="art.lit" class="mp-muscleart__lit" :d="art.lit" />
    </svg>
  </span>
</template>
