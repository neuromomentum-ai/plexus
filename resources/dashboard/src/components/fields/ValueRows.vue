<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { borderOf, controlClass } from './style'

/**
 * A list of texts, a row a value. An empty row stays on the page while it is typed and is never sent. `add` is the words
 * of the adding button.
 */
const props = defineProps<{ id: string; values: string[]; label: string; mono?: boolean; disabled?: boolean; most?: number; add?: string }>()
const emit = defineEmits<{ update: [values: string[]] }>()

/** A row as the page holds it: `key` keeps its box while another row goes. */
type Row = { key: number; text: string }

let keys = 0
const rowsOf = (values: readonly string[]): Row[] => values.map((text) => ({ key: keys++, text }))
const rows = ref<Row[]>(rowsOf(props.values))

/** What these rows last sent: the same values given back leave the rows, an empty one with them, as they are. */
let last: string[] | null = null
const same = (a: readonly string[], b: readonly string[]): boolean => a.length === b.length && a.every((value, at) => value === b[at])

watch(
  () => props.values,
  (now) => {
    if (last === null || !same(now, last)) {
      rows.value = rowsOf(now)
      last = null
    }
  },
)

function edit(next: Row[]): void {
  const before = rows.value.map((row) => row.text).filter((text) => text !== '')

  rows.value = next

  const values = next.map((row) => row.text).filter((text) => text !== '')

  if (!same(values, before)) {
    last = values
    emit('update', values)
  }
}

const boxId = (row: Row): string => `${props.id}-value-${row.key}`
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

const button = 'h-7 flex-none rounded-md border border-solid border-line-strong px-2 text-[12px] font-medium leading-4'
const live = `${button} cursor-pointer bg-surface text-ink`
const inert = `${button} cursor-not-allowed bg-badge text-muted`
</script>

<template>
  <div :id="id" role="group" :aria-label="label" class="flex min-w-0 flex-col gap-2">
    <div v-for="(row, index) in rows" :key="row.key" class="flex min-w-0 items-center gap-2">
      <input
        :id="boxId(row)"
        type="text"
        :value="row.text"
        :aria-label="`${label}, value ${index + 1}`"
        :disabled="disabled"
        spellcheck="false"
        autocomplete="off"
        autocapitalize="off"
        :class="[controlClass, borderOf(false), 'w-auto max-w-full flex-1 text-[13px]', mono ? 'font-mono' : '']"
        @input="edit(rows.map((one, at) => (at === index ? { ...one, text: ($event.target as HTMLInputElement).value } : one)))"
      />
      <button type="button" :aria-label="`Remove ${row.text === '' ? 'this value' : row.text}`" :disabled="disabled" :class="disabled ? inert : live" @click="remove(index)">Remove</button>
    </div>
    <div>
      <button :id="`${id}-add-value`" type="button" :aria-disabled="full() ? 'true' : undefined" :class="full() ? inert : live" @click="add">{{ props.add ?? 'Add a value' }}</button>
    </div>
  </div>
</template>
