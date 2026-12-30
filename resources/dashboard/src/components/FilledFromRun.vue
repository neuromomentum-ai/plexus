<script setup lang="ts">
import InfoNote from './InfoNote.vue'
import LineParts from './LineParts.vue'
import { FROM_RUN, noteLead, type RunFill } from '../cases/fromRun'

/** The note of a form filled from a run: which run, and the steps it went on from. `first`: in the set's form. */
defineProps<{ from: RunFill; first?: boolean }>()
</script>

<template>
  <InfoNote>
    {{ noteLead(from, first === true) }}
    <span v-for="node in from.handled" :key="node" class="block"><LineParts :parts="FROM_RUN.wentOn(node)" /></span>
    <span v-for="(line, at) in from.skipped" :key="at" class="block"><LineParts :parts="line" /></span>
  </InfoNote>
</template>
