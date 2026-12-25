<script setup lang="ts">
import MpIcon from './MpIcon.vue'

/**
 * theme: `.mp-exercise-add` (exercise.css) - "Add exercise" (the slot) as the last item of the list of
 * MpExercise cards while the session is edited on a wide screen, on their edges. On the phone the
 * button is in the bar at the foot of the editor (MpActionbar `variant="pair"`).
 */
</script>

<template>
  <button type="button" class="mp-exercise-add"><MpIcon name="bold-plus" /><slot /></button>
</template>
