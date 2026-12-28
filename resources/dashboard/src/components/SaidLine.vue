<script setup lang="ts">
import ReadingMark from './ReadingMark.vue'

/** The status line of a page or of an open question: `said`, what was done last, or in its place `reading`, while the page reads again. */
defineProps<{ said: string | null; reading?: string | null }>()
</script>

<template>
  <!-- A live region exists before its text does; while it is empty it leaves the flow and takes no gap of the page. -->
  <p role="status" :class="reading || said ? 'm-0 text-muted [overflow-wrap:anywhere]' : 'sr-only'"><ReadingMark v-if="reading">{{ reading }}</ReadingMark><template v-else>{{ said }}</template></p>
</template>
