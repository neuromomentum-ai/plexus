<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Field, Registry, ToolArgument, TypedName } from '../../types'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass, errorClass, labelClass, noteClass, wideButtonClass } from './style'
import { typeName } from './inputFields'
import { namedMap, namedTexts } from './values'
import ValueText from './ValueText.vue'
import ValueTextRead from './ValueTextRead.vue'

/**
 * A tool node's arguments: a text with values for each argument the chosen tool names, in its order. Where the tool
 * does not say its arguments, the stored ones and a box to add one by its name. An emptied argument is not written.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  changed: string | null
  graph: Graph
  registry: Registry | null
  problems: string[]
  /** The tool the node's `tool` setting names; null where none is chosen. */
  tool: string | null
  kept?: TypedName[]
  readOnly?: boolean
}>()
const emit = defineEmits<{ update: [value: unknown]; history: [step: 'undo' | 'redo']; seal: [] }>()

interface Row {
  name: string
  text: string
}

const first = props.value === undefined ? [] : namedTexts(props.value)
const rows = ref<Row[]>(first ?? [])
const stored = ref(first === null)
/** The arguments read only, read again from `value` whenever it changes. */
const read = computed((): Row[] => namedTexts(props.value) ?? [])

/** The arguments the chosen tool names; null where no tool is chosen or the tool does not say. */
const named = computed((): ToolArgument[] | null => (props.tool === null ? null : (props.registry?.tool_details.find((one) => one.name === props.tool)?.arguments ?? null)))
/** The stored arguments the chosen tool does not name. */
const extra = computed((): Row[] => (named.value === null ? [] : rows.value.filter((row) => !named.value!.some((argument) => argument.name === row.name))))

const node = computed(() => props.graph.nodes.find((one) => one.id === props.nodeId) ?? null)
const textOf = (name: string): string | undefined => rows.value.find((row) => row.name === name)?.text
const fieldOf = (name: string): Field => ({ key: `${props.field.key}.${name}`, label: name, kind: 'long_text', template: true })

function edit(next: Row[]): void {
  rows.value = next
  emit('update', namedMap(next.filter((row) => row.text !== '')))
}

function typed(name: string, text: unknown): void {
  const value = typeof text === 'string' ? text : ''

  edit(rows.value.some((row) => row.name === name) ? rows.value.map((row) => (row.name === name ? { name, text: value } : row)) : [...rows.value, { name, text: value }])
}

function remove(name: string): void {
  edit(rows.value.filter((row) => row.name !== name))
  focusAfter(`${props.id}-label`)
}

/** The name typed in the box: a row of its own, written once its text is typed. */
const adding = ref('')
/** Whether "Add an argument" was pressed with no name typed. */
const nameless = ref(false)

/** A new name gets a row; a name already held takes the focus to its editor. */
function add(): void {
  const name = adding.value
  const held = rows.value.findIndex((row) => row.name === name)
  nameless.value = name === ''

  if (nameless.value) {
    return
  }

  adding.value = ''

  if (held !== -1) {
    focusIn(`${props.id}-held-${held}-label`)

    return
  }

  rows.value = [...rows.value, { name, text: '' }]
}

/** The stored value rows cannot draw is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  edit([])
}

function focusAfter(id: string): void {
  void nextTick(() => document.getElementById(id)?.focus())
}

/** Puts the focus in the editor labelled by `label`. */
function focusIn(label: string): void {
  void nextTick(() => document.querySelector<HTMLElement>(`[aria-labelledby="${label}"]`)?.focus())
}

/** Every argument reaches the tool as a text. */
const TEXT = typeName('string')

const labelId = `${props.id}-label`
const helpId = `${props.id}-help`
const help = computed(() =>
  named.value === null ? "This tool's arguments are not said here. Add one by its name." : `The arguments ${props.tool} takes, as the tool names them. Each reaches the tool as a text.`,
)
</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="problems.filter((problem) => problem.startsWith(`${field.key} `))" @restart="restart" />

  <dl v-else-if="readOnly" :aria-label="field.label" class="m-0 flex flex-col gap-2 text-[13px] leading-[18px]">
    <div v-for="row in read" :key="row.name" class="flex min-w-0 flex-col gap-0.5">
      <dt class="font-mono font-medium [overflow-wrap:anywhere]">{{ row.name }}</dt>
      <dd class="m-0 min-w-0"><ValueTextRead v-if="node !== null" :text="row.text" :node="node" /></dd>
    </div>
  </dl>

  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-3">
    <div class="flex min-w-0 flex-col gap-1">
      <span :id="labelId" tabindex="-1" :class="labelClass">{{ field.label }}</span>
      <p :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>
    </div>

    <template v-if="named !== null">
      <ValueText
        v-for="(argument, at) in named"
        :key="argument.name"
        :field="fieldOf(argument.name)"
        :value="textOf(argument.name)"
        :id="`${id}-named-${at}`"
        described-by=""
        :node-id="nodeId"
        :help="argument.description"
        :type="TEXT"
        :changed="null"
        :graph="graph"
        :problems="problems"
        :kept="kept"
        :rows="1"
        code
        in-row
        @update="typed(argument.name, $event)"
        @history="emit('history', $event)"
        @seal="emit('seal')"
      />
      <div v-for="(row, at) in extra" :key="row.name" class="flex min-w-0 flex-col gap-1">
        <ValueText
          :field="fieldOf(row.name)"
          :value="row.text"
          :id="`${id}-extra-${at}`"
          described-by=""
          :node-id="nodeId"
          :help="null"
          :changed="null"
          :graph="graph"
          :problems="problems"
          :kept="kept"
          :rows="1"
          :fault="`${tool} takes no argument named ${row.name}`"
          code
          in-row
          @update="typed(row.name, $event)"
          @history="emit('history', $event)"
          @seal="emit('seal')"
        />
        <div>
          <button type="button" :class="wideButtonClass" @click="remove(row.name)">Remove {{ row.name }}</button>
        </div>
      </div>
    </template>

    <template v-else>
      <ValueText
        v-for="(row, at) in rows"
        :key="row.name"
        :field="fieldOf(row.name)"
        :value="row.text"
        :id="`${id}-held-${at}`"
        described-by=""
        :node-id="nodeId"
        :help="null"
        :type="TEXT"
        :changed="null"
        :graph="graph"
        :problems="problems"
        :kept="kept"
        :rows="1"
        code
        in-row
        @update="typed(row.name, $event)"
        @history="emit('history', $event)"
        @seal="emit('seal')"
      />
      <div class="flex min-w-0 flex-col gap-1">
        <label :for="`${id}-adding`" :class="labelClass">Argument</label>
        <div class="flex min-w-0 flex-wrap items-center gap-2">
          <input
            :id="`${id}-adding`"
            v-model="adding"
            type="text"
            spellcheck="false"
            autocomplete="off"
            autocapitalize="off"
            :aria-invalid="nameless ? 'true' : undefined"
            :aria-describedby="nameless ? `${id}-nameless` : undefined"
            :class="[controlClass, borderOf(nameless), 'min-w-[8rem] flex-1 font-mono text-[13px]']"
            @input="nameless = false"
            @keydown.enter.prevent="add"
          />
          <button type="button" :class="wideButtonClass" @click="add">Add an argument</button>
        </div>
        <p v-if="nameless" :id="`${id}-nameless`" role="alert" :class="errorClass">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">Type the name of the argument first.</span>
        </p>
      </div>
    </template>
  </div>
</template>
