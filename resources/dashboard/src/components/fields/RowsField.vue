<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { sameConfig } from '../../graph/edit'
import type { OptionContext } from '../../registry'
import type { Field } from '../../types'
import { useFaults } from './faults'
import FieldOf from './FieldOf.vue'
import StoredOnly from './StoredOnly.vue'
import { labelClass, noteClass, wideButtonClass } from './style'
import { drawsStored, EMPTY_LIST, groupFrom, has, INNER_KINDS, itemsFrom, nestedId, readWords, rowId, withField } from './values'

/**
 * A row an item, each with the fields named in `fields`, stored as a list of objects. An item is written as stored until
 * a field of it changes, and a new row once it holds a value. A stored value that is no list of objects is shown as stored.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; context: OptionContext; readOnly?: boolean; nodeId?: string }>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

/** A row as the page holds it: `key` keeps its fields while another row goes, `start` is the item as it was drawn. */
interface Row {
  key: number
  item: unknown
  start: Record<string, unknown>
  added: boolean
}

let keys = 0
const rowsOf = (value: unknown): Row[] => (itemsFrom(value) ?? []).map((item) => ({ key: keys++, item, start: groupFrom(item) ?? {}, added: false }))

const stored = ref(!drawsStored('rows', props.value))
const rows = ref<Row[]>(rowsOf(props.value))

const faults = useFaults((invalid) => emit('invalid', invalid))
const faultOf = (row: Row, key: string): string => `${row.key}\u0000${key}`
/** Only the faults of rows still drawn stay. */
const keepDrawn = (): void => faults.keep((fault) => rows.value.some((row) => fault.startsWith(`${row.key}\u0000`)))
/** What these rows last sent: the same items given back, as a copy too, leave the rows as they are. */
let last: unknown = undefined

watch(
  () => props.value,
  (now) => {
    if (last === undefined || !sameConfig(itemsFrom(now) ?? now, last)) {
      rows.value = rowsOf(now)
      last = undefined
      keepDrawn()
    }
  },
)

/** What the rows write: every item but a new one that holds nothing yet. */
const written = (next: Row[]): unknown[] => next.filter((row) => !row.added || Object.keys(groupFrom(row.item) ?? {}).length > 0).map((row) => row.item)

function edit(next: Row[]): void {
  const before = written(rows.value)

  rows.value = next

  const now = written(next)

  if (now.length !== before.length || now.some((item, at) => item !== before[at])) {
    last = now
    emit('update', now)
  }
}

function set(row: Row, one: Field, value: unknown): void {
  const item = withField(groupFrom(row.item) ?? {}, one, value, { set: has(row.start, one.key), value: row.start[one.key] })

  edit(rows.value.map((other) => (other.key === row.key ? { ...other, item } : other)))
}

function add(): void {
  const row: Row = { key: keys++, item: {}, start: {}, added: true }

  rows.value = [...rows.value, row]
  focusAfter(rowId(props.id, row.key))
}

function remove(row: Row): void {
  edit(rows.value.filter((other) => other.key !== row.key))
  keepDrawn()
  focusAfter(`${props.id}-add`)
}

function focusAfter(id: string): void {
  void nextTick(() => {
    const element = document.getElementById(id)

    ;(element?.querySelector<HTMLElement>('input, select, textarea, button') ?? element)?.focus()
  })
}

const mark = (row: Row, key: string, bad: boolean): void => faults.mark(faultOf(row, key), bad)

/** The stored value is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  rows.value = []
  last = undefined
  emit('update', undefined)
}

const inner = (): Field[] => props.field.fields ?? []
const valueOf = (row: Row, key: string): unknown => (groupFrom(row.item) ?? {})[key]
const labelId = `${props.id}-label`
</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="[]" @restart="restart" />
  <div v-else-if="stored" class="flex min-w-0 flex-col gap-0.5">
    <span :class="labelClass">{{ field.label }}</span>
    <p :class="[noteClass, 'whitespace-pre-wrap']">{{ readWords(value) }}</p>
  </div>
  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-2">
    <span :id="labelId" :class="labelClass">{{ field.label }}</span>
    <p v-if="readOnly && rows.length === 0" :class="[noteClass, 'text-muted']">{{ EMPTY_LIST }}</p>
    <fieldset v-for="(row, index) in rows" :id="rowId(id, row.key)" :key="row.key" class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
      <legend class="max-w-full px-1 text-[13px] font-semibold leading-[18px] text-ink">Item {{ index + 1 }}</legend>
      <div class="flex min-w-0 flex-col gap-3">
        <template v-for="(one, at) in inner()" :key="one.key">
          <FieldOf
            v-if="INNER_KINDS.includes(one.kind)"
            :field="one"
            :value="valueOf(row, one.key)"
            :id="nestedId(id, at, row.key)"
            :context="context"
            :siblings="groupFrom(row.item) ?? {}"
            :read-only="readOnly"
            :node-id="nodeId"
            @update="set(row, one, $event)"
            @invalid="mark(row, one.key, $event)"
          />
          <div v-else-if="readOnly && valueOf(row, one.key) !== undefined" class="flex min-w-0 flex-col gap-0.5">
            <span :class="labelClass">{{ one.label }}</span>
            <p :class="[noteClass, 'whitespace-pre-wrap']">{{ readWords(valueOf(row, one.key)) }}</p>
          </div>
          <StoredOnly v-else-if="valueOf(row, one.key) !== undefined" :id="nestedId(id, at, row.key)" :label="one.label" :value="valueOf(row, one.key)" :problems="[]" @restart="set(row, one, undefined)" />
        </template>
        <div v-if="!readOnly">
          <button type="button" :aria-label="`Remove item ${index + 1} of ${field.label}`" :class="wideButtonClass" @click="remove(row)">Remove</button>
        </div>
      </div>
    </fieldset>
    <div v-if="!readOnly">
      <button :id="`${id}-add`" type="button" :class="wideButtonClass" @click="add">{{ field.add ?? 'Add an item' }}</button>
    </div>
  </div>
</template>
