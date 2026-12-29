<script setup lang="ts">
import { backButtonClass, configChipClass, hereChipClass } from '../style'

/** Where a setting's value comes from, with the button back to the config where `back` gives its words. */
defineProps<{ source: { text: string; here: boolean }; back: string | null }>()
const emit = defineEmits<{ back: [] }>()
</script>

<template>
  <span class="flex flex-wrap items-center gap-2">
    <span :class="source.here ? hereChipClass : configChipClass">{{ source.text }}</span>
    <button v-if="back !== null" type="button" :class="backButtonClass" @click="emit('back')">
      {{ back }}
    </button>
  </span>
</template>
