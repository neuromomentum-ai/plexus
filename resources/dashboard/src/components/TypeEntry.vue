<script setup lang="ts">
import type { PaletteType } from '../graph/palette'
import TypeIcon from './TypeIcon.vue'

/**
 * What a type to add is drawn as, wherever one is offered: its icon, its words, and its line under them. The line is
 * said once, as the description of the element that holds this, by the id `lineId`, and not again in its name. A host's
 * type has no line and is shown by its name.
 */
defineProps<{ type: PaletteType; lineId: string }>()
</script>

<template>
  <TypeIcon :type="type.type" />
  <span v-if="type.line !== null" class="flex min-w-0 flex-col">
    <span class="font-semibold">{{ type.words }}</span>
    <span :id="lineId" aria-hidden="true" class="text-[13px] text-muted">{{ type.line }}</span>
  </span>
  <span v-else class="min-w-0 break-all font-mono text-[13px]">{{ type.words }}</span>
</template>
