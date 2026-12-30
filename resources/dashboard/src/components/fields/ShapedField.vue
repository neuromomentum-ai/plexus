<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { focusAfter, removeRow, typedValue } from '../../navigation'
import { keyMaker, patched } from '../../plain'
import { VALUE_KINDS } from '../../values/cases'
import { offeredByPath, sourcesFor, type Offered } from '../../values/offered'
import { goneLines } from '../../values/path'
import { shapedRows, type Action, type ShapedRow } from '../../values/shaped'
import ErrorLine from '../ErrorLine.vue'
import ComparedValue from './ComparedValue.vue'
import { useFaults } from './faults'
import type { GraphFieldProps } from './fieldProps'
import { rowControlId } from './ids'
import NamedRows, { anyTwice, namedTwice, valueField, valueLabel } from './NamedRows.vue'
import ShapedActions from './ShapedActions.vue'
import ShapedGives from './ShapedGives.vue'
import {
  editedRow,
  SOURCE_KINDS,
  sourceKind,
  storedRow,
  turned,
  withActions,
  type EditedRow,
  type SourceKind,
} from './shapedKinds'
import { useStored } from './stored'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass } from './style'
import { heldFrom, heldText, provideRowPlaces, useUnsent } from './unsent'
import ValueChoice from './ValueChoice.vue'
import ValueText from './ValueText.vue'
import { rowId } from './values'

/**
 * A Transform's values, a row a value of one of three kinds. A row with no name is not written, and of two rows of
 * one name the first is written and the second refused.
 */
const props = defineProps<Omit<GraphFieldProps, 'readOnly'>>()
const emit = defineEmits<{
  update: [value: unknown]
  invalid: [invalid: boolean]
  history: [step: 'undo' | 'redo']
  seal: []
}>()

const nextKey = keyMaker()
const first = shapedRows(props.value)
const rows = ref<EditedRow[]>((first ?? []).map((row) => editedRow(nextKey(), row)))
const { stored, restart } = useStored(first === null, () => {
  edit([])
  focusAfter(`${props.id}-add`)
})

const node = computed(() => props.graph.nodes.find((one) => one.id === props.nodeId) ?? null)
const offered = computed(() => offeredByPath(sourcesFor(props.graph, props.nodeId, props.kept ?? [])))

const faults = useFaults((invalid) => emit('invalid', invalid))

const isRows = (held: unknown): held is ShapedRow[] => Array.isArray(held) && shapedRows(held) !== null

const unsent = useUnsent(() => props.id)
const was = heldFrom(unsent.was(), isRows)

if (was !== null && !stored.value) {
  rows.value = was.map((row) => editedRow(nextKey(), row))
}

unsent.hold(() => (faults.said.value ? heldText(rows.value.map(storedRow)) : null))
provideRowPlaces(
  () => `${props.id}--row-`,
  () => rows.value.map((row) => row.key),
)

onMounted(() => {
  if (was !== null) {
    faults.mark('names', anyTwice(rows.value))
  }
})

const boxId = (row: EditedRow, box: string): string => `${rowId(props.id, row.key)}-${box}`
const faultKey = (row: EditedRow, box: string): string => `${row.key}/${box}`

function edit(next: EditedRow[]): void {
  rows.value = next
  faults.mark('names', anyTwice(next))

  const written = next.filter((row, index) => row.name !== '' && !namedTwice(next, index)).map(storedRow)

  emit('update', written.length === 0 ? undefined : written)
}

const change = (one: EditedRow, part: Partial<EditedRow>): void => edit(patched(rows.value, one.key, part))
const setFrom = (one: EditedRow, from: ShapedRow['from']): void => change(one, { row: { ...one.row, from } })

/** Whether the row's value is offered as a list. */
const takesActions = (one: EditedRow): boolean => chosenIn(one)?.source?.list === true

/** Where the last action goes and none can be added, its group goes too, and the focus goes to the choice above it. */
function setActions(one: EditedRow, then: Action[]): void {
  change(one, { row: withActions(one.row, then) })

  if (then.length === 0 && !takesActions(one)) {
    focusAfter(boxId(one, 'path'))
  }
}

/** The faults of a row's boxes go with the boxes. */
const clearFaults = (one: EditedRow): void => faults.keep((key) => !key.startsWith(faultKey(one, '')))

function turn(one: EditedRow, kind: SourceKind): void {
  clearFaults(one)
  change(one, turned(one, kind))
}

function remove(index: number): void {
  clearFaults(rows.value[index]!)
  removeRow(rows.value, index, edit, `${props.id}-add`)
}

/** A new row stands last, and is written once it has a name. */
function add(): void {
  const row = editedRow(nextKey())

  rows.value = [...rows.value, row]
  focusAfter(rowControlId(props.id, row.key, 'name'))
}

interface Chosen {
  path: string
  source: Offered | null
  /** What is said of a source that is gone. */
  gone: string[]
}

/** What a row reads whose value comes from an earlier step; null for the other kinds. */
function chosenIn(one: EditedRow): Chosen | null {
  const { from } = one.row

  if (typeof from === 'string' || !('path' in from)) {
    return null
  }

  return {
    path: from.path,
    source: offered.value.get(from.path) ?? null,
    gone: goneLines(valueLabel(one), [from.path], props.problems),
  }
}

/** Each row as it is drawn. */
const drawn = computed(() => rows.value.map((one) => ({ key: one.key, name: one.name, one, chosen: chosenIn(one) })))
</script>

<template>
  <StoredOnly
    v-if="stored"
    :id="id"
    :label="field.label"
    :value="value"
    :problems="problems.filter((problem) => problem.startsWith(`${field.key} `) || problem.startsWith(`${field.key}.`))"
    @restart="restart"
  />

  <NamedRows
    v-else
    :id="id"
    :field="field"
    :rows="drawn"
    :problems="problems"
    :described-by="describedBy"
    :help="help"
    @name="(key, name) => edit(patched(rows, key, { name }))"
    @remove="remove"
    @add="add"
  >
    <template #default="{ row: { one, chosen }, problems: sentences }">
      <select
        :id="boxId(one, 'kind')"
        aria-label="Kind"
        :class="[controlClass, borderOf(false), 'cursor-pointer']"
        @change="turn(one, typedValue($event) as SourceKind)"
      >
        <option
          v-for="kind in SOURCE_KINDS"
          :key="kind.value"
          :value="kind.value"
          :selected="kind.value === sourceKind(one.row)"
        >{{ kind.label }}</option>
      </select>

      <template v-if="chosen !== null">
        <div class="flex min-w-0 flex-col gap-1">
          <span :id="`${boxId(one, 'path')}-label`" class="sr-only">{{ valueLabel(one) }}</span>
          <ValueChoice
            :id="boxId(one, 'path')"
            :path="chosen.path"
            :graph="graph"
            :node="nodeId"
            :described-by="chosen.gone.length > 0 ? `${boxId(one, 'path')}-gone` : ''"
            :kept="kept"
            :refused="chosen.gone.length > 0"
            @update="setFrom(one, { path: $event })"
          />
          <ErrorLine v-if="chosen.gone.length > 0" :id="`${boxId(one, 'path')}-gone`" role="alert">
            {{ chosen.gone.join(' ') }}
          </ErrorLine>
        </div>
        <ShapedActions
          v-if="takesActions(one) || (one.row.then ?? []).length > 0"
          :id="boxId(one, 'then')"
          :at="`${field.key}.${one.name}`"
          :then="one.row.then ?? []"
          :source="chosen.source"
          :problems="sentences"
          :problems-id="rowControlId(id, one.key, 'faults')"
          @update="setActions(one, $event)"
          @invalid="faults.mark(faultKey(one, 'then'), $event)"
        />
      </template>

      <ValueText
        v-else-if="typeof one.row.from === 'string'"
        :id="boxId(one, 'text')"
        :field="valueField(field, one)"
        :value="one.row.from"
        described-by=""
        :node-id="nodeId"
        :help="null"
        :changed="null"
        :graph="graph"
        :problems="problems"
        :kept="kept"
        :rows="1"
        in-row
        @update="setFrom(one, typeof $event === 'string' ? $event : '')"
        @history="emit('history', $event)"
        @seal="emit('seal')"
      />

      <ComparedValue
        v-else-if="'value' in one.row.from"
        :id="boxId(one, 'fixed')"
        label="Value"
        :value="one.row.from.value"
        :kinds="VALUE_KINDS"
        :fixed="null"
        empty-text
        @update="$event !== null && setFrom(one, { value: $event })"
        @invalid="faults.mark(faultKey(one, 'fixed'), $event)"
      />

      <ShapedGives v-if="!namedTwice(rows, rows.indexOf(one))" :node="node" :name="one.name" />
    </template>
  </NamedRows>
</template>
