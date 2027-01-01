<script setup lang="ts">
import { computed, useId, useTemplateRef } from 'vue'
import { prettyJson } from '../json'
import { drawsTooMany, holdsNothing, laidOut, openedLine, readValue, VALUE } from '../output'
import { spreadRowOf, wrapClass } from '../style'
import { useValueSide, type ValueSide } from '../valueSide'
import CopyLine from './CopyLine.vue'
import PairSwitch from './fields/PairSwitch.vue'
import JsonBlock from './JsonBlock.vue'
import TextLines from './TextLines.vue'
import ValueRows from './ValueRows.vue'

/**
 * One stored value under its name: by its fields or as JSON where it has fields, else as a text or a word, with "Copy",
 * which takes it whole as the server gave it, a text by its own characters. With no `name` slot, a text or a word stands beside "Copy" where there is room.
 */
const props = defineProps<{
  /** The value as stored. A text that is JSON is opened by the component itself. */
  value: unknown
  /** What the value is, in the page's words. */
  label: string
  /** The sentence drawn in place of a value that is null, undefined or an empty text. */
  empty?: string
  /** No text is folded and no item held back: for a box that bounds and scrolls the value itself. */
  whole?: boolean
}>()

const slots = defineSlots<{ name?: (given: { label: string }) => unknown }>()

const SIDES: readonly [{ value: ValueSide; words: string }, { value: ValueSide; words: string }] = [
  { value: 'fields', words: VALUE.fields },
  { value: 'json', words: VALUE.json },
]

const ids = useId()
const { side, turn } = useValueSide()
const lines = useTemplateRef<InstanceType<typeof TextLines>>('lines')

const none = computed(() => props.value === null || props.value === undefined || props.value === '')
const read = computed(() => readValue(props.value))
/** The value holds fields or items. */
const structured = computed(() => read.value.kind === 'fields' || read.value.kind === 'items')
/** Fields or items with nothing in them: said to be empty, with no switch. */
const hollow = computed(() => holdsNothing(read.value))
/** It has a view by fields: no more to draw than rows can. */
const fields = computed(() => structured.value && !drawsTooMany(read.value, props.whole))
/** The layout of a text that was opened, made from its own characters; null for any other value. */
const layout = computed(() => (structured.value && typeof props.value === 'string' ? laidOut(props.value) : null))
const line = computed(() => {
  if (!structured.value) {
    return null
  }

  if (fields.value && side.value === 'fields') {
    return openedLine(read.value)
  }

  return layout.value === null ? null : VALUE.asStored
})
/** No name stands over the value, and it has no fields: its bar stands beside it where there is room. */
const beside = computed(() => slots.name === undefined && !none.value && !structured.value)
const stored = computed(() => (typeof props.value === 'string' ? props.value : prettyJson(props.value)))
/** A text longer than this has the whole width of its box until the box holds it and the bar. */
const SHORT = 80
const BESIDE = {
  short: {
    parts: '@min-[320px]/value:flex-row @min-[320px]/value:items-start @min-[320px]/value:gap-2',
    bar: '@min-[320px]/value:order-last @min-[320px]/value:w-36 @min-[320px]/value:flex-none',
    text: 'min-w-0 @min-[320px]/value:flex-1',
  },
  long: {
    parts: '@min-[640px]/value:flex-row @min-[640px]/value:items-start @min-[640px]/value:gap-2',
    bar: '@min-[640px]/value:order-last @min-[640px]/value:w-36 @min-[640px]/value:flex-none',
    text: 'min-w-0 @min-[640px]/value:flex-1',
  },
}
const room = computed(() => (beside.value ? BESIDE[stored.value.length > SHORT ? 'long' : 'short'] : null))
</script>

<template>
  <!-- The outer element is the one whose width is asked for; the inner one lays the parts out. -->
  <div class="@container/value w-full min-w-0">
    <div class="flex flex-col gap-1.5" :class="room?.parts">
      <div v-if="slots.name || !none" :class="room?.bar ?? spreadRowOf('gap-y-1.5')">
        <slot name="name" :label="label">
          <p
            v-if="line"
            class="m-0 min-w-0 text-[13px] text-muted @max-[480px]/value:order-last @max-[480px]/value:w-full @min-[480px]/value:flex-1 @min-[480px]/value:self-center"
            :class="wrapClass"
          >
            {{ line }}
          </p>
        </slot>
        <div v-if="!none" class="ml-auto flex flex-wrap items-center justify-end gap-2 self-start">
          <PairSwitch v-if="fields && !hollow" :id="ids" :name="VALUE.shownAs(label)" :sides="SIDES" :side="side" @turn="turn" />
          <!-- What "Copy" says stands first in the bar, which ends at the right, so nothing moves under the pointer. -->
          <CopyLine class="contents! [&>[role=status]]:order-first" :label="VALUE.copy" :of="label" :text="stored" :block="structured ? null : lines?.block" />
        </div>
      </div>
      <p v-if="none && empty" class="m-0 text-muted">{{ empty }}</p>
      <template v-else-if="!none">
        <p v-if="line && slots.name" class="m-0 text-[13px] text-muted" :class="wrapClass">{{ line }}</p>
        <template v-if="structured">
          <ValueRows v-if="fields && (side === 'fields' || hollow)" :read="read" :label="label" :whole="whole" />
          <TextLines v-else-if="layout !== null" ref="lines" :text="layout" laid :whole="whole" :label="label" />
          <JsonBlock v-else :value="value" />
        </template>
        <TextLines v-else-if="read.kind === 'text'" ref="lines" :class="room?.text" :text="read.text" :whole="whole" :label="label" />
        <p v-else-if="read.kind === 'word'" class="m-0" :class="room?.text">{{ read.word }}</p>
      </template>
    </div>
  </div>
</template>
