<script setup lang="ts">
import { ref } from 'vue'
import KeptShown from './KeptShown.vue'
import { discarded } from '../drafts/kept'
import { buttons, KEPT, sentence, type Button, type Offer } from '../drafts/offer'
import type { Entry } from '../drafts/store'
import { secondaryButton28Class, wrapClass } from '../style'

/** What a place says of the edits kept for it, with the ways to go on, open another version, read them or give them up. */
const props = defineProps<{ entry: Entry; offer: Offer }>()

const emit = defineEmits<{ continue: []; discard: []; open: [] }>()

const shown = ref(false)
const label = (button: Button): string => (button === 'open' && props.offer.line === 'elsewhere' ? KEPT.openVersion(props.offer.number) : KEPT.buttons[button])

function press(button: Button): void {
  if (button === 'show') {
    shown.value = !shown.value
  } else if (button === 'discard') {
    if (discarded(props.entry.place, props.entry.id, props.entry.written).gone) {
      emit('discard')
    }
  } else if (button === 'open') {
    emit('open')
  } else {
    emit('continue')
  }
}
</script>

<template>
  <section :aria-label="KEPT.head" class="flex min-w-0 flex-col gap-3">
    <div class="flex min-w-0 flex-wrap items-center justify-between gap-x-4 gap-y-2.5 rounded-[10px] border border-line-strong bg-ground px-3.5 py-2.5">
      <p class="m-0 flex-[1_1_260px]" :class="wrapClass">{{ sentence(entry, offer, new Date()) }}</p>
      <div class="flex flex-wrap items-center gap-2">
        <button v-for="button in buttons(offer)" :key="button" type="button" :class="secondaryButton28Class" @click="press(button)">
          {{ label(button) }}
        </button>
      </div>
    </div>
    <KeptShown v-if="shown" :held="entry.held" />
  </section>
</template>
