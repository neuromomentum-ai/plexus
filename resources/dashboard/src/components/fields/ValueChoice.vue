<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import type { Graph } from '../../graph/edit'
import type { TypedName } from '../../types'
import { said } from '../../values/editor'
import { sourcesFor } from '../../values/offered'
import { pathWords, sourceOf } from '../../values/path'
import ValueList from '../ValueList.vue'
import { typeName } from './inputFields'
import { borderOf, noteClass } from './style'

/**
 * A field that takes one value of the run: a button that shows the piece it holds, or `Choose a value`, and opens the
 * list. `node` is the id of the node whose field it is; the label is the element `{id}-label`. A row chosen is sent as
 * its bare path, with no braces.
 */
const props = defineProps<{
  id: string
  path: string
  graph: Graph
  node: string
  describedBy: string
  kept?: TypedName[]
  disabled?: boolean
  refused?: boolean
}>()
const emit = defineEmits<{ update: [path: string] }>()

const sources = computed(() => sourcesFor(props.graph, props.node, props.kept ?? []))
const offered = computed(() => sources.value.flatMap((source) => source.rows).find((row) => row.path === props.path) ?? null)
const state = computed(() => props.graph.nodes.find((one) => one.id === props.node)?.states?.[props.path] ?? (offered.value === null ? null : 'known'))
const words = computed(() => pathWords(props.path))

/** Where the node the path reads is one not every run passes before this one. */
const note = computed(() => {
  const source = sourceOf(props.path)
  const mayNotRun = source.kind === 'node' && sources.value.some((one) => one.key === source.id && one.mayNotRun)

  return props.path !== '' && mayNotRun ? `Not every run passes ${source.id} before this node; where it has not run, this is empty.` : null
})

const open = ref(false)
const button = ref<HTMLButtonElement | null>(null)

/** Whether the list was open at the press: the press closes it by taking the focus, and the click must not open it. */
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

/** The piece taken out by its ×: the field holds no value, and the focus goes to the choice. */
function takeOut(): void {
  open.value = false
  emit('update', '')
  void nextTick(() => button.value?.focus())
}

/** Closed with nothing chosen: the focus comes back to the button where it was in the list. */
function closed(): void {
  const inside = document.getElementById(`${props.id}-values`)?.contains(document.activeElement) === true
  open.value = false

  if (inside) {
    void nextTick(() => button.value?.focus())
  }
}

const listId = `${props.id}-values`
const noteId = `${props.id}-note`
const saidId = `${props.id}-said`
const described = computed(() => [props.path === '' ? '' : saidId, props.describedBy, note.value === null ? '' : noteId].filter((part) => part !== '').join(' ') || undefined)
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <!-- The × is a button of its own laid over the choice's box, since a button may not hold another. -->
    <div class="relative min-w-0">
      <button
        :id="id"
        ref="button"
        type="button"
        :aria-labelledby="`${id}-label ${id}-shown`"
        :aria-describedby="described"
        aria-haspopup="dialog"
        :aria-expanded="open ? 'true' : 'false'"
        :aria-controls="open ? listId : undefined"
        :disabled="disabled"
        :class="[borderOf(refused === true), 'flex min-h-8 w-full min-w-0 cursor-pointer items-center gap-2 rounded-lg border bg-surface px-2 py-1 text-left text-[13px] text-ink']"
        @mousedown="pressedOpen = open"
        @click="toggle"
      >
        <span :id="`${id}-shown`" class="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1">
          <template v-if="path !== ''">
            <span :class="state === null ? 'cm-piece' : `cm-piece cm-piece-${state}`" :data-path="path"><span>{{ words }}</span></span>
            <template v-if="offered !== null">{{ ' ' }}<span class="sr-only">{{ typeName(offered.type, offered.list) }}</span></template>
          </template>
          <span v-else class="text-muted">Choose a value</span>
        </span>
        <span v-if="path !== '' && !disabled" aria-hidden="true" class="w-6 flex-none" />
        <svg aria-hidden="true" width="12" height="12" viewBox="0 0 12 12" class="flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M3 4.5l3 3 3-3" /></svg>
      </button>
      <button
        v-if="path !== '' && !disabled"
        type="button"
        :aria-label="`Remove ${words}`"
        class="absolute right-7 top-1/2 flex size-6 -translate-y-1/2 cursor-pointer items-center justify-center rounded border-0 bg-transparent p-0 font-mono text-[12px] text-ink hover:bg-badge"
        @click="takeOut"
      >
        ×
      </button>
    </div>
    <!-- The name says what is seen; what the piece is, and its state, is said as its description. -->
    <span v-if="path !== ''" :id="saidId" class="sr-only">{{ said({ words, state }) }}</span>
    <ValueList v-if="open" :id="listId" :sources="sources" :at="null" @choose="choose" @close="closed" />
    <p v-if="note !== null" :id="noteId" :class="[noteClass, 'text-muted']">{{ note }}</p>
  </div>
</template>
