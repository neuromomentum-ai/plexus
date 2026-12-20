<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import type { Field } from '../../types'
import JsonField from './JsonField.vue'
import Note from './Note.vue'
import { added, alsoHoldsLine, listed, moved, newProperty, noPropertyLine, notListedLine, propertyProblems, schemaOf, typeChoice, typeChoices, valuesFrom, withRequired, withType, type Listing, type Property, type TypeChoice } from './schema'
import { areaClass, borderOf, controlClass, errorClass, labelClass, noteClass, wideButtonClass } from './style'
import { jsonRereads } from './values'

/**
 * A structured answer as a list of properties while it is one, else as JSON. It sends nothing until a property is
 * edited, so a node opened and saved as it is keeps its version's hash. `chosen` is the view a person chose earlier
 * for this node, which the form keeps while the node stays chosen.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  help: string | null
  changed: string | null
  chosen?: 'list' | 'json'
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean]; choose: [view: 'list' | 'json'] }>()

/** A property as the list holds it: `key` keeps its group while it moves, `text` keeps the lines of `One of` as typed. */
type Row = Property & { key: number; text: string }

let keys = 0
const rowsOf = (properties: Property[]): Row[] => properties.map((property) => ({ ...property, key: keys++, text: property.values.join('\n') }))

/** No structured answer is an empty list. */
const listingOf = (value: unknown): Listing | { reason: string } => (value === undefined ? { properties: [], rest: {} } : listed(value))
const first = listingOf(props.value)

const view = ref<'list' | 'json'>('reason' in first || props.chosen === 'json' ? 'json' : 'list')
const rows = ref<Row[]>('reason' in first ? [] : rowsOf(first.properties))
const rest = ref<Record<string, unknown>>('reason' in first ? {} : first.rest)

/** What this field last put into the config, and the value it was last given: as the JSON field, it reads neither again. */
let last: { value: unknown } | null = null
let seen: { value: unknown } = { value: props.value }

const problems = computed(() => (view.value === 'list' ? propertyProblems(rows.value) : []))
let reported = false

function report(invalid: boolean): void {
  if (invalid !== reported) {
    reported = invalid
    emit('invalid', invalid)
  }
}

/** Another value than the one this field sent (an undone edit) is listed again, or shown as JSON when it cannot be. */
watch(
  () => props.value,
  (now) => {
    const reread = view.value === 'list' && jsonRereads(now, last, seen)

    seen = { value: now }

    if (reread) {
      const listing = listingOf(now)

      report(false)
      last = null

      if ('reason' in listing) {
        view.value = 'json'
      } else {
        rows.value = rowsOf(listing.properties)
        rest.value = listing.rest
      }
    }
  },
)

/** Every edit of the list: the structured answer is sent while each property has a name of its own. */
function edit(next: Row[]): void {
  rows.value = next

  // The last property removed takes the structured answer with it whole: the other keys are not kept for a next one.
  if (next.length === 0) {
    rest.value = {}
  }

  if (propertyProblems(next).length > 0) {
    report(true)

    return
  }

  const value = schemaOf(next, rest.value)

  report(false)
  last = { value }
  emit('update', value)
}

const change = (index: number, part: Partial<Row>): void => edit(rows.value.map((row, at) => (at === index ? { ...row, ...part } : row)))

/** A control of a property, by the property's key, so focus can follow a group that moved. */
const controlId = (row: Row, part: string): string => `${props.id}-${row.key}-${part}`

function focusAfter(id: string): void {
  void nextTick(() => document.getElementById(id)?.focus())
}

function setType(index: number, choice: TypeChoice): void {
  const row = rows.value[index]!
  const next = withType(row, choice)

  change(index, { type: next.type, list: next.list, values: next.values, text: next.values.length === 0 ? '' : row.text })
}

function setValues(index: number, text: string): void {
  change(index, { text, values: valuesFrom(text) })
}

function setRequired(index: number, required: boolean): void {
  const row = rows.value[index]!

  edit(withRequired(rows.value, index, required))
  focusAfter(controlId(row, 'required'))
}

function move(index: number, by: -1 | 1): void {
  const row = rows.value[index]!
  const next = moved(rows.value, index, by)

  if (next !== rows.value) {
    edit(next)
    focusAfter(controlId(row, by === -1 ? 'up' : 'down'))
  }
}

function remove(index: number): void {
  edit(rows.value.filter((_, at) => at !== index))
  focusAfter(`${props.id}-add`)
}

function add(): void {
  const row: Row = { ...newProperty(), key: keys++, text: '' }

  edit(added(rows.value, row))
  focusAfter(controlId(row, 'name'))
}

/** The ends of the required properties, where a move goes nowhere. */
const requiredCount = computed(() => rows.value.filter((row) => row.required).length)
const nameRefused = (row: Row): boolean => row.name === '' || rows.value.filter((other) => other.name === row.name).length > 1
// A button's name starts with its visible words, then says whose it is.
const nameOf = (row: Row): string => (row.name === '' ? 'this property' : row.name)

// The JSON view: the list is offered again only while what the JSON holds parses and is listed.
const jsonInvalid = ref(false)
const shownListing = computed(() => listingOf(props.value))
const notListed = computed(() => ('reason' in shownListing.value ? notListedLine(shownListing.value.reason) : null))
const listOffered = computed(() => !jsonInvalid.value && !('reason' in shownListing.value))

function jsonReported(invalid: boolean): void {
  jsonInvalid.value = invalid
  emit('invalid', invalid)
}

function toJson(): void {
  if (problems.value.length === 0) {
    view.value = 'json'
    emit('choose', 'json')
    focusAfter(`${props.id}-to-list`)
  }
}

function toList(): void {
  const listing = shownListing.value

  if (!jsonInvalid.value && !('reason' in listing)) {
    rows.value = rowsOf(listing.properties)
    rest.value = listing.rest
    last = null
    seen = { value: props.value }
    view.value = 'list'
    emit('choose', 'list')
    focusAfter(`${props.id}-to-json`)
  }
}

const labelId = `${props.id}-label`
const errorId = `${props.id}-error`
const orderId = `${props.id}-order`
const notListedId = `${props.id}-not-listed`
const also = computed(() => alsoHoldsLine(rest.value))
const join = (...parts: (string | null | false | undefined)[]): string | undefined => parts.filter((part): part is string => typeof part === 'string' && part !== '').join(' ') || undefined
const inputDescribed = computed(() => join(problems.value.length > 0 && errorId))
const jsonDescribed = computed(() => join(props.describedBy, notListed.value !== null && notListedId) ?? '')

const small = 'text-[13px] font-semibold leading-[18px] text-muted'
const button = 'h-7 flex-none rounded-md border border-solid border-line-strong px-2 text-[12px] font-medium leading-4'
const live = `${button} cursor-pointer bg-surface text-ink`
const inert = `${button} cursor-not-allowed bg-badge text-muted`
/** The switch to JSON while it cannot act: the look of the field's small buttons, quiet. */
const inertSmall = 'h-6 flex-none cursor-not-allowed rounded-md border border-solid border-line-strong bg-badge px-2 text-[12px] font-medium leading-4 text-muted'
</script>

<template>
  <JsonField
    v-if="view === 'json'"
    :field="field"
    :value="value"
    :id="id"
    :described-by="jsonDescribed"
    :node-id="nodeId"
    :help="help"
    :changed="changed"
    @update="emit('update', $event)"
    @invalid="jsonReported"
  >
    <template #actions>
      <button v-if="listOffered" :id="`${id}-to-list`" type="button" :class="wideButtonClass" @click="toList">Edit as a list</button>
    </template>
    <template #above>
      <p v-if="notListed !== null" :id="notListedId" :class="[noteClass, 'text-muted']">{{ notListed }}</p>
    </template>
  </JsonField>

  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-2">
    <div class="flex items-center justify-between gap-2">
      <span :id="labelId" :class="labelClass">{{ field.label }}</span>
      <button
        :id="`${id}-to-json`"
        type="button"
        :aria-disabled="problems.length > 0 ? 'true' : undefined"
        :aria-describedby="problems.length > 0 ? errorId : undefined"
        :class="problems.length > 0 ? inertSmall : wideButtonClass"
        @click="toJson"
      >
        Edit as JSON
      </button>
    </div>

    <p v-if="rows.length === 0" :class="[noteClass, 'text-muted']">{{ noPropertyLine(value) }}</p>

    <fieldset v-for="(row, index) in rows" :key="row.key" class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
      <legend class="max-w-full px-1 text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]">{{ row.name === '' ? 'New property' : row.name }}</legend>
      <div class="@container flex min-w-0 flex-col gap-2">
        <div class="grid grid-cols-1 gap-2 @min-[20rem]:grid-cols-2">
          <div class="flex min-w-0 flex-col gap-1">
            <label :for="controlId(row, 'name')" :class="small">Name</label>
            <input
              :id="controlId(row, 'name')"
              type="text"
              :value="row.name"
              :aria-describedby="inputDescribed"
              :aria-invalid="nameRefused(row) ? 'true' : undefined"
              spellcheck="false"
              autocomplete="off"
              autocapitalize="off"
              :class="[controlClass, borderOf(nameRefused(row)), 'font-mono text-[13px]']"
              @input="change(index, { name: ($event.target as HTMLInputElement).value })"
            />
          </div>
          <div class="flex min-w-0 flex-col gap-1">
            <label :for="controlId(row, 'type')" :class="small">Type</label>
            <select
              :id="controlId(row, 'type')"
              :aria-describedby="inputDescribed"
              :class="[controlClass, borderOf(false), 'cursor-pointer']"
              @change="setType(index, ($event.target as HTMLSelectElement).value as TypeChoice)"
            >
              <option v-for="choice in typeChoices" :key="choice.value" :value="choice.value" :selected="choice.value === typeChoice(row)">{{ choice.label }}</option>
            </select>
          </div>
        </div>

        <label :for="controlId(row, 'required')" class="flex min-w-0 cursor-pointer items-start gap-2 py-0.5 text-[13px] font-medium leading-[18px] text-ink">
          <input
            :id="controlId(row, 'required')"
            type="checkbox"
            :checked="row.required"
            :aria-describedby="join(inputDescribed, orderId)"
            class="mt-px size-4 flex-none cursor-pointer accent-ink"
            @change="setRequired(index, ($event.target as HTMLInputElement).checked)"
          />
          <span class="min-w-0 break-words">Required</span>
        </label>

        <div v-if="row.type === 'string' && !row.list" class="flex min-w-0 flex-col gap-1">
          <label :for="controlId(row, 'values')" :class="small">One of</label>
          <textarea
            :id="controlId(row, 'values')"
            :rows="Math.min(8, Math.max(2, row.text.split('\n').length))"
            :value="row.text"
            :aria-describedby="join(inputDescribed, controlId(row, 'values-note'))"
            spellcheck="false"
            autocomplete="off"
            :class="[areaClass, borderOf(false), 'text-[13px]']"
            @input="setValues(index, ($event.target as HTMLTextAreaElement).value)"
          ></textarea>
          <Note :id="controlId(row, 'values-note')" text="A value a line; empty for any text." />
        </div>

        <div class="flex flex-wrap gap-2">
          <template v-if="row.required">
            <button
              :id="controlId(row, 'up')"
              type="button"
              :aria-label="`Move up ${nameOf(row)}`"
              :aria-disabled="index === 0 ? 'true' : undefined"
              :aria-describedby="orderId"
              :class="index === 0 ? inert : live"
              @click="move(index, -1)"
            >
              Move up
            </button>
            <button
              :id="controlId(row, 'down')"
              type="button"
              :aria-label="`Move down ${nameOf(row)}`"
              :aria-disabled="index === requiredCount - 1 ? 'true' : undefined"
              :aria-describedby="orderId"
              :class="index === requiredCount - 1 ? inert : live"
              @click="move(index, 1)"
            >
              Move down
            </button>
          </template>
          <button type="button" :aria-label="`Remove ${nameOf(row)}`" :class="live" @click="remove(index)">Remove</button>
        </div>
      </div>
    </fieldset>

    <div>
      <button :id="`${id}-add`" type="button" :class="live" @click="add">Add a property</button>
    </div>
    <p v-if="rows.length > 0" :id="orderId" :class="[noteClass, 'text-muted']">The model is asked for the required properties in this order; the others follow by name.</p>
    <p v-if="rows.length > 0 && also !== null" :class="[noteClass, 'text-muted']">{{ also }}</p>
    <p v-if="problems.length > 0" :id="errorId" role="alert" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ problems.join(' ') }}</span>
    </p>
  </div>
</template>
