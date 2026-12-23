<script setup lang="ts">
import { sameConfig } from '../../graph/edit'
import { computed, onMounted, ref, shallowRef } from 'vue'
import type { Field } from '../../types'
import AlsoStored from './AlsoStored.vue'
import { ANSWER, added, faults, listed, moved, reasonSentence, schemaOf, stored, withoutStored, type Answer, type StoredKey, newField, unmarked } from './answer'
import AnswerRow, { newRow, rowsOf, withEdited, type Row } from './AnswerRow.vue'
import PasteSchema from './PasteSchema.vue'
import StoredOnly from './StoredOnly.vue'
import { labelClass, noteClass, rowButtonClass } from './style'
import { useRereads } from './rereads'
import type { StoredEntry } from './values'
import { focusAfter, removeRow } from '../../navigation'
import { invalidSaid } from './faults'
import { heldFrom, heldText, rowsWith, useUnsent, withoutUntouched } from './unsent'
import { isObject } from '../../plain'

/**
 * An agent's structured answer as rows of fields three levels deep, the keys they do not draw listed under them. It sends
 * nothing until a field is edited, so a node opened and saved as it is keeps its version's hash.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  help: string | null
  changed: string | null
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

/** No structured answer is an answer of no field. */
const answerOf = (value: unknown): Answer | { reason: string } => (value === undefined ? { fields: [], also: {} } : listed(value))
const first = answerOf(props.value)

const reason = ref<string | null>('reason' in first ? first.reason : null)
// Held whole and replaced on each edit, so the faults are keyed by the very rows drawn.
const rows = shallowRef<Row[]>('reason' in first ? [] : rowsOf(first.fields))
const also = shallowRef<Record<string, unknown>>('reason' in first ? {} : first.also)
const noneRequired = shallowRef('reason' in first ? undefined : first.noneRequired)

/** The rows and what is held beside them, as an answer. */
const answerWith = (fields: Row[], kept: Record<string, unknown>): Answer => ({ fields, also: kept, noneRequired: noneRequired.value })

const said = computed(() => faults(rows.value))
const { say: report, said: faulty } = invalidSaid((invalid) => emit('invalid', invalid))

/** The rows, the keys kept beside them, and whether the answer lists none as required. */
const isHeld = (held: unknown): held is [Row[], Record<string, unknown>, unknown] => Array.isArray(held) && rowsWith<Row>('name', 'type')(held[0]) && isObject(held[1])

const unsent = useUnsent(() => props.id)
const was = heldFrom(unsent.was(), isHeld)

if (was !== null && reason.value === null) {
  rows.value = rowsOf(was[0])
  also.value = was[1]
  noneRequired.value = was[2] === true ? true : undefined
}

/** Whether the rows hold something the value has not: a fault or an edit beside the fields still as added. */
function typed(): boolean {
  const rest = withoutUntouched(rows.value, newField())

  return faults(rest).size > 0 || !sameConfig(schemaOf(answerWith(rest, also.value)), props.value)
}

unsent.hold(() => (faulty.value && typed() ? heldText([rows.value, also.value, noneRequired.value === true]) : null))
onMounted(() => report(was !== null && faults(rows.value).size > 0))

/** Another value than the one this field sent (an undone edit) is drawn again, as rows or as stored. */
const sent = useRereads(
  () => props.value,
  (now) => {
    const read = answerOf(now)

    reason.value = 'reason' in read ? read.reason : null
    rows.value = 'reason' in read ? [] : rowsOf(read.fields)
    also.value = 'reason' in read ? {} : read.also
    noneRequired.value = 'reason' in read ? undefined : read.noneRequired
    report(faults(rows.value).size > 0)
  },
)

/** Every edit: the answer is sent while no field is at fault. The last field removed takes the kept keys with it. */
function edit(next: Row[], kept: Record<string, unknown> = also.value): void {
  rows.value = next
  also.value = next.length === 0 ? {} : kept

  if (next.length === 0) {
    noneRequired.value = undefined
  }

  if (faults(next).size > 0) {
    report(true)

    return
  }

  const value = schemaOf(answerWith(next, also.value))

  report(false)
  sent(value)
  emit('update', value)
}

function add(): void {
  const row = newRow()

  edit(added(rows.value, row))
  focusAfter(`${props.id}-${row.key}-name`)
}

function move(index: number, by: -1 | 1): void {
  const next = moved(rows.value, index, by)

  if (next !== rows.value) {
    edit(next)
  }
}

function remove(index: number): void {
  removeRow(rows.value, index, edit, `${props.id}-add`)
}

/** The kept keys, read again from the rows drawn: their places hold only for these rows. */
const keys = computed(() => stored({ fields: rows.value, also: also.value }))

function removeKey(_path: string[], entry: StoredEntry): void {
  const next = withoutStored(answerWith(rows.value, also.value), entry as StoredKey)

  // withoutStored() keeps each field it does not open as it is, its key with it.
  edit(next.fields as Row[], next.also)
}

const pasteDialog = ref<InstanceType<typeof PasteSchema> | null>(null)

/** A schema read takes the place of the rows and of the keys kept beside them in one edit, so one Undo takes it back. */
function pasted(answer: Answer): void {
  noneRequired.value = undefined
  edit(rowsOf(unmarked(answer.fields)), answer.also)
}

/** The stored answer is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  reason.value = null
  edit([], {})
  focusAfter(`${props.id}-add`)
}

const requiredCount = computed(() => rows.value.filter((row) => row.required).length)
const alsoHelp = computed(() => (rows.value.length === 1 ? `${ANSWER.alsoStoredHelp} ${ANSWER.alsoStoredLast}` : ANSWER.alsoStoredHelp))
const labelId = `${props.id}-label`
const helpId = `${props.id}-help`
const orderId = `${props.id}-order`
</script>

<template>
  <div v-if="reason !== null" class="flex min-w-0 flex-col gap-1">
    <StoredOnly :id="id" :label="field.label" :value="value" :problems="[]" :why="reasonSentence(reason)" @restart="restart" />
    <p v-if="help !== null" :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>
  </div>

  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-4">
    <div class="flex min-w-0 flex-col gap-2.5">
      <span :id="labelId" :class="labelClass">{{ field.label }}</span>
      <p v-if="help !== null" :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>

      <p v-if="rows.length === 0" :class="[noteClass, 'text-muted']">{{ value === undefined ? ANSWER.noAnswer : ANSWER.noField }}</p>

      <AnswerRow
        v-for="(row, index) in rows"
        :key="row.key"
        :field="row"
        :id="id"
        :level="1"
        :path="[]"
        :first="index === 0"
        :last="index === requiredCount - 1"
        :faults="said"
        @update="edit(withEdited(rows, index, $event))"
        @move="move(index, $event)"
        @remove="remove(index)"
      />

      <div>
        <button :id="`${id}-add`" type="button" :class="rowButtonClass" @click="add">{{ ANSWER.addField }}</button>
      </div>
      <p v-if="rows.length > 0" :id="orderId" :class="[noteClass, 'text-muted']">{{ ANSWER.order }}</p>
    </div>

    <div>
      <button type="button" :class="rowButtonClass" @click="pasteDialog?.open($event.currentTarget as HTMLElement)">{{ ANSWER.paste }}</button>
    </div>

    <AlsoStored :id="`${id}-also`" :label="ANSWER.alsoStored" :help="alsoHelp" :entries="keys" @remove="removeKey" />
    <PasteSchema ref="pasteDialog" @read="pasted" />
  </div>
</template>
