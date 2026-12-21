<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { borderOf, controlClass, errorClass, rowButtonClass, rowButtonOffClass } from './style'

/**
 * A list of texts, a row a value; an empty row is never sent. `opened` starts an empty list with one empty row. `fault`,
 * where given, says under a row what is wrong with it and sends every row. `named` is whose the values are, said after each button.
 */
const props = defineProps<{ id: string; values: string[]; label: string; opened?: boolean; mono?: boolean; disabled?: boolean; most?: number; add?: string; fault?: (text: string) => string | null; named?: string }>()
const emit = defineEmits<{ update: [values: string[]] }>()

/** A row as the page holds it: `key` keeps its box while another row goes. */
type Row = { key: number; text: string }

let keys = 0
const rowsOf = (values: readonly string[]): Row[] => values.map((text) => ({ key: keys++, text }))
const rows = ref<Row[]>(rowsOf(props.opened === true && props.values.length === 0 ? [''] : props.values))

/** What these rows last sent: the same values given back leave the rows, an empty one with them, as they are. */
let last: string[] | null = null
const same = (a: readonly string[], b: readonly string[]): boolean => a.length === b.length && a.every((value, at) => value === b[at])

watch(
  () => props.values,
  (now) => {
    if ((last === null && !same(now, sent(rows.value))) || (last !== null && !same(now, last))) {
      rows.value = rowsOf(now)
      last = null
    }
  },
)

/** What the rows send: each text but an empty one, or each as typed where a fault is said. */
const sent = (from: readonly Row[]): string[] => from.map((row) => row.text).filter((text) => props.fault !== undefined || text !== '')

function edit(next: Row[]): void {
  const before = sent(rows.value)

  rows.value = next

  const values = sent(next)

  if (!same(values, before)) {
    last = values
    emit('update', values)
  }
}

const boxId = (row: Row): string => `${props.id}-value-${row.key}`
const faultOf = (row: Row): string | null => props.fault?.(row.text) ?? null
const full = (): boolean => props.disabled === true || (props.most !== undefined && rows.value.length >= props.most)

function add(): void {
  if (full()) {
    return
  }

  const row: Row = { key: keys++, text: '' }

  edit([...rows.value, row])
  void nextTick(() => document.getElementById(boxId(row))?.focus())
}

function remove(index: number): void {
  edit(rows.value.filter((_, at) => at !== index))
  void nextTick(() => document.getElementById(`${props.id}-add-value`)?.focus())
}

</script>

<template>
  <div :id="id" role="group" :aria-label="label" class="flex min-w-0 flex-col gap-2">
    <div v-for="(row, index) in rows" :key="row.key" class="flex min-w-0 flex-col gap-1">
      <div class="flex min-w-0 items-center gap-2">
        <input
          :id="boxId(row)"
          type="text"
          :value="row.text"
          :aria-label="`${label}, value ${index + 1}`"
          :aria-invalid="faultOf(row) === null ? undefined : 'true'"
          :aria-describedby="faultOf(row) === null ? undefined : `${boxId(row)}-error`"
          :disabled="disabled"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :class="[controlClass, borderOf(faultOf(row) !== null), 'w-auto max-w-full flex-1 text-[13px]', mono ? 'font-mono' : '']"
          @input="edit(rows.map((one, at) => (at === index ? { ...one, text: ($event.target as HTMLInputElement).value } : one)))"
        />
        <button type="button" :aria-label="`Remove ${row.text === '' ? 'this value' : row.text}${named === undefined ? '' : ` from ${named}`}`" :disabled="disabled" :class="disabled ? rowButtonOffClass : rowButtonClass" @click="remove(index)">Remove</button>
      </div>
      <p v-if="faultOf(row) !== null" :id="`${boxId(row)}-error`" :class="errorClass">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ faultOf(row) }}</span>
      </p>
    </div>
    <div>
      <button :id="`${id}-add-value`" type="button" :aria-label="named === undefined ? undefined : `${props.add ?? 'Add a value'} to ${named}`" :aria-disabled="full() ? 'true' : undefined" :class="full() ? rowButtonOffClass : rowButtonClass" @click="add">{{ props.add ?? 'Add a value' }}</button>
    </div>
  </div>
</template>
