<script setup lang="ts">
import { ref } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { secondaryButtonClass } from '../style'
import GoOnButton from './GoOnButton.vue'

/** The buttons at the right end of the line of a run's status: "Go on", then the way to a new case filled from the run. */
defineProps<{
  /** What the "Go on" button is given; null where the run offers none. */
  goOn: { off: boolean; describedby?: string } | null
  /** Where "Save as a case" leads; null for one who may not change cases. */
  caseTo: RouteLocationRaw | null
}>()

defineEmits<{ goOn: [] }>()

const button = ref<InstanceType<typeof GoOnButton> | null>(null)

defineExpose({ holdsFocus: (): boolean => button.value?.holdsFocus() === true })
</script>

<template>
  <div v-if="goOn || caseTo" class="ml-auto flex flex-wrap gap-2">
    <GoOnButton v-if="goOn" ref="button" v-bind="goOn" @click="$emit('goOn')" />
    <RouterLink v-if="caseTo" :to="caseTo" class="inline-flex items-center no-underline" :class="secondaryButtonClass">Save as a case</RouterLink>
  </div>
</template>
