<script setup lang="ts">
import { computed } from 'vue'
import type { GivenRow } from '../../values/given'
import PairSwitch from './PairSwitch.vue'

/** The switch of a field that is written here or chosen from the run. */
const props = defineProps<{ id: string; name: string; side: GivenRow['side']; group?: boolean }>()
defineEmits<{ turn: [side: GivenRow['side']] }>()

const sides = computed(
  () =>
    [
      { value: 'fixed', words: props.group ? 'Field by field' : 'A fixed value' },
      { value: 'run', words: 'A value from the run' },
    ] as const,
)
</script>

<template>
  <PairSwitch :id="id" :name="name" :sides="sides" :side="side" @turn="$emit('turn', $event)" />
</template>
