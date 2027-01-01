<script setup lang="ts">
import { MARK_CLASS } from '../graph/marks'
import { underCardClass, underSmallCardClass } from '../style'

/**
 * What a run says of a node: a number is how many times the run visited it, a badge at the end of its card; a text is
 * the line of a loop, a pill under the card. `waits`: the mark of a wait stands before it in the card. `small`: the sizes
 * of a card of the editor, whose badge stands on its top right corner.
 */
defineProps<{ said: number | string; waits: boolean; small?: boolean }>()
</script>

<template>
  <span
    v-if="typeof said === 'number'"
    class="rounded-md px-1.5"
    :class="[MARK_CLASS.chip, small ? 'absolute -top-2.5 right-2 text-xs leading-5' : ['flex-none text-[20px] leading-[30px]', waits ? '' : 'ml-auto']]"
  >{{ said }}×</span>
  <!-- Measured from inside the card's 6 px border: it begins at the middle of it (graph/under.ts). -->
  <span
    v-else
    :class="small ? underSmallCardClass : [underCardClass, 'mt-[3px] leading-[28px]']"
    class="border border-solid border-grid bg-badge font-sans text-muted"
  >{{ said }}</span>
</template>
