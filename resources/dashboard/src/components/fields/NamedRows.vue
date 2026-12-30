<script lang="ts">
import type { Field } from '../../types'

/** Whether the row at `index` has a name that a row before it has. */
export const namedTwice = (rows: readonly { name: string }[], index: number): boolean =>
  rows[index]!.name !== '' && rows.slice(0, index).some((row) => row.name === rows[index]!.name)

/** Whether any row has a name that a row before it has. */
export const anyTwice = (rows: readonly { name: string }[]): boolean => rows.some((_, index) => namedTwice(rows, index))

/** What a row's value is called: by its name, or Value while it has none. */
export const valueLabel = (row: { name: string }): string => (row.name.trim() === '' ? 'Value' : row.name)

/** The field of a row's text, known by the row's name so the focus finds its row again when the form is drawn anew. */
export const valueField = (field: Pick<Field, 'key'>, row: { key: number; name: string }): Field => ({
  key: row.name === '' ? `${field.key}#${row.key}` : `${field.key}.${row.name}`,
  label: valueLabel(row),
  kind: 'long_text',
  template: true,
})
</script>

<script setup lang="ts" generic="T extends { key: number; name: string }">
import { computed } from 'vue'
import ErrorLine from '../ErrorLine.vue'
import FieldGroup from './FieldGroup.vue'
import { ariaInvalid, rowControlId } from './ids'
import { borderOf, controlClass, fieldSubheadClass, wideButtonClass, rowBoxClass, rowCodeLegendClass } from './style'

/**
 * The frame of a field of named rows: each row's name, its faults and Remove around the slot, then Add a value. The
 * slot is given the row and the server's sentences of its name.
 * The field holds the rows, and finds a name's box by `{id}-{key}-name` and the button by `{id}-add`.
 */
const props = defineProps<{
  field: Pick<Field, 'key' | 'label'>
  id: string
  rows: readonly T[]
  problems: string[]
  describedBy: string
  help?: string | null
}>()
const emit = defineEmits<{ name: [key: number, name: string]; remove: [index: number]; add: [] }>()
defineSlots<{ default(props: { row: T; problems: string[] }): unknown }>()

/** The row name a problem `{key}.{name} …` is about: the longest it starts with, as a name may hold a space. */
const nameIn = (problem: string): string =>
  props.rows
    .map((row) => row.name)
    .filter((name) => name !== '' && problem.startsWith(`${props.field.key}.${name} `))
    .reduce((longest, name) => (name.length > longest.length ? name : longest), '')

/** The server's sentences of the row's name; none for a row named as one before it, which is not sent. */
const lines = (row: T): string[] =>
  row.name === '' || namedTwice(props.rows, props.rows.indexOf(row))
    ? []
    : props.problems.filter((problem) => nameIn(problem) === row.name)

/** What is wrong with each row, by place. */
const faults = computed(() =>
  props.rows.map((row, index) => [
    ...(namedTwice(props.rows, index) ? [`Two values are named ${row.name}.`] : []),
    ...lines(row),
  ]),
)
</script>

<template>
  <FieldGroup :id="id" :label="field.label" :described-by="describedBy" :help="help">
    <fieldset v-for="(row, index) in rows" :key="row.key" :class="rowBoxClass">
      <legend :class="rowCodeLegendClass">
        <template v-if="row.name !== ''">{{ row.name }}</template><span v-else class="font-sans">New value</span>
      </legend>
      <div class="flex min-w-0 flex-col gap-2">
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="rowControlId(id, row.key, 'name')" :class="fieldSubheadClass">Name</label>
          <input
            :id="rowControlId(id, row.key, 'name')"
            type="text"
            :value="row.name"
            spellcheck="false"
            autocomplete="off"
            autocapitalize="off"
            :aria-invalid="ariaInvalid(faults[index]!)"
            :aria-describedby="faults[index]!.length > 0 ? rowControlId(id, row.key, 'faults') : undefined"
            :class="[controlClass, borderOf(faults[index]!.length > 0), 'font-mono text-[13px]']"
            @input="emit('name', row.key, ($event.target as HTMLInputElement).value)"
          />
        </div>
        <div
          v-if="faults[index]!.length > 0"
          :id="rowControlId(id, row.key, 'faults')"
          class="flex min-w-0 flex-col gap-1"
        >
          <ErrorLine v-for="line in faults[index]" :key="line" role="alert">{{ line }}</ErrorLine>
        </div>
        <slot :row="row" :problems="lines(row)" />
        <div>
          <button
            type="button"
            :aria-label="`Remove ${row.name === '' ? 'this value' : row.name}`"
            :class="wideButtonClass"
            @click="emit('remove', index)"
          >Remove</button>
        </div>
      </div>
    </fieldset>

    <div>
      <button :id="`${id}-add`" type="button" :class="wideButtonClass" @click="emit('add')">Add a value</button>
    </div>
  </FieldGroup>
</template>
