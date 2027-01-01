<script setup lang="ts">
import { panelClass, panelHeadClass } from '../style'

/** A panel of the library's pages: its heading and maybe a lead over a rule, and under it what the caller puts there. */
defineProps<{ id: string; heading: string; lead?: string }>()
</script>

<template>
  <section :aria-labelledby="id" :class="panelClass">
    <div :class="panelHeadClass">
      <h2 :id="id" class="m-0 text-base font-bold leading-6">{{ heading }}</h2>
      <p v-if="lead !== undefined" class="m-0 text-muted">{{ lead }}</p>
    </div>
    <slot />
  </section>
</template>
