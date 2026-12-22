<script setup lang="ts">
import { computed } from 'vue'
import { exampleWaits, type Held } from '../cases/examples'
import { CASES } from '../cases/page'
import { borderOf, controlClass, noteClass, rowButtonClass } from './fields/style'
import { focusAfter } from '../navigation'
import { reportInvalid } from './fields/faults'

/**
 * The keys of the application an output holds, a row each: its name chosen from `names`, its value a text. A value with
 * no name holds the save. A stored name that `ended` does not name stays chosen, said so.
 */
const props = defineProps<{ id: string; held: Held[]; names: string[]; ended: string }>()
const emit = defineEmits<{ update: [held: Held[]]; invalid: [invalid: boolean] }>()

const waiting = computed(() => exampleWaits({ route: [], holds: props.held }, null))

/** The names a row may take: the node's, but not one another row has. */
const offered = (row: Held): string[] => props.names.filter((name) => name === row.name || !props.held.some((other) => other.key !== row.key && other.name === name))
const lacks = (row: Held): boolean => row.name !== '' && !props.names.includes(row.name)

const change = (row: Held, part: Partial<Held>): void => emit('update', props.held.map((one) => (one.key === row.key ? { ...one, ...part } : one)))

function add(): void {
  const key = props.held.reduce((most, one) => Math.max(most, one.key + 1), 0)

  emit('update', [...props.held, { key, name: '', value: '' }])
  focusAfter(`${props.id}-${props.held.length}-name`)
}

function remove(row: Held): void {
  emit('update', props.held.filter((one) => one.key !== row.key))
  focusAfter(`${props.id}-add`)
}

reportInvalid(() => waiting.value.length > 0, (invalid) => emit('invalid', invalid))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-2">
    <div v-for="(row, at) in held" :key="row.key" role="group" :aria-label="`Value ${at + 1}`" class="flex min-w-0 flex-col gap-1">
      <div class="flex min-w-0 flex-col items-stretch gap-2 sm:flex-row sm:items-center">
        <select
          :id="`${id}-${at}-name`"
          :aria-label="CASES.valueName(at + 1)"
          :aria-invalid="row.name === '' ? 'true' : undefined"
          :aria-describedby="lacks(row) ? `${id}-${at}-lacks` : undefined"
          :class="[controlClass, borderOf(row.name === ''), 'min-w-0 cursor-pointer sm:w-[140px] sm:flex-none']"
          @change="change(row, { name: ($event.target as HTMLSelectElement).value })"
        >
          <option value="" :selected="row.name === ''">{{ CASES.chooseName }}</option>
          <option v-for="name in offered(row)" :key="name" :value="name" :selected="name === row.name">{{ name }}</option>
          <optgroup v-if="lacks(row)" :label="CASES.inThisExample">
            <option :value="row.name" selected>{{ row.name }}</option>
          </optgroup>
        </select>
        <input
          :id="`${id}-${at}-value`"
          type="text"
          :value="row.value"
          :aria-label="CASES.valueText(at + 1)"
          autocomplete="off"
          :class="[controlClass, borderOf(false), 'min-w-0 sm:flex-1']"
          @input="change(row, { value: ($event.target as HTMLInputElement).value })"
        />
        <button type="button" :aria-label="CASES.removeValue(at + 1)" :class="[rowButtonClass, 'self-start']" @click="remove(row)">{{ CASES.remove }}</button>
      </div>
      <p v-if="lacks(row)" :id="`${id}-${at}-lacks`" :class="[noteClass, 'text-muted']">{{ CASES.nameLack(row.name, ended) }}</p>
    </div>
    <div>
      <button :id="`${id}-add`" type="button" :class="rowButtonClass" @click="add">{{ CASES.addValue }}</button>
    </div>
  </div>
</template>
