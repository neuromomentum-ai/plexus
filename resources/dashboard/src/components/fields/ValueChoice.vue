<script setup lang="ts">
import { ariaDescribedBy } from './ids'
import { iconClass } from '../../style'
import { computed } from 'vue'
import type { Graph } from '../../graph/edit'
import type { TypedName } from '../../types'
import { said } from '../../values/editor'
import { mayNotRunAt, mayNotRunWords, offeredByPath, pieceState, sourcesFor } from '../../values/offered'
import { pathWords } from '../../values/path'
import ValueList from '../ValueList.vue'
import { typeName, type InputField } from './inputFields'
import { useListButton } from './listButton'
import { noteClass } from './style'
import ChevronMark from '../ChevronMark.vue'
import ChoiceButton from './ChoiceButton.vue'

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
  /** The field the value is for: a value of a type it does not take is offered pale. */
  field?: InputField
  /** Whether a list is asked for: a value that is none is offered pale. */
  lists?: boolean
  /** Where the value is from: the run, or what the loop `node` and its steps give one item. */
  from?: 'run' | 'loop'
}>()
const emit = defineEmits<{ update: [path: string] }>()

const sources = computed(() => sourcesFor(props.graph, props.node, props.kept ?? [], props.from))
const offered = computed(() => offeredByPath(sources.value).get(props.path) ?? null)
const state = computed(() => pieceState(props.graph.nodes.find((one) => one.id === props.node), props.path, offered.value !== null))
const words = computed(() => pathWords(props.path))

/** Where the node the path reads is one not every run passes before this one; nothing of a step inside the loop. */
const note = computed(() => {
  const missed = props.from === 'loop' ? null : mayNotRunAt(sources.value, props.path)

  return missed === null ? null : mayNotRunWords(missed)
})

const listId = `${props.id}-values`
const { open, button, pressed, toggle, choose, closed } = useListButton(listId, (path) => emit('update', path))

/** The piece taken out by its ×: the field holds no value, and the focus goes to the choice. */
const takeOut = (): void => choose('')

const noteId = `${props.id}-note`
const saidId = `${props.id}-said`
const described = computed(() => ariaDescribedBy(props.path === '' ? '' : saidId, props.describedBy, note.value === null ? '' : noteId))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <!-- The × is a button of its own laid over the choice's box, since a button may not hold another. -->
    <div class="relative min-w-0">
      <ChoiceButton :id="id" ref="button" :open="open" :described-by="described" :refused="refused" :disabled="disabled" @press="pressed" @toggle="toggle">
        <span :id="`${id}-shown`" class="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1">
          <template v-if="path !== ''">
            <span :class="state === null ? 'cm-piece' : `cm-piece cm-piece-${state}`" :data-path="path"><span>{{ words }}</span></span>
            <template v-if="offered !== null">{{ ' ' }}<span class="sr-only">{{ typeName(offered.type, offered.list) }}</span></template>
          </template>
          <span v-else class="text-muted">Choose a value</span>
        </span>
        <span v-if="path !== '' && !disabled" aria-hidden="true" class="w-6 flex-none" />
        <ChevronMark :class="iconClass" />
      </ChoiceButton>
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
    <ValueList v-if="open" :id="listId" :sources="sources" :at="null" :field="field" :lists="lists" @choose="choose" @close="closed" />
    <p v-if="note !== null" :id="noteId" :class="[noteClass, 'text-muted']">{{ note }}</p>
  </div>
</template>
