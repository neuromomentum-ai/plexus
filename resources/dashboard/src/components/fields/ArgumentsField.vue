<script setup lang="ts">
import { computed } from 'vue'
import { focusControlAfter } from '../../navigation'
import type { Registry } from '../../types'
import { fieldsOfArguments, givenOfArguments, namedBy } from '../../values/arguments'
import { problemsOf } from './faults'
import type { GraphFieldProps } from './fieldProps'
import GivenRead from './GivenRead.vue'
import StoredOnly from './StoredOnly.vue'
import { fieldHelpClass, labelClass } from './style'
import TypedArguments from './TypedArguments.vue'
import UntypedArguments from './UntypedArguments.vue'
import { groupFrom, namedTexts } from './values'

/**
 * A tool node's arguments: each argument the chosen tool names by its type, in the tool's order; where the tool does not
 * say its arguments, the stored ones as texts and a box to add one by its name.
 */
const props = defineProps<Omit<GraphFieldProps, 'help'> & {
  registry: Registry | null
  /** The tool the node's `tool` setting names; null where none is chosen. */
  tool: string | null
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean]; history: [step: 'undo' | 'redo']; seal: [] }>()

/** The arguments the chosen tool names; null where no tool is chosen or the tool says none. */
const named = computed(() => namedBy(props.registry, props.tool))
const node = computed(() => props.graph.nodes.find((one) => one.id === props.nodeId) ?? null)

/** Null for what is stored as no map of names. */
const stored = computed(() => groupFrom(props.value))
/** Whether the form can draw what is stored: by the tool's types any map, by names alone a map of texts. */
const drawable = computed(() => (named.value === null ? namedTexts(props.value ?? null) !== null : stored.value !== null))

const fields = computed(() => (named.value === null ? null : fieldsOfArguments(named.value)))
const entries = computed(() => givenOfArguments(fields.value ?? [], stored.value ?? {}))

function restart(): void {
  emit('update', undefined)
  focusControlAfter(props.id)
}

const labelId = `${props.id}-label`
const helpId = `${props.id}-help`
const help = computed(() =>
  named.value === null ? "This tool's arguments are not said here. Add one by its name." : `The arguments ${props.tool} takes, as the tool names them.`,
)
/** What both forms of the arguments are given. */
const shared = computed(() => ({ field: props.field, value: props.value, id: props.id, nodeId: props.nodeId, graph: props.graph, problems: props.problems, kept: props.kept }))
</script>

<template>
  <template v-if="readOnly">
    <GivenRead v-if="node !== null" :fields="fields" :entries="entries" :node="node" :refusal="null" :label="field.label" />
  </template>

  <StoredOnly v-else-if="!drawable" :id="id" :label="field.label" :value="value" :problems="problemsOf(problems, field.key, true)" @restart="restart" />

  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-3">
    <div class="flex min-w-0 flex-col gap-1">
      <span :id="labelId" tabindex="-1" :class="labelClass">{{ field.label }}</span>
      <p :id="helpId" :class="fieldHelpClass">{{ help }}</p>
    </div>

    <TypedArguments
      v-if="named !== null && tool !== null && node !== null"
      v-bind="shared"
      :node="node"
      :tool="tool"
      :named="named"
      :heading="labelId"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
      @history="emit('history', $event)"
      @seal="emit('seal')"
    />
    <UntypedArguments v-else v-bind="shared" @update="emit('update', $event)" @history="emit('history', $event)" @seal="emit('seal')" />
  </div>
</template>
