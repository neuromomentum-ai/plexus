<script setup lang="ts" generic="Side extends string">
import { focusAfter } from '../../navigation'

/**
 * Two radios, one of them in the order of Tab, moved between with the arrows. A turn may draw them at another place, so
 * the focus is set anew, by the radio's id.
 */
const props = defineProps<{
  id: string
  /** The group's name, for a screen reader. */
  name: string
  sides: readonly [{ value: Side; words: string }, { value: Side; words: string }]
  /** The side that is on; null while neither is, and the first one is then in the order of Tab. */
  side: Side | null
  describedby?: string
  invalid?: boolean
  required?: boolean
}>()
const emit = defineEmits<{ turn: [side: Side] }>()

function turn(to: Side): void {
  if (to !== props.side) {
    emit('turn', to)
    focusAfter(`${props.id}--side-${to}`)
  }
}

/** With two radios each arrow leads to the other one. */
const other = (from: Side): void => turn(props.sides[0].value === from ? props.sides[1].value : props.sides[0].value)
</script>

<template>
  <div role="radiogroup" :aria-label="name" :aria-describedby="describedby" :aria-invalid="invalid ? 'true' : undefined" :aria-required="required ? 'true' : undefined" class="inline-flex max-w-full flex-wrap gap-0.5 self-start rounded-lg bg-badge p-0.5">
    <button
      v-for="(one, at) in sides"
      :id="`${id}--side-${one.value}`"
      :key="one.value"
      type="button"
      role="radio"
      :aria-checked="one.value === side ? 'true' : 'false'"
      :tabindex="one.value === side || (side === null && at === 0) ? 0 : -1"
      class="flex h-6 cursor-pointer items-center whitespace-nowrap rounded-md border-0 px-2.5 text-[13px] font-medium leading-[18px]"
      :class="one.value === side ? 'bg-surface text-ink ring-1 ring-line-strong' : 'bg-transparent text-muted'"
      @click="turn(one.value)"
      @keydown.right.prevent="other(one.value)"
      @keydown.down.prevent="other(one.value)"
      @keydown.left.prevent="other(one.value)"
      @keydown.up.prevent="other(one.value)"
    >
      {{ one.words }}
    </button>
  </div>
</template>
