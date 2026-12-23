<script setup lang="ts">
import { nextTick, ref } from 'vue'
import type { Compared, Kind } from '../../values/cases'
import ComparedValue from './ComparedValue.vue'
import { keyMaker } from '../../plain'
import { removeRow } from '../../navigation'
import { invalidOnce } from './faults'
import { rowButtonClass, rowButtonOffClass } from './style'
import { heldFrom, heldText, provideRowPlaces, rowsWith, useUnsent } from './unsent'

/**
 * Values compared with, a row a value in its kind. Every row that holds a value is sent, an emptied text box as "";
 * a row that holds none (a new text box, a number box with no number, a yes or no at "Choose") makes the rows `invalid`
 * and is not sent.
 */
const props = defineProps<{
  id: string
  label: string
  values: (Compared | null)[]
  kinds: { value: Kind | 'null'; label: string }[]
  fixed: Kind | null
  most?: number
  disabled?: boolean
}>()
const emit = defineEmits<{ update: [values: (Compared | null)[]]; invalid: [invalid: boolean] }>()

/** A row as the page holds it: `first` it was drawn with, `held` the value it holds, `bad` that it holds none. */
interface Row {
  key: number
  first: Compared | null | undefined
  held: { value: Compared | null } | null
  bad: boolean
}

const nextKey = keyMaker()
const rows = ref<Row[]>(props.values.map((value) => ({ key: nextKey(), first: value, held: { value }, bad: false })))

let last = JSON.stringify(props.values)
const say = invalidOnce((invalid) => emit('invalid', invalid))

const unsent = useUnsent(() => props.id)
const was = heldFrom(unsent.was(), rowsWith<Omit<Row, 'key' | 'bad'>>())

if (was !== null) {
  rows.value = was.map(({ first, held }) => ({ key: nextKey(), first, held: held ?? null, bad: false }))
}

const typedIn = provideRowPlaces(() => `${props.id}-`, () => rows.value.map((row) => row.key))

/** What a row added now starts with. */
function blank(): Pick<Row, 'first' | 'held'> {
  return { first: undefined, held: (props.fixed ?? props.kinds[0]!.value) === 'null' ? { value: null } : null }
}

const typedBad = (row: Row): boolean => row.bad && typedIn(row.key, { first: row.first, held: row.held }, blank())

unsent.hold(() => (rows.value.some(typedBad) ? heldText(rows.value.map(({ first, held }) => ({ first, held }))) : null))

function sent(): void {
  say(rows.value.some((row) => row.bad))

  const values = rows.value.flatMap((row) => (row.held === null ? [] : [row.held.value]))

  if (JSON.stringify(values) !== last) {
    last = JSON.stringify(values)
    emit('update', values)
  }
}

function held(key: number, value: Compared | null): void {
  rows.value = rows.value.map((row) => (row.key === key ? { ...row, held: { value }, bad: false } : row))
  sent()
}

function invalid(key: number, bad: boolean): void {
  rows.value = rows.value.map((row) => (row.key === key ? { ...row, bad } : row))
  sent()
}

/** The row holds no value: it is sent no more. */
function none(key: number): void {
  rows.value = rows.value.map((row) => (row.key === key ? { ...row, held: null } : row))
  sent()
}

const boxId = (row: Row): string => `${props.id}-${row.key}`
const full = (): boolean => props.disabled === true || (props.most !== undefined && rows.value.length >= props.most)

/** A new row opens in the fixed kind, or the first: "Nothing" holds null, a text, a number or a yes or no none. */
function add(): void {
  if (full()) {
    return
  }

  const row: Row = { key: nextKey(), ...blank(), bad: false }

  rows.value = [...rows.value, row]
  sent()
  void nextTick(() => (document.getElementById(`${boxId(row)}-value`) ?? document.getElementById(`${boxId(row)}-kind`))?.focus())
}

function remove(index: number): void {
  removeRow(
    rows.value,
    index,
    (next) => {
      rows.value = next
      sent()
    },
    `${props.id}-add-value`,
  )
}

</script>

<template>
  <div :id="id" role="group" :aria-label="label" class="flex min-w-0 flex-col gap-2">
    <div v-for="(row, index) in rows" :key="row.key" data-row class="flex min-w-0 items-start gap-2">
      <div class="min-w-0 flex-1">
        <ComparedValue
          :id="boxId(row)"
          :label="`${label}, value ${index + 1}`"
          :value="row.first"
          :kinds="kinds"
          :fixed="fixed"
          :disabled="disabled"
          @update="held(row.key, $event)"
          @invalid="invalid(row.key, $event)"
          @none="none(row.key)"
        />
      </div>
      <button type="button" :aria-label="`Remove value ${index + 1}`" :disabled="disabled" :class="disabled ? rowButtonOffClass : rowButtonClass" class="mt-0.5" @click="remove(index)">Remove</button>
    </div>
    <div>
      <button :id="`${id}-add-value`" type="button" :aria-disabled="full() ? 'true' : undefined" :class="full() ? rowButtonOffClass : rowButtonClass" @click="add">Add a value</button>
    </div>
  </div>
</template>
