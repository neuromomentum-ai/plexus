<script setup lang="ts">
import { lineIconClass } from '../style'
import { ref, watch } from 'vue'
import { addressesOf, addressText } from '../settings/page'
import { borderOf, controlClass, errorClass, rowButtonClass } from './fields/style'
import { keyMaker, removedAt } from '../plain'
import { focusAfter } from '../navigation'
import { reportInvalid } from './fields/faults'

/** A list of e-mail addresses, a row an address, stored as one text. An empty row is not sent and, like a row with no "@", is said; once edited, it holds the save. */
const props = defineProps<{ id: string; label: string; value: string; readOnly: boolean }>()
const emit = defineEmits<{ update: [value: string]; invalid: [invalid: boolean] }>()

/** `read` is set while the row holds what was given, and cleared by an edit. */
type Row = { key: number; text: string; read: boolean }

const nextKey = keyMaker()
const rowsOf = (text: string): Row[] => addressesOf(text).map((address) => ({ key: nextKey(), text: address, read: true }))
const rows = ref<Row[]>(rowsOf(props.value))
const sent = (from: readonly Row[]): string => addressText(addressesOf(from.map((row) => row.text).join(',')))

// A text given from outside that the rows do not already send (Back to config, a read again) replaces the rows.
watch(
  () => props.value,
  (now) => {
    if (now !== sent(rows.value)) {
      rows.value = rowsOf(now)
    }
  },
)

const faultOf = (row: Row): string | null => (row.text.trim() === '' ? 'Type an address, or remove the row.' : row.text.includes('@') ? null : 'This is not an e-mail address.')
const boxId = (row: Row): string => `${props.id}-address-${row.key}`

function edit(next: Row[]): void {
  const before = sent(rows.value)

  rows.value = next

  if (sent(next) !== before) {
    emit('update', sent(next))
  }
}

function add(): void {
  const row: Row = { key: nextKey(), text: '', read: false }

  rows.value = [...rows.value, row]
  focusAfter(boxId(row))
}

function remove(index: number): void {
  edit(removedAt(rows.value, index))
  focusAfter(`${props.id}-add`)
}

reportInvalid(
  () => !props.readOnly && rows.value.some((row) => !row.read && faultOf(row) !== null),
  (invalid) => emit('invalid', invalid),
)
</script>

<template>
  <ul v-if="readOnly" :id="id" :aria-label="label" role="list" class="m-0 flex min-w-0 list-none flex-col gap-1 p-0">
    <li v-for="row in rows" :key="row.key" class="min-w-0 text-[13px] [overflow-wrap:anywhere]">{{ row.text }}</li>
  </ul>
  <div v-else :id="id" role="group" :aria-label="label" class="flex min-w-0 flex-col gap-2">
    <div v-for="(row, index) in rows" :key="row.key" class="flex min-w-0 flex-col gap-1">
      <div class="flex min-w-0 items-center gap-2">
        <input
          :id="boxId(row)"
          type="text"
          inputmode="email"
          :value="row.text"
          :aria-label="`${label}, address ${index + 1}`"
          :aria-invalid="faultOf(row) === null || row.read ? undefined : 'true'"
          :aria-describedby="faultOf(row) === null ? undefined : `${boxId(row)}-error`"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :class="[controlClass, borderOf(faultOf(row) !== null), 'w-full text-[13px] sm:w-[260px] sm:flex-none']"
          @input="edit(rows.map((one, at) => (at === index ? { ...one, text: ($event.target as HTMLInputElement).value, read: false } : one)))"
        />
        <button type="button" :aria-label="`Remove ${row.text === '' ? 'this address' : row.text}`" :class="rowButtonClass" @click="remove(index)">Remove</button>
      </div>
      <p v-if="faultOf(row) !== null" :id="`${boxId(row)}-error`" :class="errorClass">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" :class="lineIconClass"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ faultOf(row) }}</span>
      </p>
    </div>
    <div>
      <button :id="`${id}-add`" type="button" :class="rowButtonClass" @click="add">Add an address</button>
    </div>
  </div>
</template>
