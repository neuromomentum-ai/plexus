<script setup lang="ts">
import { ref, watch } from 'vue'
import { addressesOf, addressText } from '../settings/page'
import { borderOf, controlClass, rowButtonClass } from './fields/style'
import { keyMaker } from '../plain'
import { focusAfter, removeRow } from '../navigation'
import { reportInvalid } from './fields/faults'
import ErrorLine from './ErrorLine.vue'
import { heldFrom, heldText, rowsWith, useUnsent, untouched } from './fields/unsent'
import { wrapClass } from '../style'

/** A list of e-mail addresses, a row an address, stored as one text. An empty row is not sent and, like a row with a comma or no "@", is said; once edited, it holds the save. */
const props = defineProps<{ id: string; label: string; value: string; readOnly: boolean; putBack?: boolean }>()
const emit = defineEmits<{ update: [value: string]; invalid: [invalid: boolean] }>()

/** `read` is set while the row holds what was given, and cleared by an edit. */
type Row = { key: number; text: string; read: boolean; added?: boolean }

const nextKey = keyMaker()
const rowsOf = (text: string): Row[] => addressesOf(text).map((address) => ({ key: nextKey(), text: address, read: true }))
const rows = ref<Row[]>(rowsOf(props.value))
const sent = (from: readonly Row[]): string => addressText(addressesOf(from.map((row) => row.text).join(',')))

// A text given from outside that the rows do not already send (a read again) replaces the rows.
watch(
  () => props.value,
  (now) => {
    if (now !== sent(rows.value)) {
      rows.value = rowsOf(now)
    }
  },
)

// "Back to config" draws them anew, also where it gives the text they already send: an empty row would stay.
watch(
  () => props.putBack,
  (back) => {
    if (back === true) {
      rows.value = rowsOf(props.value)
    }
  },
)

const faultOf = (row: Row): string | null => (row.text.trim() === '' ? 'Type an address, or remove the row.' : row.text.includes('@') && !row.text.includes(',') ? null : 'This is not an e-mail address.')
const boxId = (row: Row): string => `${props.id}-address-${row.key}`

function edit(next: Row[]): void {
  const before = sent(rows.value)

  rows.value = next

  if (sent(next) !== before) {
    emit('update', sent(next))
  }
}

const blank = { text: '', read: false, added: true }

function add(): void {
  const row: Row = { key: nextKey(), ...blank }

  rows.value = [...rows.value, row]
  focusAfter(boxId(row))
}

function remove(index: number): void {
  removeRow(rows.value, index, edit, `${props.id}-add`)
}

const faulty = (): boolean => !props.readOnly && rows.value.some((row) => !row.read && faultOf(row) !== null)

const unsent = useUnsent(() => props.id)
const was = heldFrom(unsent.was(), rowsWith<Row>('text'))

if (was !== null && !props.readOnly) {
  rows.value = was.map(({ text, read, added }) => ({ key: nextKey(), text, read: read === true, added: added === true }))
}

const typedFault = ({ key, ...row }: Row): boolean => !row.read && faultOf({ key, ...row }) !== null && !untouched(row, blank)

unsent.hold(() => (faulty() && rows.value.some(typedFault) ? heldText(rows.value.map(({ text, read, added }) => ({ text, read, added }))) : null))
reportInvalid(faulty, (invalid) => emit('invalid', invalid))
</script>

<template>
  <ul v-if="readOnly" :id="id" :aria-label="label" role="list" class="m-0 flex min-w-0 list-none flex-col gap-1 p-0">
    <li v-for="row in rows" :key="row.key" class="text-[13px]" :class="wrapClass">{{ row.text }}</li>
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
      <ErrorLine v-if="faultOf(row) !== null" :id="`${boxId(row)}-error`">{{ faultOf(row) }}</ErrorLine>
    </div>
    <div>
      <button :id="`${id}-add`" type="button" :class="rowButtonClass" @click="add">Add an address</button>
    </div>
  </div>
</template>
