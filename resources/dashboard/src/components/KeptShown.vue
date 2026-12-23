<script setup lang="ts">
import JsonBlock from './JsonBlock.vue'
import { KEPT } from '../drafts/offer'
import { helpClass, smallHeadingClass } from '../style'

/** A kept draft's edits as they were stored, to be read and copied. */
defineProps<{ held: unknown }>()
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1.5">
    <h3 :class="smallHeadingClass">{{ KEPT.shownHeading }}</h3>
    <p :class="helpClass">{{ KEPT.shownNote }}</p>
    <JsonBlock :value="held" whole :label="KEPT.shownHeading" />
  </div>
</template>
