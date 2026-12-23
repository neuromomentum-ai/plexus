<script setup lang="ts">
import { secondaryButton40Class, wrapClass } from '../style'

/** After a save refused because another saved meanwhile: the page as it is now in a new tab, and the way to save over it. */
defineProps<{ href: string | null; busy: boolean; overwriting: boolean; words: { readNow: string; newTab: string; saving: string; saveOver: string } }>()

const emit = defineEmits<{ overwrite: [] }>()
</script>

<template>
  <div class="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2">
    <a v-if="href" :href="href" target="_blank" rel="noopener" class="text-ink underline" :class="wrapClass">
      {{ words.readNow }}{{ ' ' }}<span class="text-muted">{{ words.newTab }}</span>
    </a>
    <button
      type="button"
      :aria-disabled="busy ? 'true' : undefined"
      :class="secondaryButton40Class"
      @click="emit('overwrite')"
    >
      {{ overwriting ? words.saving : words.saveOver }}
    </button>
  </div>
</template>
