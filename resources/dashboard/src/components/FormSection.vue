<script setup lang="ts">
import { headingClass, sectionClass } from '../style'

/** A section of a form or page under its heading; the lead (the words of a muted paragraph, and the lead slot after it) sits under the heading with it. */
defineProps<{ id: string; heading: string; lead?: string; focusable?: boolean; describedBy?: string }>()
</script>

<template>
  <section :aria-labelledby="id" :class="sectionClass">
    <div v-if="lead !== undefined || $slots.lead" class="flex flex-col gap-1">
      <h2 :id="id" :tabindex="focusable ? -1 : undefined" :aria-describedby="describedBy" :class="headingClass">{{ heading }}</h2>
      <p v-if="lead !== undefined" class="m-0 max-w-[80ch] text-muted">{{ lead }}</p>
      <slot name="lead" />
    </div>
    <h2 v-else :id="id" :tabindex="focusable ? -1 : undefined" :aria-describedby="describedBy" :class="headingClass">{{ heading }}</h2>
    <slot />
  </section>
</template>
