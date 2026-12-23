<script setup lang="ts">
import { ref } from 'vue'
import { secondaryButtonClass } from '../style'

/** The foot of a dialog: its cancel button, then the action buttons in the slot. `disabled` is aria-disabled, not a block. */
defineProps<{ cancel: string; disabled?: boolean }>()

const emit = defineEmits<{ cancel: [] }>()

const button = ref<HTMLButtonElement | null>(null)

defineExpose({ button })
</script>

<template>
  <div class="flex flex-wrap justify-end gap-2">
    <button
      ref="button"
      type="button"
      :aria-disabled="disabled ? 'true' : undefined"
      :class="secondaryButtonClass"
      @click="emit('cancel')"
    >
      {{ cancel }}
    </button>
    <slot />
  </div>
</template>
