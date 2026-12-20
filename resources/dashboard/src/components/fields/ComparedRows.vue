<script setup lang="ts">
import { nextTick, ref } from 'vue'
import type { Compared, Kind } from '../../values/cases'
import ComparedValue from './ComparedValue.vue'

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

let keys = 0
const rows = ref<Row[]>(props.values.map((value) => ({ key: keys++, first: value, held: { value }, bad: false })))

let last = JSON.stringify(props.values)
let reported = false

function sent(): void {
  const bad = rows.value.some((row) => row.bad)

  if (bad !== reported) {
    reported = bad
    emit('invalid', bad)
  }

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

  const kind = props.fixed ?? props.kinds[0]!.value
  const row: Row = { key: keys++, first: undefined, held: kind === 'null' ? { value: null } : null, bad: false }

  rows.value = [...rows.value, row]
  sent()
  void nextTick(() => document.getElementById(`${boxId(row)}-value`)?.focus() ?? document.getElementById(`${boxId(row)}-kind`)?.focus())
}

function remove(index: number): void {
  rows.value = rows.value.filter((_, at) => at !== index)
  sent()
  void nextTick(() => document.getElementById(`${props.id}-add-value`)?.focus())
}

const button = 'h-7 flex-none rounded-md border border-solid border-line-strong px-2 text-[12px] font-medium leading-4'
const live = `${button} cursor-pointer bg-surface text-ink`
const inert = `${button} cursor-not-allowed bg-badge text-muted`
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
      <button type="button" :aria-label="`Remove value ${index + 1}`" :disabled="disabled" :class="disabled ? inert : live" class="mt-0.5" @click="remove(index)">Remove</button>
    </div>
    <div>
      <button :id="`${id}-add-value`" type="button" :aria-disabled="full() ? 'true' : undefined" :class="full() ? inert : live" @click="add">Add a value</button>
    </div>
  </div>
</template>
