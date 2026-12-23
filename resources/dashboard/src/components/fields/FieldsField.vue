<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import type { Field } from '../../types'
import FieldGroup from './FieldGroup.vue'
import InputFieldRow, { type Row } from './InputFieldRow.vue'
import { fieldProblems, fieldsFrom, fieldsToStore, newField, typeChoices, withTypeChoice, type InputField } from './inputFields'
import StoredOnly from './StoredOnly.vue'
import { noteClass, rowButtonClass } from './style'
import { useRereads } from './rereads'
import { keyMaker, patched, removedAt, swapped } from '../../plain'
import { focusAfter } from '../../navigation'
import { invalidSaid } from './faults'
import { ariaDescribedBy, rowControlId } from './ids'
import { useStored } from './stored'
import { keyedFields } from './keyedRows'
import ErrorLine from '../ErrorLine.vue'
import { heldFrom, heldText, rowsWith, useUnsent, withoutUntouched } from './unsent'
import { wrapClass } from '../../style'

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

const nextKey = keyMaker()
const rowsOf = (fields: readonly InputField[]): Row[] => keyedFields(fields, nextKey)

const first = fieldsFrom(props.value)
const rows = ref<Row[]>(rowsOf(first ?? []))
const { stored, restart } = useStored(first === null, () => {
  edit([])
  focusAfter(`${props.id}-add`)
})

const problems = computed(() => fieldProblems(rows.value, props.chat))
const { say: report, said: faulty } = invalidSaid((invalid) => emit('invalid', invalid))

const unsent = useUnsent(() => props.id)
const was = heldFrom(unsent.was(), rowsWith<InputField>('name', 'type'))

if (was !== null && !stored.value) {
  rows.value = rowsOf(was)
}

const typedFault = (): boolean => fieldProblems(withoutUntouched(rows.value, newField()), props.chat).length > 0

unsent.hold(() => (faulty.value && typedFault() ? heldText(rows.value) : null))
onMounted(() => report(was !== null && problems.value.length > 0))

/** Another value than the one this field sent (an undone edit) is drawn again, as rows or as stored. */
const sent = useRereads(
  () => props.value,
  (now) => {
    const read = fieldsFrom(now)

    report(read !== null && fieldProblems(read, props.chat).length > 0)
    stored.value = read === null
    rows.value = rowsOf(read ?? [])
  },
)

function edit(next: Row[]): void {
  rows.value = next
  report(fieldProblems(next, props.chat).length > 0)

  const value = fieldsToStore(next)

  sent(value)
  emit('update', value)
}

/** The rows with the level `parent` holds (the top for none) changed by `change`. */
function atLevel(parent: Row | null, change: (level: Row[]) => Row[]): Row[] {
  return parent === null ? change(rows.value) : rows.value.map((row) => (row.key === parent.key ? { ...row, fields: change(row.fields) } : row))
}

const setRow = (parent: Row | null, row: Row, part: Partial<Row>): void => edit(atLevel(parent, (level) => patched(level, row.key, part)))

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

  edit(atLevel(parent, (one) => swapped(one, index, by)))
  focusAfter(controlId(row, by === -1 ? 'up' : 'down'))
}

function remove(parent: Row | null, index: number): void {
  edit(atLevel(parent, (level) => removedAt(level, index)))
  focusAfter(parent === null ? `${props.id}-add` : controlId(parent, 'add'))
}

function add(parent: Row | null): void {
  const row: Row = { ...newField(), key: nextKey(), fields: [] }

  edit(atLevel(parent, (level) => [...level, row]))
  focusAfter(controlId(row, 'name'))
}

/** A control of a field, by the field's key, so focus can follow a field that moved. */
const controlId = (row: Row, part: string): string => rowControlId(props.id, row.key, part)

const named = (row: Row): string => (row.name === '' ? 'this field' : row.name)
// A button's name starts with its visible words, then says whose it is: a field inside a group by its path.
const nameOf = (parent: Row | null, row: Row): string => (parent === null ? named(row) : `${named(parent)}.${named(row)}`)
const nameRefused = (level: Row[], row: Row): boolean => row.name === '' || level.filter((other) => other.name === row.name).length > 1

const errorId = `${props.id}-error`
const orderId = `${props.id}-order`
const inputDescribed = computed(() => ariaDescribedBy(problems.value.length > 0 ? errorId : null))
const top = typeChoices(false)
const inner = typeChoices(true)

</script>

<template>
  <StoredOnly v-if="stored" :id="id" :label="field.label" :value="value" :problems="sentences ?? []" @restart="restart" />

  <FieldGroup v-else :id="id" :label="field.label" :described-by="describedBy" :help="help">
    <p v-if="chat" class="m-0 rounded-lg border border-solid border-line bg-ground px-3 py-2 text-[13px] leading-[18px] text-muted" :class="wrapClass">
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
        <button :id="controlId(row, 'add')" type="button" :class="rowButtonClass" @click="add(row)">Add a field to {{ named(row) }}</button>
      </div>
    </InputFieldRow>

    <div>
      <button :id="`${id}-add`" type="button" :class="rowButtonClass" @click="add(null)">Add a field</button>
    </div>
    <p v-if="rows.length > 0" :id="orderId" :class="[noteClass, 'text-muted']">The forms ask for the fields in this order.</p>
    <ErrorLine v-if="problems.length > 0" :id="errorId" role="alert">{{ problems.join(' ') }}</ErrorLine>
  </FieldGroup>
</template>
