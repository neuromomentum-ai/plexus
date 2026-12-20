<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import type { Field } from '../../types'
import InputFieldRow, { type Row } from './InputFieldRow.vue'
import { fieldProblems, fieldsFrom, fieldsToStore, newField, typeChoices, withTypeChoice, type InputField } from './inputFields'
import StoredOnly from './StoredOnly.vue'
import { errorClass, labelClass, noteClass } from './style'
import { jsonRereads } from './values'

/**
 * The fields a trigger's input holds, a row each, a group's own rows inside it. Every edit is sent, with `invalid` while
 * the rows have a problem; nothing is sent until a row is edited, so a version nobody edits keeps its hash.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  help: string | null
  changed: string | null
  /** A chat trigger: its text is drawn first, fixed, and no field may be named text. */
  chat: boolean
  /** The server's sentences of this setting, said beside a stored value rows cannot draw. */
  sentences?: string[]
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()


let keys = 0
const rowsOf = (fields: readonly InputField[]): Row[] => fields.map((field) => ({ ...field, key: keys++, fields: rowsOf(field.fields) }))

const first = fieldsFrom(props.value)
const rows = ref<Row[]>(rowsOf(first ?? []))
const stored = ref(first === null)

/** What this field last sent, and the value it was last given: neither is read into the rows again. */
let last: { value: unknown } | null = null
let seen: { value: unknown } = { value: props.value }

const problems = computed(() => fieldProblems(rows.value, props.chat))
let reported = false

function report(invalid: boolean): void {
  if (invalid !== reported) {
    reported = invalid
    emit('invalid', invalid)
  }
}

/** Another value than the one this field sent (an undone edit) is drawn again, as rows or as stored. */
watch(
  () => props.value,
  (now) => {
    const reread = jsonRereads(now, last, seen)

    seen = { value: now }

    if (reread) {
      const read = fieldsFrom(now)

      report(read !== null && fieldProblems(read, props.chat).length > 0)
      last = null
      stored.value = read === null
      rows.value = rowsOf(read ?? [])
    }
  },
)

function edit(next: Row[]): void {
  rows.value = next
  report(fieldProblems(next, props.chat).length > 0)

  const value = fieldsToStore(next)

  last = { value }
  emit('update', value)
}

/** The stored value rows cannot draw is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  edit([])
  focusAfter(`${props.id}-add`)
}

/** The rows with the level `parent` holds (the top for none) changed by `change`. */
function atLevel(parent: Row | null, change: (level: Row[]) => Row[]): Row[] {
  return parent === null ? change(rows.value) : rows.value.map((row) => (row.key === parent.key ? { ...row, fields: change(row.fields) } : row))
}

const setRow = (parent: Row | null, row: Row, part: Partial<Row>): void => edit(atLevel(parent, (level) => level.map((one) => (one.key === row.key ? { ...one, ...part } : one))))

function setType(parent: Row | null, row: Row, choice: string): void {
  const next = withTypeChoice({ ...row, fields: [] }, choice)

  setRow(parent, row, { type: next.type, list: next.list, values: next.values, fields: next.type === 'group' ? row.fields : [] })
}

function move(parent: Row | null, index: number, by: -1 | 1): void {
  const level = parent === null ? rows.value : parent.fields
  const row = level[index]!
  const target = index + by

  if (target < 0 || target >= level.length) {
    return
  }

  edit(
    atLevel(parent, (one) => {
      const next = [...one]

      ;[next[index], next[target]] = [next[target]!, next[index]!]

      return next
    }),
  )
  focusAfter(controlId(row, by === -1 ? 'up' : 'down'))
}

function remove(parent: Row | null, index: number): void {
  edit(atLevel(parent, (level) => level.filter((_, at) => at !== index)))
  focusAfter(parent === null ? `${props.id}-add` : controlId(parent, 'add'))
}

function add(parent: Row | null): void {
  const row: Row = { ...newField(), key: keys++, fields: [] }

  edit(atLevel(parent, (level) => [...level, row]))
  focusAfter(controlId(row, 'name'))
}

/** A control of a field, by the field's key, so focus can follow a field that moved. */
const controlId = (row: Row, part: string): string => `${props.id}-${row.key}-${part}`

function focusAfter(id: string): void {
  void nextTick(() => document.getElementById(id)?.focus())
}

const named = (row: Row): string => (row.name === '' ? 'this field' : row.name)
// A button's name starts with its visible words, then says whose it is: a field inside a group by its path.
const nameOf = (parent: Row | null, row: Row): string => (parent === null ? named(row) : `${named(parent)}.${named(row)}`)
const nameRefused = (level: Row[], row: Row): boolean => row.name === '' || level.filter((other) => other.name === row.name).length > 1

const labelId = `${props.id}-label`
const helpId = `${props.id}-help`
const errorId = `${props.id}-error`
const orderId = `${props.id}-order`
const join = (...parts: (string | null | false | undefined)[]): string | undefined => parts.filter((part): part is string => typeof part === 'string' && part !== '').join(' ') || undefined
const inputDescribed = computed(() => join(problems.value.length > 0 && errorId))
const top = typeChoices(false)
const inner = typeChoices(true)

const button = 'h-7 flex-none rounded-md border border-solid border-line-strong px-2 text-[12px] font-medium leading-4'
const live = `${button} cursor-pointer bg-surface text-ink`
</script>

<template>
  <StoredOnly v-if="stored" :id="id" :label="field.label" :value="value" :problems="sentences ?? []" @restart="restart" />

  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-2">
    <span :id="labelId" :class="labelClass">{{ field.label }}</span>
    <p v-if="help !== null" :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>

    <p v-if="chat" class="m-0 min-w-0 rounded-lg border border-solid border-line bg-ground px-3 py-2 text-[13px] leading-[18px] text-muted [overflow-wrap:anywhere]">
      <code class="font-mono text-[13px] text-ink">text</code>
      {{ ' ' }}Text, required. It is always the first field here and cannot be changed or removed: a turn with no text is not run.
    </p>

    <p v-if="rows.length === 0" :class="[noteClass, 'text-muted']">No field named. A run started in this dashboard is given a text, and nothing is checked.</p>

    <InputFieldRow
      v-for="(row, index) in rows"
      :key="row.key"
      :row="row"
      :at="index"
      :count="rows.length"
      :choices="top"
      :id="id"
      :named="nameOf(null, row)"
      :refused="nameRefused(rows, row)"
      :described-by="inputDescribed"
      :order-id="orderId"
      @name="setRow(null, row, { name: $event })"
      @type="setType(null, row, $event)"
      @required="setRow(null, row, { required: $event })"
      @values="setRow(null, row, { values: $event })"
      @move="move(null, index, $event)"
      @remove="remove(null, index)"
    >
      <InputFieldRow
        v-for="(one, at) in row.fields"
        :key="one.key"
        :row="one"
        :at="at"
        :count="row.fields.length"
        :choices="inner"
        :id="id"
        :named="nameOf(row, one)"
        :refused="nameRefused(row.fields, one)"
        :described-by="inputDescribed"
        :order-id="orderId"
        @name="setRow(row, one, { name: $event })"
        @type="setType(row, one, $event)"
        @required="setRow(row, one, { required: $event })"
        @values="setRow(row, one, { values: $event })"
        @move="move(row, at, $event)"
        @remove="remove(row, at)"
      />
      <div>
        <button :id="controlId(row, 'add')" type="button" :class="live" @click="add(row)">Add a field to {{ named(row) }}</button>
      </div>
    </InputFieldRow>

    <div>
      <button :id="`${id}-add`" type="button" :class="live" @click="add(null)">Add a field</button>
    </div>
    <p v-if="rows.length > 0" :id="orderId" :class="[noteClass, 'text-muted']">The forms ask for the fields in this order.</p>
    <p v-if="problems.length > 0" :id="errorId" role="alert" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ problems.join(' ') }}</span>
    </p>
  </div>
</template>
