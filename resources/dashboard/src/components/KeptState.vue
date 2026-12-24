<script setup lang="ts">
import { computed } from 'vue'
import WarnLine from './WarnLine.vue'
import type { Kept } from '../drafts/kept'
import { KEPT } from '../drafts/offer'
import type { Place } from '../drafts/store'
import { clock } from '../format'

/** What stands by a save control of the edits the page holds: when they were kept, that they are not, or what another tab did to them. */
const props = defineProps<{
  kept: Pick<Kept<unknown>, 'keptAt' | 'failed' | 'elsewhere' | 'asks'>
  place: Place
  /** The edits are undone and may come back by Redo: only the line's place is held. */
  undone?: boolean
}>()

const said = computed((): { text: string; warn: boolean } | null => {
  if (props.undone) {
    return null
  }

  const elsewhere = props.kept.elsewhere.value

  if (elsewhere !== null) {
    return { text: elsewhere.did === 'wrote' ? KEPT.anotherTabWrote(props.place, elsewhere.at) : KEPT.anotherTabRemoved(props.place), warn: true }
  }

  if (props.kept.failed.value) {
    return { text: KEPT.notKept, warn: true }
  }

  return props.kept.keptAt.value === null ? null : { text: KEPT.keptAt(props.kept.keptAt.value), warn: false }
})

/** The line as it would read now, for edits that will be kept and are not yet, or are undone: it holds the line's place, so nothing moves as it comes or goes. */
const awaited = computed((): string | null => (said.value === null && !props.kept.asks() ? KEPT.keptAt(clock(new Date())) : null))
</script>

<template>
  <div class="min-w-0">
    <!-- One element while the page holds edits, so a screen reader hears each change of its words. -->
    <div role="status">
      <WarnLine v-if="said !== null" :warn="said.warn">{{ said.text }}</WarnLine>
    </div>
    <WarnLine v-if="awaited !== null" aria-hidden="true" class="invisible" :warn="false">{{ awaited }}</WarnLine>
  </div>
</template>
