<script setup lang="ts">
import { lineIconClass } from '../../style'
import { computed, onMounted, ref, watch } from 'vue'
import { sameConfig } from '../../graph/edit'
import type { Field } from '../../types'
import { useFaults } from './faults'
import NumberField from './NumberField.vue'
import { emptyOf, KINDS, nameFault, writes, type Kind, type OptionRow } from './options'
import { borderOf, controlClass, errorClass, groupHeadingClass, labelClass, noteClass, wideButtonClass } from './style'
import TextField from './TextField.vue'
import ToggleField from './ToggleField.vue'
import ValueRows from './ValueRows.vue'
import { changedLine, EMPTY_LIST, textsFrom } from './values'
import { has, keyMaker } from '../../plain'
import { prettyJson } from '../../json'
import { focusAfter } from '../../navigation'

/**
 * The options of a guard or a check that no field describes, a row each, asked as one of four kinds, drawn again only from
 * rows that write otherwise. `taken` are the names an added option may not have; `described` says the owner describes
 * others by fields, so the sentence that it said none is not said. `stored` holds the options of the version shown.
 */
const props = defineProps<{
  rows: OptionRow[]
  requires: string[]
  validates: boolean
  whose: 'guard' | 'check'
  id: string
  taken: string[]
  described?: boolean
  stored?: Record<string, unknown> | null
  versionNumber?: number
  /** Sentences the holder was given for options, by an option's name: each is said under the row of that name. */
  refusals?: Record<string, string>
  /** The id a row of an option stored by this name stands under, where a link must reach it. */
  linkId?: (name: string) => string
}>()
const emit = defineEmits<{ update: [rows: OptionRow[]]; invalid: [invalid: boolean] }>()

/** The value of the kind's choice for a stored value of none of the kinds: no kind can be it. */
const STORED = '\u0000stored'

const nextKey = keyMaker()
const fresh = (rows: readonly OptionRow[]): OptionRow[] => rows.map((row) => ({ ...row, key: nextKey() }))
const held = ref<OptionRow[]>(fresh(props.rows))

function sameWrites(a: readonly OptionRow[], b: readonly OptionRow[]): boolean {
  const before = writes(b, props.taken)
  const now = writes(a, props.taken)

  return now.size === before.size && [...now].every(([name, value]) => before.has(name) && sameConfig(value, before.get(name)))
}

/** The rows of a number that cannot be one, by their keys. */
const badNumbers = ref(new Set<number>())

watch(
  () => props.rows,
  (now) => {
    if (!sameWrites(now, held.value)) {
      held.value = fresh(now)
      badNumbers.value = new Set()
    }
  },
)

function change(next: OptionRow[]): void {
  const before = held.value

  held.value = next

  if (!sameWrites(next, before)) {
    emit('update', next)
  }
}

const withRow = (row: OptionRow, made: Partial<OptionRow>): OptionRow[] => held.value.map((one) => (one.key === row.key ? { ...one, ...made } : one))

function marked(row: OptionRow, bad: boolean): void {
  const next = new Set(badNumbers.value)

  if (bad) {
    next.add(row.key)
  } else {
    next.delete(row.key)
  }

  badNumbers.value = next
}

/** A kind chosen empties the value; a number's fault leaves with its box. */
function choose(row: OptionRow, chosen: string): void {
  const kind = KINDS.find((one) => one === chosen)

  if (kind === undefined || kind === row.kind) {
    return
  }

  marked(row, false)
  change(withRow(row, { kind, value: emptyOf(kind) }))
}

function add(): void {
  const row: OptionRow = { key: nextKey(), name: '', kind: 'Text', value: undefined, added: true }

  held.value = [...held.value, row]
  focusAfter(`${rowId(row)}-name`)
}

function remove(row: OptionRow): void {
  marked(row, false)
  change(held.value.filter((one) => one.key !== row.key))
  focusAfter(`${props.id}-add`)
}

const said = computed(() => new Map(held.value.flatMap((row) => {
  const fault = nameFault(held.value, row, props.taken)

  return fault === null ? [] : [[`${row.key}/name`, fault] as const]
})))
const holder = useFaults((invalid) => emit('invalid', invalid))

/** The faults are those said now and the numbers that cannot be one: one of a row that is gone leaves with it. */
function report(): void {
  const now = new Set([...said.value.keys(), ...[...badNumbers.value].map((key) => `${key}/value`)])

  holder.keep((key) => now.has(key))
  for (const key of now) {
    holder.mark(key, true)
  }
}

watch([said, badNumbers], report)
onMounted(report)

/** The line under a row whose value differs from the version shown; none without that version, or for a name at fault. */
function lineOf(row: OptionRow): string | null {
  const stored = props.stored ?? null

  if (stored === null || props.versionNumber === undefined || row.name === '' || said.value.has(`${row.key}/name`)) {
    return null
  }

  return changedLine(row.name, props.versionNumber, has(stored, row.name) ? { set: true, value: stored[row.name] } : { set: false, value: undefined }, row.value)
}

/** Each option of the version shown that no row holds any more, said as it stands there. */
const removedLines = computed(() => {
  const stored = props.stored ?? null
  const number = props.versionNumber

  if (stored === null || number === undefined) {
    return []
  }

  return Object.keys(stored)
    .filter((name) => !props.taken.includes(name) && !held.value.some((row) => row.name === name))
    .map((name) => changedLine(name, number, { set: true, value: stored[name] }, undefined, true))
    .filter((line): line is string => line !== null)
})

const required = (row: OptionRow): boolean => !row.added && props.requires.includes(row.name)
const mustBe = computed(() => held.value.filter(required))
const others = computed(() => held.value.filter((row) => !required(row)))

// Ids by the row's own key, never by a name typed.
const rowId = (row: OptionRow): string => `${props.id}--option-${row.key}`
const nameOf = (row: OptionRow): string => (row.added ? `${rowId(row)}-name` : `${rowId(row)}-option`)
const valueField = (row: OptionRow, label: string): Field => ({ key: row.name, label, kind: row.kind === 'Number' ? 'number' : row.kind === 'Yes or no' ? 'toggle' : 'text' })
/** The sentence given for a row's option; none for a row a person added. */
const refusalOf = (row: OptionRow): string | null => (row.added || props.refusals === undefined || !has(props.refusals, row.name) ? null : props.refusals[row.name]!)
/** The ids that describe a row's value: its refusal and its changed line where it says them. */
const describedOf = (row: OptionRow): string => [refusalOf(row) === null ? '' : `${rowId(row)}-refusal`, lineOf(row) === null ? '' : `${rowId(row)}-changed`].filter((part) => part !== '').join(' ')
const typed = (event: Event): string => (event.target as HTMLInputElement).value

const unsaid = computed(
  () =>
    `Your application has not said what this ${props.whose}'s options are. Each is asked as what is stored: a text, a number, a yes or no, or a list of texts; one not stored yet is asked as a text until another kind is chosen.`,
)
const addedBy = computed(() => `An option the ${props.whose} does not ask for is added by its name, and the ${props.whose} itself says whether it knows it.`)
const sections = computed(() => [
  { heading: 'The options it must be given', rows: mustBe.value, id: `${props.id}-required`, drawn: mustBe.value.length > 0, adds: false },
  { heading: 'Others it is given', rows: others.value, id: `${props.id}-others`, drawn: others.value.length > 0 || props.validates, adds: props.validates },
])
/** The section the sentence of an undescribed owner stands in, under its rows: the first drawn; null where the owner described them. */
const unsaidIn = computed(() => (props.described === true ? null : (sections.value.find((section) => section.drawn)?.id ?? null)))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-3">
    <template v-for="section in sections" :key="section.id">
      <div v-if="section.drawn" role="group" :aria-labelledby="section.id" class="flex min-w-0 flex-col gap-2">
        <span :id="section.id" :class="groupHeadingClass">{{ section.heading }}</span>
        <div v-for="row in section.rows" :id="row.added || row.name === '' || linkId === undefined ? rowId(row) : linkId(row.name)" :key="row.key" role="group" :aria-labelledby="nameOf(row)" class="@container flex min-w-0 flex-col gap-2 rounded-lg border border-solid border-line px-3 py-2.5">
          <div class="grid min-w-0 grid-cols-1 items-start gap-2 @min-[22rem]:grid-cols-2">
            <div class="flex min-w-0 flex-col gap-1">
              <template v-if="row.added">
                <label :for="nameOf(row)" :class="labelClass">Option</label>
                <input
                  :id="nameOf(row)"
                  type="text"
                  :value="row.name"
                  :aria-invalid="said.has(`${row.key}/name`) ? 'true' : undefined"
                  :aria-describedby="said.has(`${row.key}/name`) ? `${nameOf(row)}-error` : undefined"
                  autocomplete="off"
                  spellcheck="false"
                  :class="[controlClass, borderOf(said.has(`${row.key}/name`)), 'font-mono']"
                  @input="change(withRow(row, { name: typed($event) }))"
                />
                <p v-if="said.has(`${row.key}/name`)" :id="`${nameOf(row)}-error`" :class="errorClass">
                  <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" :class="lineIconClass"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
                  <span class="min-w-0 [overflow-wrap:anywhere]">{{ said.get(`${row.key}/name`) }}</span>
                </p>
              </template>
              <template v-else>
                <span :id="`${rowId(row)}-option-label`" :class="labelClass">Option</span>
                <code :id="nameOf(row)" :aria-describedby="`${rowId(row)}-option-label`" class="min-w-0 py-1.5 font-mono text-[13px] leading-5 text-ink [overflow-wrap:anywhere]">{{ row.name }}</code>
              </template>
            </div>
            <div class="flex min-w-0 flex-col gap-1">
              <label :for="`${rowId(row)}-kind`" :class="labelClass">Asked as</label>
              <select :id="`${rowId(row)}-kind`" :value="row.kind ?? STORED" :class="[controlClass, borderOf(false)]" @change="choose(row, ($event.target as HTMLSelectElement).value)">
                <option v-if="row.kind === null" :value="STORED">As stored</option>
                <option v-for="one in KINDS" :key="one" :value="one">{{ one }}</option>
              </select>
            </div>
          </div>
          <div v-if="row.kind === null" class="flex min-w-0 flex-col gap-1">
            <span :id="`${rowId(row)}-value-label`" :class="labelClass">Value</span>
            <pre :aria-labelledby="`${rowId(row)}-value-label`" :aria-describedby="describedOf(row) || undefined" class="m-0 w-full whitespace-pre-wrap break-words rounded-lg border border-line bg-ground px-3 py-2.5 font-mono text-[13px] leading-5">{{ prettyJson(row.value) }}</pre>
          </div>
          <NumberField
            v-else-if="row.kind === 'Number'"
            :field="valueField(row, 'Value')"
            :value="row.value"
            :id="`${rowId(row)}-value`"
            :described-by="describedOf(row)"
            :refused="refusalOf(row) !== null"
            @update="change(withRow(row, { value: $event }))"
            @invalid="marked(row, $event)"
          />
          <ToggleField v-else-if="row.kind === 'Yes or no'" :field="valueField(row, 'Yes')" :value="row.value" :id="`${rowId(row)}-value`" :described-by="describedOf(row)" :refused="refusalOf(row) !== null" @update="change(withRow(row, { value: $event }))" />
          <div v-else-if="row.kind === 'List of texts'" class="flex min-w-0 flex-col gap-1">
            <span :class="labelClass">Value</span>
            <ValueRows :id="`${rowId(row)}-value`" :values="textsFrom(row.value) ?? []" :label="row.name === '' ? 'Value' : row.name" add="Add a text" :aria-describedby="describedOf(row) || undefined" @update="change(withRow(row, { value: $event }))" />
            <p v-if="(textsFrom(row.value) ?? []).length === 0" :class="[noteClass, 'text-muted']">{{ EMPTY_LIST }}</p>
          </div>
          <TextField v-else :field="valueField(row, 'Value')" :value="row.value" :id="`${rowId(row)}-value`" :described-by="describedOf(row)" :refused="refusalOf(row) !== null" @update="change(withRow(row, { value: $event }))" />
          <p v-if="refusalOf(row) !== null" :id="`${rowId(row)}-refusal`" :class="errorClass">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" :class="lineIconClass"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ refusalOf(row) }}</span>
          </p>
          <p v-if="lineOf(row) !== null" :id="`${rowId(row)}-changed`" :class="[noteClass, 'flex items-start gap-1.5 text-warn-ink']">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ lineOf(row) }}</span>
          </p>
          <div v-if="!required(row)">
            <button type="button" :class="wideButtonClass" @click="remove(row)">Remove {{ row.name === '' ? 'this option' : row.name }}</button>
          </div>
        </div>
        <p v-if="section.id === unsaidIn" :class="[noteClass, 'text-muted']">{{ unsaid }}</p>
        <template v-if="section.adds">
          <p :class="[noteClass, 'text-muted']">{{ addedBy }}</p>
          <div>
            <button :id="`${id}-add`" type="button" :class="wideButtonClass" @click="add">Add an option</button>
          </div>
        </template>
      </div>
    </template>
    <p v-if="!described && unsaidIn === null" :class="[noteClass, 'text-muted']">{{ unsaid }}</p>
    <p v-for="removedLine in removedLines" :key="removedLine" :class="[noteClass, 'flex items-start gap-1.5 text-warn-ink']">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ removedLine }}</span>
    </p>
  </div>
</template>
