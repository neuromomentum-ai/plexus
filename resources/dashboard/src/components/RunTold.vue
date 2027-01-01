<script setup lang="ts">
import { ref, watch } from 'vue'
import { toldOf, type Told } from '../runs/told'
import type { RunDetail } from '../types'

/** What a screen reader is told of the run shown; nothing on arrival. `changed`: it was told of a change. */
const props = defineProps<{ run: RunDetail | null }>()
const emit = defineEmits<{ changed: [] }>()

const told = ref('')
// Called before a press, so that the same status is heard again.
defineExpose({ forget: () => (told.value = '') })
let shown: Told | null = null
watch(
  () => props.run,
  (read) => {
    if (read === null) {
      return
    }

    const next = toldOf(shown, read)
    told.value = next.told ?? told.value
    shown = next.shown

    if (next.changed) {
      emit('changed')
    }
  },
  { immediate: true },
)
</script>

<template>
  <p role="status" aria-label="The run's status" class="sr-only">{{ told }}</p>
</template>
