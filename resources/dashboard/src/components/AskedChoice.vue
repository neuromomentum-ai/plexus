<script setup lang="ts">
import { iconClass } from '../style'
import { computed, nextTick, ref } from 'vue'
import { textsGiven } from '../cases/graph'
import type { Graph } from '../graph/edit'
import { pathWords } from '../values/path'
import type { Source } from '../values/offered'
import { borderOf, noteClass } from './fields/style'
import ValueList from './ValueList.vue'

/**
 * What the judge is shown as each turn: the turn's text, or a text a node of the newest version gives. The label is the
 * element `{id}-label`. A stored path no node gives is kept, said so.
 */
const props = defineProps<{ id: string; value: string; graph: Graph | null; describedBy?: string; refused?: boolean }>()
const emit = defineEmits<{ update: [path: string] }>()

const TURN = "The turn's text"

const sources = computed<Source[]>(() => [
  { key: '', heading: 'The run', mayNotRun: false, byHand: null, rows: [{ path: '', words: TURN, type: 'string', list: false }] },
  ...textsGiven(props.graph),
])
const named = computed(() => sources.value.some((source) => source.rows.some((row) => row.path === props.value) || (source.byHand !== null && props.value.startsWith(source.byHand.prefix))))
const lacking = computed(() => props.value !== '' && !named.value)

const open = ref(false)
const button = ref<HTMLButtonElement | null>(null)
let pressedOpen: boolean | null = null

function toggle(): void {
  const was = pressedOpen ?? open.value

  pressedOpen = null
  open.value = !was
}

function choose(path: string): void {
  open.value = false
  emit('update', path)
  void nextTick(() => button.value?.focus())
}

function closed(): void {
  const inside = document.getElementById(`${props.id}-values`)?.contains(document.activeElement) === true

  open.value = false

  if (inside) {
    void nextTick(() => button.value?.focus())
  }
}

const noteId = `${props.id}-note`
const described = computed(() => [props.describedBy ?? '', lacking.value ? noteId : ''].filter((part) => part !== '').join(' ') || undefined)
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <button
      :id="id"
      ref="button"
      type="button"
      :aria-labelledby="`${id}-label ${id}-shown`"
      :aria-describedby="described"
      aria-haspopup="dialog"
      :aria-expanded="open ? 'true' : 'false'"
      :aria-controls="open ? `${id}-values` : undefined"
      :aria-invalid="refused === true ? 'true' : undefined"
      :class="[borderOf(refused === true), 'flex min-h-8 w-full min-w-0 cursor-pointer items-center gap-2 rounded-lg border bg-surface px-2 py-1 text-left text-[13px] text-ink']"
      @mousedown="pressedOpen = open"
      @click="toggle"
    >
      <span :id="`${id}-shown`" class="min-w-0 flex-1 [overflow-wrap:anywhere]">
        <span v-if="value === ''">{{ TURN }}</span>
        <span v-else class="font-mono">{{ pathWords(value) }}</span>
      </span>
      <svg aria-hidden="true" width="12" height="12" viewBox="0 0 12 12" :class="iconClass"><path d="M3 4.5l3 3 3-3" /></svg>
    </button>
    <ValueList v-if="open" :id="`${id}-values`" :sources="sources" :at="null" @choose="choose" @close="closed" />
    <p v-if="lacking" :id="noteId" :class="[noteClass, 'text-muted']">No node of the newest version gives this text. It is kept until another is chosen.</p>
  </div>
</template>
