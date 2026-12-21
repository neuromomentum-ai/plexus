<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Field, TypedName } from '../../types'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass, errorClass, labelClass, noteClass, wideButtonClass } from './style'
import { namedMap, namedTexts } from './values'
import ValueText from './ValueText.vue'
import ValueTextRead from './ValueTextRead.vue'

/**
 * An output's named values, a row a value with its name and its text. Nothing is sent until a row is changed; a row
 * with no name is not written, and of two rows of one name the first is written and the second refused.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  help: string | null
  changed: string | null
  graph: Graph
  problems: string[]
  kept?: TypedName[]
  readOnly?: boolean
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean]; history: [step: 'undo' | 'redo']; seal: [] }>()

interface Row {
  key: number
  name: string
  text: string
}

let keys = 0
const first = props.value === undefined ? [] : namedTexts(props.value)
const rows = ref<Row[]>((first ?? []).map((row) => ({ key: keys++, ...row })))
const stored = ref(first === null)
/** The values read only, read again from `value` whenever it changes. */
const read = computed(() => namedTexts(props.value) ?? [])

const node = computed(() => props.graph.nodes.find((one) => one.id === props.nodeId) ?? null)

/** Whether a row before this one has its name. */
const twice = (index: number): boolean => rows.value[index]!.name !== '' && rows.value.slice(0, index).some((row) => row.name === rows.value[index]!.name)
/** The server's sentences of the row's name, as `data.{name} …`. */
const lines = (row: Row): string[] => (row.name === '' ? [] : props.problems.filter((problem) => problem.startsWith(`${props.field.key}.${row.name} `)))

let reported = false

function edit(next: Row[]): void {
  rows.value = next

  const bad = next.some((_, index) => twice(index))

  if (bad !== reported) {
    reported = bad
    emit('invalid', bad)
  }

  emit('update', namedMap(next.filter((_, index) => !twice(index))))
}

const change = (key: number, part: Partial<Row>): void => edit(rows.value.map((row) => (row.key === key ? { ...row, ...part } : row)))

function remove(index: number): void {
  edit(rows.value.filter((_, at) => at !== index))
  focusAfter(`${props.id}-add`)
}

/** A new row stands last, and is written once it has a name. */
function add(): void {
  const row = { key: keys++, name: '', text: '' }

  rows.value = [...rows.value, row]
  focusAfter(`${props.id}-${row.key}-name`)
}

/** The stored value rows cannot draw is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  edit([])
  focusAfter(`${props.id}-add`)
}

function focusAfter(id: string): void {
  void nextTick(() => document.getElementById(id)?.focus())
}

/** A row's value field, known by the row's name so the focus finds its row again when the form is drawn anew, and labelled by it. */
const valueField = (row: Row): Field => ({
  key: row.name === '' ? `${props.field.key}#${row.key}` : `${props.field.key}.${row.name}`,
  label: row.name.trim() === '' ? 'Value' : row.name,
  kind: 'long_text',
  template: true,
})

const labelId = `${props.id}-label`
const helpId = `${props.id}-help`
const small = 'text-[13px] font-semibold leading-[18px] text-muted'
</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="problems.filter((problem) => problem.startsWith(`${field.key} `))" @restart="restart" />

  <dl v-else-if="readOnly" :aria-label="field.label" class="m-0 flex flex-col gap-2 text-[13px] leading-[18px]">
    <div v-for="row in read" :key="row.name" class="flex min-w-0 flex-col gap-0.5">
      <dt class="font-mono font-medium [overflow-wrap:anywhere]">{{ row.name }}</dt>
      <dd class="m-0 min-w-0"><ValueTextRead v-if="node !== null" :text="row.text" :node="node" /></dd>
    </div>
  </dl>

  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-2">
    <span :id="labelId" :class="labelClass">{{ field.label }}</span>
    <p v-if="help !== null" :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>

    <fieldset v-for="(row, index) in rows" :key="row.key" class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
      <legend class="max-w-full px-1 font-mono text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]">
        <template v-if="row.name !== ''">{{ row.name }}</template><span v-else class="font-sans">New value</span>
      </legend>
      <div class="flex min-w-0 flex-col gap-2">
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="`${id}-${row.key}-name`" :class="small">Name</label>
          <input
            :id="`${id}-${row.key}-name`"
            type="text"
            :value="row.name"
            spellcheck="false"
            autocomplete="off"
            autocapitalize="off"
            :aria-invalid="twice(index) || lines(row).length > 0 ? 'true' : undefined"
            :aria-describedby="twice(index) || lines(row).length > 0 ? `${id}-${row.key}-faults` : undefined"
            :class="[controlClass, borderOf(twice(index) || lines(row).length > 0), 'font-mono text-[13px]']"
            @input="change(row.key, { name: ($event.target as HTMLInputElement).value })"
          />
        </div>
        <div v-if="twice(index) || lines(row).length > 0" :id="`${id}-${row.key}-faults`" class="flex min-w-0 flex-col gap-1">
          <p v-for="line in [...(twice(index) ? [`Two values are named ${row.name}.`] : []), ...lines(row)]" :key="line" role="alert" :class="errorClass">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
          </p>
        </div>
        <ValueText
          :field="valueField(row)"
          :value="row.text"
          :id="`${id}-${row.key}-value`"
          described-by=""
          :node-id="nodeId"
          :help="null"
          :changed="null"
          :graph="graph"
          :problems="problems"
          :kept="kept"
          :rows="1"
          in-row
          @update="change(row.key, { text: typeof $event === 'string' ? $event : '' })"
          @history="emit('history', $event)"
          @seal="emit('seal')"
        />
        <div>
          <button type="button" :aria-label="`Remove ${row.name === '' ? 'this value' : row.name}`" :class="wideButtonClass" @click="remove(index)">Remove</button>
        </div>
      </div>
    </fieldset>

    <div>
      <button :id="`${id}-add`" type="button" :class="wideButtonClass" @click="add">Add a value</button>
    </div>
  </div>
</template>
