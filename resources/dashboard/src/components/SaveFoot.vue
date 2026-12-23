<script setup lang="ts">
import { accentButton40Class, secondaryButton40Class, wrapClass } from '../style'

/** The foot of a writing form: save, cancel, and whose page it is. */
defineProps<{ busy: boolean; overwriting: boolean; whose: string; words: { saving: string; save: string; cancel: string } }>()

const emit = defineEmits<{ cancel: [] }>()
</script>

<template>
  <div class="flex min-w-0 flex-wrap items-center gap-3">
    <button
      type="submit"
      :aria-disabled="busy ? 'true' : undefined"
      :class="accentButton40Class"
    >
      {{ busy && !overwriting ? words.saving : words.save }}
    </button>
    <button type="button" :class="secondaryButton40Class" @click="emit('cancel')">
      {{ words.cancel }}
    </button>
    <p class="m-0 flex-[1_1_240px] text-muted" :class="wrapClass">{{ whose }}</p>
  </div>
</template>
