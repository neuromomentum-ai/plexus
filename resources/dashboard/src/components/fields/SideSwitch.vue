<script setup lang="ts">
import { focusAfter } from '../../navigation'
import type { GivenRow } from '../../values/given'

/**
 * The switch of a field that is written here or chosen from the run: two radios, one of them in the order of Tab, moved
 * between with the arrows. A turn may draw the switch at another place, so the focus is set anew, by the radio's id.
 */
const props = defineProps<{ id: string; name: string; side: GivenRow['side']; group?: boolean }>()
const emit = defineEmits<{ turn: [side: GivenRow['side']] }>()

const SIDES = ['fixed', 'run'] as const
const wordsOf = (side: GivenRow['side']): string => (side === 'run' ? 'A value from the run' : props.group ? 'Field by field' : 'A fixed value')

function turn(to: GivenRow['side']): void {
  if (to !== props.side) {
    emit('turn', to)
    focusAfter(`${props.id}--side-${to}`)
  }
}

/** With two radios each arrow leads to the other one. */
const other = (): void => turn(props.side === 'run' ? 'fixed' : 'run')
</script>

<template>
  <div role="radiogroup" :aria-label="name" class="inline-flex max-w-full flex-wrap gap-0.5 self-start rounded-lg bg-badge p-0.5">
    <button
      v-for="one in SIDES"
      :id="`${id}--side-${one}`"
      :key="one"
      type="button"
      role="radio"
      :aria-checked="one === side ? 'true' : 'false'"
      :tabindex="one === side ? 0 : -1"
      class="flex h-6 cursor-pointer items-center whitespace-nowrap rounded-md border-0 px-2.5 text-[13px] font-medium leading-[18px]"
      :class="one === side ? 'bg-surface text-ink ring-1 ring-line-strong' : 'bg-transparent text-muted'"
      @click="turn(one)"
      @keydown.right.prevent="other"
      @keydown.down.prevent="other"
      @keydown.left.prevent="other"
      @keydown.up.prevent="other"
    >
      {{ wordsOf(one) }}
    </button>
  </div>
</template>
