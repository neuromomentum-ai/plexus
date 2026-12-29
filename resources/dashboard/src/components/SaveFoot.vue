<script setup lang="ts">
import type { SaveWords } from '../saveState'
import { offClass } from './fields/style'
import { accentButton40Class, secondaryButton40Class, wrapClass } from '../style'

/** The foot of a writing form: save, cancel, whose page it is, and what else stands by the save. `off` turns the save off alone. */
defineProps<{ off?: boolean; busy: boolean; overwriting: boolean; whose: string; words: SaveWords }>()

const emit = defineEmits<{ cancel: [] }>()
</script>

<template>
  <div class="flex min-w-0 flex-wrap items-center gap-3">
    <button
      type="submit"
      :disabled="off"
      :aria-disabled="busy ? 'true' : undefined"
      :class="[accentButton40Class, offClass]"
    >
      {{ busy && !overwriting ? words.saving : words.save }}
    </button>
    <button type="button" :class="secondaryButton40Class" @click="emit('cancel')">
      {{ words.cancel }}
    </button>
    <p class="m-0 flex-[1_1_240px] text-muted" :class="wrapClass">{{ whose }}</p>
    <slot />
  </div>
</template>
