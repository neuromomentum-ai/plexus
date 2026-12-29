<script setup lang="ts">
import { useId } from 'vue'
import { GO_ON } from '../runs/goingOn'
import { textButtonClass } from '../style'
import GoOnButton from './GoOnButton.vue'

/**
 * The bar of the chosen runs, or in its place what the posting of them came to. `why` says why none can be sent, and
 * the button is then off.
 */
const props = defineProps<{ chosen: number; why: string | null; notice: { said: string; wentOn: boolean; ended: string | null } | null }>()
const emit = defineEmits<{ goOn: []; clear: [] }>()

const whyId = useId()

function press(): void {
  if (props.why === null) {
    emit('goOn')
  }
}
</script>

<template>
  <!-- A live region exists before its text does; while it is empty it leaves the flow and takes no gap of the page. -->
  <div aria-live="polite" :class="chosen > 0 || notice ? 'flex flex-col gap-1' : 'sr-only'">
    <div v-if="chosen > 0" class="flex flex-wrap items-center gap-x-4 gap-y-2">
      <span class="font-semibold">{{ GO_ON.chosen(chosen) }}</span>
      <GoOnButton :off="why !== null" :describedby="why === null ? undefined : whyId" @click="press" />
      <button type="button" :class="textButtonClass" @click="emit('clear')">{{ GO_ON.clear }}</button>
      <span v-if="why !== null" :id="whyId" class="max-w-[80ch] text-muted [overflow-wrap:anywhere]">{{ why }}</span>
    </div>
    <template v-else-if="notice">
      <p v-if="notice.said !== ''" class="m-0 font-medium [overflow-wrap:anywhere]" :class="notice.wentOn ? 'text-pass-ink' : 'text-ink'">{{ notice.said }}</p>
      <p v-if="notice.ended !== null" class="m-0 text-fail-ink">{{ notice.ended }}</p>
    </template>
  </div>
</template>
