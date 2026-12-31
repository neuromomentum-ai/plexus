<script setup lang="ts">
import { ref, useId } from 'vue'
import { bareSetOf } from '../../style'
import { ariaDescribedBy } from './ids'

/**
 * A ticked list of named rows, each a large target: a box named by its row and described by its note. A row in
 * `refused` is marked, `errorId` adds the list's error to each box's description, and the slot stands after the rows.
 */
const props = defineProps<{
  legend: string
  /** The legend is only heard, where the words over the list already say it. */
  heard?: boolean
  rows: readonly { value: string; name: string; note?: string; warn?: boolean }[]
  ticked: readonly string[]
  describedby?: string
  refused?: readonly string[]
  errorId?: string | null
}>()
defineEmits<{ turn: [value: string, on: boolean] }>()

const ids = useId()
const set = ref<HTMLElement | null>(null)

/** The first box of a refused row; the first box where none is refused. */
function focus(): void {
  const boxes = [...(set.value?.querySelectorAll('input') ?? [])]

  ;(boxes.find((box) => props.refused?.includes(box.value)) ?? boxes[0])?.focus()
}

defineExpose({ focus })
</script>

<template>
  <fieldset ref="set" :class="bareSetOf('gap-2')" :aria-describedby="describedby">
    <legend :class="heard ? 'sr-only' : 'mb-1 p-0 font-semibold'">{{ legend }}</legend>
    <!-- Each row is a target of at least 44 px; the box is named by the row's name, and described by its note. -->
    <label
      v-for="(row, at) in rows"
      :key="row.value"
      class="box-border flex min-h-11 min-w-0 cursor-pointer items-start gap-2.5 rounded-lg border border-solid px-3 py-2.5"
      :class="refused?.includes(row.value) ? 'border-fail' : 'border-line'"
    >
      <input
        type="checkbox"
        :value="row.value"
        :checked="ticked.includes(row.value)"
        :aria-labelledby="`${ids}-${at}`"
        :aria-describedby="ariaDescribedBy(row.note === undefined ? null : `${ids}-${at}-note`, errorId)"
        :aria-invalid="refused?.includes(row.value) ? 'true' : undefined"
        class="m-0 mt-px size-[18px] flex-none cursor-pointer accent-ink"
        @change="$emit('turn', row.value, ($event.target as HTMLInputElement).checked)"
      />
      <span class="flex min-w-0 flex-col gap-0.5">
        <span :id="`${ids}-${at}`" class="font-mono text-[13px] font-medium [overflow-wrap:anywhere]">{{ row.name }}</span>
        <span v-if="row.note !== undefined" :id="`${ids}-${at}-note`" class="whitespace-pre-wrap [overflow-wrap:anywhere]" :class="row.warn ? 'text-warn-ink' : 'text-muted'">{{ row.note }}</span>
      </span>
    </label>
    <slot />
  </fieldset>
</template>
