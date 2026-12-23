<script setup lang="ts">
import { ariaDescribedBy } from './fields/ids'
import { iconClass, wrapClass } from '../style'
import { computed } from 'vue'
import { textsGiven } from '../cases/graph'
import type { Graph } from '../graph/edit'
import { pathWords } from '../values/path'
import type { Source } from '../values/offered'
import { useListButton } from './fields/listButton'
import { noteClass } from './fields/style'
import ChoiceButton from './fields/ChoiceButton.vue'
import ValueList from './ValueList.vue'
import ChevronMark from './ChevronMark.vue'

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

const { open, button, pressed, toggle, choose, closed } = useListButton(`${props.id}-values`, (path) => emit('update', path))

const noteId = `${props.id}-note`
const described = computed(() => ariaDescribedBy(props.describedBy ?? '', lacking.value ? noteId : ''))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <ChoiceButton :id="id" ref="button" :open="open" :described-by="described" :refused="refused" invalid @press="pressed" @toggle="toggle">
      <span :id="`${id}-shown`" class="flex-1" :class="wrapClass">
        <span v-if="value === ''">{{ TURN }}</span>
        <span v-else class="font-mono">{{ pathWords(value) }}</span>
      </span>
      <ChevronMark :class="iconClass" />
    </ChoiceButton>
    <ValueList v-if="open" :id="`${id}-values`" :sources="sources" :at="null" @choose="choose" @close="closed" />
    <p v-if="lacking" :id="noteId" :class="[noteClass, 'text-muted']">No node of the newest version gives this text. It is kept until another is chosen.</p>
  </div>
</template>
