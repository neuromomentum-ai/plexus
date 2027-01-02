<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { focusAfter } from '../../navigation'
import { without } from '../../plain'
import { wrapClass } from '../../style'
import { argumentsOfGiven, fieldsOfArguments, givenOfArguments } from '../../values/arguments'
import type { ToolArgument } from '../../tools/types'
import type { GraphNode } from '../../types'
import { textFieldOf } from '../../values/given'
import { problemsUnder } from '../../runInputForm'
import ErrorLine from '../ErrorLine.vue'
import { rowSaid, useFaults } from './faults'
import type { GraphFieldProps } from './fieldProps'
import GivenEntryRead from './GivenEntryRead.vue'
import { useGivenForm } from './givenForm'
import GivenRows, { type GivenPlace } from './GivenRows.vue'
import { fieldNameClass, wideButtonClass } from './style'
import ValueText from './ValueText.vue'

/**
 * The arguments a tool names, each by its type, in the rows of a sub-flow's input, and the stored ones it does not name
 * under them. They are stored as texts, a list and a group written by hand as entries; one nobody edits stays as it was.
 */
const props = defineProps<Omit<GraphFieldProps, 'help' | 'describedBy' | 'changed'> & {
  node: GraphNode
  tool: string
  named: readonly ToolArgument[]
  /** The id of the heading over the arguments. */
  heading: string
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean]; history: [step: 'undo' | 'redo']; seal: [] }>()

const { mark } = useFaults((invalid) => emit('invalid', invalid))

const fields = computed(() => fieldsOfArguments(props.named))
const { rows, others, ungiven, write } = useGivenForm(
  () => props.value,
  () => fields.value,
  (next) => emit('update', next),
  { read: givenOfArguments, write: argumentsOfGiven },
)

const refusal = (path: string): string => `${props.tool} takes no argument named ${path}`

/** The server's sentences of the arguments, by the dot path each is about. */
const faults = computed(() => {
  const said: Record<string, string[]> = {}

  for (const problem of props.problems) {
    const at = rowSaid('arguments', problem)

    if (typeof at === 'string' && problem !== refusal(at)) {
      said[at] = [...(said[at] ?? []), problem]
    }
  }

  return said
})
const place = computed((): GivenPlace => ({ node: props.node, graph: props.graph, key: props.field.key, problems: props.problems, kept: props.kept, heading: props.heading, refusal, faults: faults.value }))

/** The stored arguments the tool does not name, in the order they were first drawn: one emptied keeps its box until it is removed. */
const extra = ref<string[]>([])
watch(fields, () => (extra.value = Object.keys(others.value)), { immediate: true })

const extraFaults = (name: string): string[] => [refusal(name), ...problemsUnder(faults.value, name)]
const isText = (name: string): boolean => others.value[name] === undefined || typeof others.value[name] === 'string'

const writeExtra = (name: string, text: unknown): void =>
  write((now) => ({ ...now, others: typeof text === 'string' && text !== '' ? { ...now.others, [name]: text } : without(now.others, [name]) }))

function remove(name: string): void {
  extra.value = extra.value.filter((one) => one !== name)
  writeExtra(name, undefined)
  focusAfter(props.heading)
}
</script>

<template>
  <GivenRows
    :id="id"
    :fields="fields"
    :rows="rows"
    :others="{}"
    :path="[]"
    :missing="ungiven"
    :place="place"
    @update="write"
    @invalid="mark"
    @history="emit('history', $event)"
    @seal="emit('seal')"
  />
  <div v-for="(name, at) in extra" :key="name" class="flex min-w-0 flex-col gap-1">
    <ValueText
      v-if="isText(name)"
      :field="textFieldOf(field.key, name)"
      :value="others[name]"
      :id="`${id}-extra-${at}`"
      described-by=""
      :node-id="nodeId"
      :help="null"
      :changed="null"
      :graph="graph"
      :problems="problems"
      :kept="kept"
      :rows="1"
      :fault="extraFaults(name)"
      code
      in-row
      @update="writeExtra(name, $event)"
      @history="emit('history', $event)"
      @seal="emit('seal')"
    />
    <template v-else>
      <span :class="wrapClass"><code :class="fieldNameClass">{{ name }}</code>{{ ' ' }}<GivenEntryRead :entry="others[name]" :node="node" /></span>
      <ErrorLine v-for="fault in extraFaults(name)" :key="fault" role="alert">{{ fault }}</ErrorLine>
    </template>
    <div>
      <button type="button" :class="wideButtonClass" @click="remove(name)">Remove {{ name }}</button>
    </div>
  </div>
</template>
