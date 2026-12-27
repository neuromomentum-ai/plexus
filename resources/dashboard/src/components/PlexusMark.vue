<script setup lang="ts">
import { LOGO_PATH, MARK_ROUTES } from '../mark'

/** `moving`: the mark of a read, which waits before it shows and runs a stroke along the logo. Still, it is the logo alone. */
defineProps<{ size: number; moving?: boolean }>()
</script>

<template>
  <svg aria-hidden="true" :width="size" :height="size" viewBox="0 0 22 22" class="plexus-mark" :class="{ 'plexus-wait': moving }">
    <path :d="LOGO_PATH" v-bind="moving ? { class: 'plexus-mark-whole' } : {}" />
    <template v-if="moving">
      <path v-for="route in MARK_ROUTES" :key="route" :d="route" pathLength="1" class="plexus-mark-run" />
    </template>
  </svg>
</template>
