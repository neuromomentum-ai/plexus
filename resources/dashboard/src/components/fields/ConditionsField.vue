<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import type { StartSource } from '../../startFields'
import type { Field, TypedName } from '../../types'
import { kindFor, kindOf, neverEqual, type Compared, type Kind } from '../../values/cases'
import { compares, conditionsFrom, conditionsToStore, IS, type ConditionRow, type FieldKind, type Is } from '../../values/conditions'
import ComparedRows from './ComparedRows.vue'
import ComparedValue from './ComparedValue.vue'
import { typeInSentence, typeName } from './inputFields'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass, errorClass, labelClass, noteClass } from './style'

/**
 * A record's or an event's trigger's conditions, a row a condition, all of which must hold. Nothing is sent until a
 * row is changed; a stored value rows cannot draw is shown as stored. `readOnly` draws each condition as words.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  help: string | null
  /** The node's type, and the events a record trigger listens to: "changed" is offered only where they list updated. */
  trigger: string
  on: string[]
  /** The record or the event the trigger has chosen, where it is registered; `kept` what its newest kept start names. */
  source: StartSource | null
  kept?: TypedName[]
  problems: string[]
  readOnly?: boolean
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

/** The most conditions and the most values of "is one of" the server takes. */
const MOST = 10
const MOST_IN = 50

const IS_WORDS: Record<Is, string> = { equals: 'is', not_equals: 'is not', in: 'is one of', changed: 'changed' }
const KINDS: { value: FieldKind; label: string }[] = [
  { value: 'string', label: 'Text' },
  { value: 'number', label: 'Number' },
  { value: 'boolean', label: 'Yes or no' },
  { value: 'null', label: 'Nothing' },
]
const KIND_WORDS: Record<Kind, string> = { string: 'Text', number: 'Number', boolean: 'Yes or no' }
/** A value the type can never equal, in words: its kind, or the value itself, a fraction where the type is whole. */
const neverWords = (given: { type: string }, value: Compared): string => (kindOf(value) === kindFor(given) ? String(value) : typeInSentence(kindOf(value)!))

/**
 * A condition as the page holds it. `drawn` is the value its compared controls were drawn with, made again when
 * `epoch` changes (undefined for a new one and one of no value); `bad` holds that one of them holds no value; `fresh`
 * that it was never touched.
 */
interface Row {
  key: number
  row: ConditionRow
  drawn: Compared | null | undefined
  epoch: number
  bad: boolean
  fresh: boolean
}

let keys = 0
const rowOf = (row: ConditionRow, fresh = false): Row => ({ key: keys++, row, drawn: fresh || row.none === true ? undefined : row.value, epoch: 0, bad: false, fresh: fresh || row.none === true })

const first = props.value === undefined ? [] : conditionsFrom(props.value)
const rows = ref<Row[]>((first ?? []).map((row) => rowOf(row)))
const stored = ref(first === null)
/** The conditions read only, read again from `value` whenever it changes, as nothing here edits them. */
const read = computed(() => conditionsFrom(props.value) ?? [])

/** The fields offered: the record's, or those the event's registration names, else those its newest kept start names. */
const named = computed((): TypedName[] => {
  if (props.source === null) {
    return []
  }

  return props.source.kind === 'event' && props.source.named.length === 0 ? (props.kept ?? []) : props.source.named
})
const typedOf = (field: string): TypedName | null => named.value.find((one) => one.name === field) ?? null
const fixedOf = (one: Row): Kind | null => kindFor(typedOf(one.row.field))
const offered = computed(() => compares(props.trigger === 'trigger.record' ? 'trigger.record' : 'trigger.event', props.on))
/** The ways the choice offers a row: those the trigger takes, and the one a stored condition has. */
const isOf = (one: Row): Is[] => IS.filter((is) => offered.value.includes(is) || is === one.row.is)

const single = (is: Is): boolean => is === 'equals' || is === 'not_equals'

let reported = false

function report(): void {
  const bad = rows.value.some((one) => one.bad)

  if (bad !== reported) {
    reported = bad
    emit('invalid', bad)
  }
}

function edit(next: Row[]): void {
  rows.value = next
  report()
  emit('update', conditionsToStore(next.map((one) => one.row)))
}

/** A compared control that holds no value, or holds one again: said here, and written by `noValue` or an update. */
function mark(key: number, bad: boolean): void {
  rows.value = rows.value.map((one) => (one.key === key ? { ...one, bad } : one))
  report()
}

const changeCondition = (key: number, part: Partial<ConditionRow>, more: Partial<Row> = {}): void =>
  edit(rows.value.map((one) => (one.key === key ? { ...one, ...more, row: { ...one.row, ...part } } : one)))

/** The compared control holds no value: the condition is written with no way of comparing. */
function noValue(one: Row): void {
  if (one.row.none !== true) {
    changeCondition(one.key, { none: true })
  }
}

/** Another field chosen: a compared value nobody touched is drawn again for the field's type. */
function chosen(one: Row, field: string): void {
  if (!one.fresh) {
    changeCondition(one.key, { field })

    return
  }

  const kind = kindFor(typedOf(field))

  changeCondition(one.key, { field, value: kind === 'string' || kind === null ? '' : one.row.value, values: [], none: true }, { drawn: undefined, epoch: one.epoch + 1, bad: false })
}

/**
 * Another way of comparing: a value carried between "is", "is not" and "is one of", the others drawn new. "is one of"
 * gives its first value only while every value holds one, and never an empty text.
 */
function compared(one: Row, is: Is): void {
  const { row } = one

  if (single(is) && single(row.is)) {
    changeCondition(one.key, { is })

    return
  }

  if (is === 'changed') {
    changeCondition(one.key, { is, value: null, values: [], none: false }, { drawn: undefined, epoch: one.epoch + 1, bad: false })

    return
  }

  if (is === 'in') {
    changeCondition(one.key, { is, values: single(row.is) && !one.bad && row.none !== true ? [row.value] : [], none: false }, { epoch: one.epoch + 1, bad: false })

    return
  }

  const carried = row.is === 'in' && !one.bad && row.values.length > 0 && row.values[0] !== '' ? row.values[0] : undefined

  changeCondition(one.key, { is, value: carried === undefined ? '' : carried, values: [], none: carried === undefined }, { drawn: carried, epoch: one.epoch + 1, bad: false })
}

function remove(index: number): void {
  edit(rows.value.filter((_, at) => at !== index))
  focusAfter(`${props.id}-add`)
}

const full = (): boolean => rows.value.length >= MOST

function add(): void {
  if (full()) {
    return
  }

  const row = rowOf({ field: '', is: 'equals', value: '', values: [], none: true }, true)

  edit([...rows.value, row])
  focusAfter(controlId(row, 'field'))
}

/** The stored value rows cannot draw is taken out in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  edit([])
  focusAfter(`${props.id}-add`)
}

function focusAfter(id: string): void {
  void nextTick(() => document.getElementById(id)?.focus())
}

const controlId = (one: Row, part: string): string => `${props.id}-${one.key}-${part}`
const nameOf = (one: Row): string => (one.row.field === '' ? 'this condition' : one.row.field)

/** The fields a row's choice offers: those named, and a stored one they do not name in its place. */
const fieldsOf = (one: Row): { name: string; label: string }[] => {
  const options = named.value.map((typed) => ({ name: typed.name, label: `${typed.name} (${typeName(typed.type, typed.list)})` }))

  return one.row.field === '' || typedOf(one.row.field) !== null ? options : [{ name: one.row.field, label: one.row.field }, ...options]
}

/** The server's sentences of condition n, matched by its number followed by a space or a colon. */
const conditionLines = (index: number): string[] => props.problems.filter((problem) => /^condition (\d+)(?=[ :])/.exec(problem)?.[1] === String(index + 1))

/**
 * A note for each compared value the field's type can never equal; none while a control holds no value, for a
 * field nothing names, or for null, which a field of any type may hold.
 */
function neverLines(one: Row): string[] {
  const typed = typedOf(one.row.field)

  if (one.bad || typed === null) {
    return []
  }

  const held = one.row.is === 'in' ? one.row.values : one.row.is === 'changed' || one.row.none === true ? [] : [one.row.value]
  const lines = held
    .filter((value): value is Compared => kindOf(value) !== null && neverEqual(typed, value as Compared))
    .map((value) => `${one.row.field} is ${typeInSentence(typed.type, typed.list)}, and is never equal to ${neverWords(typed, value)}.`)

  return [...new Set(lines)]
}

/** What a stored condition is compared with, in words: each value with its kind, null as "Nothing". */
function comparedWords(row: ConditionRow): { value: string | null; kind: string }[] {
  const words = (value: Compared | null): { value: string | null; kind: string } =>
    value === null ? { value: null, kind: 'Nothing' } : { value: typeof value === 'boolean' ? (value ? 'Yes' : 'No') : String(value), kind: KIND_WORDS[kindOf(value)!] }

  return row.is === 'in' ? row.values.map(words) : row.is === 'changed' || row.none === true ? [] : [words(row.value)]
}

const labelId = `${props.id}-label`
const helpId = `${props.id}-help`

const button = 'h-7 flex-none rounded-md border border-solid border-line-strong px-2 text-[12px] font-medium leading-4'
const live = `${button} cursor-pointer bg-surface text-ink`
const inert = `${button} cursor-not-allowed bg-badge text-muted`
const small = 'text-[13px] font-semibold leading-[18px] text-muted'
</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="problems.filter((problem) => /^(when|condition) /.test(problem))" @restart="restart" />

  <ol v-else-if="readOnly" role="list" :aria-label="field.label" class="m-0 flex list-none flex-col gap-2 p-0 text-[13px] leading-[18px]">
    <li v-for="(row, at) in read" :key="at" class="min-w-0 rounded-lg border border-solid border-line px-3 py-2 [overflow-wrap:anywhere]">
      <span class="font-mono">{{ row.field }}</span>{{ ' ' }}{{ IS_WORDS[row.is] }}<template v-for="(part, p) in comparedWords(row)" :key="p"
        >{{ p === 0 ? ' ' : ', ' }}<span v-if="part.value === null" class="text-muted">{{ part.kind }}</span
        ><template v-else><span class="font-mono">{{ part.value }}</span><span class="text-muted"> ({{ part.kind }})</span></template></template
      >
    </li>
  </ol>

  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-2">
    <span :id="labelId" :class="labelClass">{{ field.label }}</span>
    <p v-if="help !== null" :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>

    <fieldset v-for="(one, index) in rows" :key="one.key" class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
      <legend class="max-w-full px-1 font-mono text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]">
        <template v-if="one.row.field !== ''">{{ one.row.field }}</template><span v-else class="font-sans">New condition</span>
      </legend>
      <div class="flex min-w-0 flex-col gap-2">
        <p v-for="line in conditionLines(index)" :key="line" role="alert" :class="errorClass">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
        </p>

        <div class="flex min-w-0 flex-col gap-1">
          <label :for="controlId(one, 'field')" :class="small">Field</label>
          <select
            v-if="named.length > 0"
            :id="controlId(one, 'field')"
            :class="[controlClass, borderOf(false), 'cursor-pointer font-mono text-[13px]']"
            @change="chosen(one, ($event.target as HTMLSelectElement).value)"
          >
            <option v-if="one.row.field === ''" value="" selected>Choose</option>
            <option v-for="option in fieldsOf(one)" :key="option.name" :value="option.name" :selected="option.name === one.row.field">{{ option.label }}</option>
          </select>
          <input
            v-else
            :id="controlId(one, 'field')"
            type="text"
            :value="one.row.field"
            maxlength="64"
            spellcheck="false"
            autocomplete="off"
            autocapitalize="off"
            :class="[controlClass, borderOf(false), 'font-mono text-[13px]']"
            @input="changeCondition(one.key, { field: ($event.target as HTMLInputElement).value })"
          />
        </div>

        <select
          :id="controlId(one, 'is')"
          aria-label="How it is compared"
          :class="[controlClass, borderOf(false), 'cursor-pointer text-[13px]']"
          @change="compared(one, ($event.target as HTMLSelectElement).value as Is)"
        >
          <option v-for="is in isOf(one)" :key="is" :value="is" :selected="is === one.row.is">{{ IS_WORDS[is] }}</option>
        </select>

        <ComparedValue
          v-if="one.row.is === 'equals' || one.row.is === 'not_equals'"
          :key="`${one.key}-${one.epoch}`"
          :id="controlId(one, 'value')"
          label="What it is compared with"
          kind-label="Kind of the compared value"
          :value="one.drawn"
          :kinds="KINDS"
          :fixed="fixedOf(one)"
          @update="changeCondition(one.key, { value: $event, none: false }, { bad: false, fresh: false })"
          @none="noValue(one)"
          @invalid="mark(one.key, $event)"
        />
        <ComparedRows
          v-else-if="one.row.is === 'in'"
          :key="`${one.key}-${one.epoch}`"
          :id="controlId(one, 'in')"
          label="is one of"
          :values="one.row.values"
          :kinds="KINDS"
          :fixed="fixedOf(one)"
          :most="MOST_IN"
          @update="changeCondition(one.key, { values: $event }, { fresh: false })"
          @invalid="mark(one.key, $event)"
        />

        <p v-for="line in neverLines(one)" :key="line" :class="[noteClass, 'text-muted']">{{ line }}</p>

        <div>
          <button type="button" :aria-label="`Remove ${nameOf(one)}`" :class="live" @click="remove(index)">Remove</button>
        </div>
      </div>
    </fieldset>

    <div>
      <button :id="`${id}-add`" type="button" :aria-disabled="full() ? 'true' : undefined" :class="full() ? inert : live" @click="add">Add a condition</button>
    </div>
  </div>
</template>
