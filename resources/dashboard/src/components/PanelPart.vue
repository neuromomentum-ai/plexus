<script setup lang="ts">
import type { PanelFrame } from '../graph/openGroups'
import PanelGroup from './PanelGroup.vue'

/** A part of a step's settings in its frame: a plain column, or a group that folds. */
defineProps<{ frame: PanelFrame }>()
</script>

<template>
  <div v-if="'class' in frame" :class="frame.class">
    <slot />
  </div>
  <PanelGroup v-else v-bind="frame">
    <slot />
  </PanelGroup>
</template>
