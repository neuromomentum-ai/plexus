<script setup lang="ts">
import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import type { Field } from '../../types'
import AlsoStored from './AlsoStored.vue'
import { ANSWER, added, faults, listed, moved, reasonSentence, schemaOf, stored, without, type Answer, type StoredKey } from './answer'
import AnswerRow, { newRow, rowsOf, withEdited, type Row } from './AnswerRow.vue'
import PasteSchema from './PasteSchema.vue'
import StoredOnly from './StoredOnly.vue'
import { labelClass, noteClass, rowButtonClass } from './style'
import { jsonRereads, type StoredEntry } from './values'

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

/** What this field last sent, and the value it was last given: neither is read into the rows again. */
let last: { value: unknown } | null = null
let seen: { value: unknown } = { value: props.value }

const said = computed(() => faults(rows.value))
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
      const read = answerOf(now)

      last = null
      reason.value = 'reason' in read ? read.reason : null
      rows.value = 'reason' in read ? [] : rowsOf(read.fields)
      also.value = 'reason' in read ? {} : read.also
      report(faults(rows.value).size > 0)
    }
  },
)

/** Every edit: the answer is sent while no field is at fault. The last field removed takes the kept keys with it. */
function edit(next: Row[], kept: Record<string, unknown> = also.value): void {
  rows.value = next
  also.value = next.length === 0 ? {} : kept

  if (faults(next).size > 0) {
    report(true)

    return
  }

  const value = schemaOf({ fields: next, also: also.value })

  report(false)
  last = { value }
  emit('update', value)
}

function focusAfter(id: string): void {
  void nextTick(() => document.getElementById(id)?.focus())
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
  edit(rows.value.filter((_, at) => at !== index))
  focusAfter(`${props.id}-add`)
}

/** The kept keys, read again from the rows drawn: their places hold only for these rows. */
const keys = computed(() => stored({ fields: rows.value, also: also.value }))

function removeKey(_path: string[], entry: StoredEntry): void {
  const next = without({ fields: rows.value, also: also.value }, entry as StoredKey)

  // without() keeps each field it does not open as it is, its key with it.
  edit(next.fields as Row[], next.also)
}

const pasteDialog = ref<InstanceType<typeof PasteSchema> | null>(null)

/** A schema read takes the place of the rows and of the keys kept beside them in one edit, so one Undo takes it back. */
function pasted(answer: Answer): void {
  edit(rowsOf(answer.fields), answer.also)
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
