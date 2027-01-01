<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import { secondaryButton30Class } from '../style'

/** The button back to following a run. `gone`: it goes while it has the focus, which the page then places. */
const emit = defineEmits<{ follow: []; gone: [] }>()
const button = ref<HTMLButtonElement | null>(null)
onBeforeUnmount(() => {
  if (document.activeElement === button.value) {
    emit('gone')
  }
})
</script>

<template>
  <button ref="button" type="button" :class="[secondaryButton30Class, 'ml-auto -my-[3px]']" @click="$emit('follow')">Follow the run</button>
</template>
