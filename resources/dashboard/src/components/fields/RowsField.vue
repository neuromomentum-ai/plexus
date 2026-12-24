<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { sameConfig } from '../../graph/edit'
import type { OptionContext } from '../../registry'
import type { Field } from '../../types'
import { useFaults } from './faults'
import FieldOf from './FieldOf.vue'
import FieldGroup from './FieldGroup.vue'
import ReadWords from './ReadWords.vue'
import StoredOnly from './StoredOnly.vue'
import { noteClass, wideButtonClass } from './style'
import { drawsStored, EMPTY_LIST, groupFrom, INNER_KINDS, itemsFrom, nestedId, readWords, rowId, withField } from './values'
import { has, keyMaker } from '../../plain'
import { focusControlAfter } from '../../navigation'
import { useStored } from './stored'
import { heldFrom, heldText, provideRowPlaces, rowsWith, useUnsent } from './unsent'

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

const nextKey = keyMaker()
const rowsOf = (value: unknown): Row[] => (itemsFrom(value) ?? []).map((item) => ({ key: nextKey(), item, start: groupFrom(item) ?? {}, added: false }))

const { stored, restart } = useStored(!drawsStored('rows', props.value), () => {
  rows.value = []
  last = undefined
  emit('update', undefined)
})
const rows = ref<Row[]>(rowsOf(props.value))

const faults = useFaults((invalid) => emit('invalid', invalid))

const unsent = useUnsent(() => props.id)
const was = heldFrom(unsent.was(), rowsWith<Omit<Row, 'key'>>())
/** Until the rows are mounted: they are drawn from the kept text, which no field of theirs may hold by now. */
const taken = ref(was !== null && !stored.value)

if (was !== null && taken.value) {
  rows.value = was.map(({ item, start, added }) => ({ key: nextKey(), item, start: start ?? {}, added: added === true }))
}

const typedIn = provideRowPlaces(() => `${props.id}--row-`, () => rows.value.map((row) => row.key))
const typedFault = ({ key, item, start, added }: Row): boolean =>
  faults.any((fault) => fault.startsWith(`${key}\u0000`)) && typedIn(key, { item, start, added }, blank())

unsent.hold(() => (taken.value || (faults.said.value && rows.value.some(typedFault)) ? heldText(rows.value.map(({ item, start, added }) => ({ item, start, added }))) : null))
onMounted(() => (taken.value = false))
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
  const was = { set: has(row.start, one.key), value: row.start[one.key] }

  edit(rows.value.map((now) => (now.key === row.key ? { ...now, item: withField(groupFrom(now.item) ?? {}, one, value, was) } : now)))
}

/** What a row added now starts with. */
function blank(): Omit<Row, 'key'> {
  return { item: {}, start: {}, added: true }
}

function add(): void {
  const row: Row = { key: nextKey(), ...blank() }

  rows.value = [...rows.value, row]
  focusControlAfter(rowId(props.id, row.key))
}

function remove(row: Row): void {
  edit(rows.value.filter((other) => other.key !== row.key))
  keepDrawn()
  focusControlAfter(`${props.id}-add`)
}

const mark = (row: Row, key: string, bad: boolean): void => faults.mark(faultOf(row, key), bad)

const inner = (): Field[] => props.field.fields ?? []
const valueOf = (row: Row, key: string): unknown => (groupFrom(row.item) ?? {})[key]
</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="[]" @restart="restart" />
  <ReadWords v-else-if="stored" :label="field.label" :text="readWords(value)" />
  <FieldGroup v-else :id="id" :label="field.label" :described-by="describedBy">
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
          <ReadWords v-else-if="readOnly && valueOf(row, one.key) !== undefined" :label="one.label" :text="readWords(valueOf(row, one.key))" />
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
  </FieldGroup>
</template>
