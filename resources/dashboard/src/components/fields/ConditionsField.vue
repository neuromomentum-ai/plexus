<script setup lang="ts">
import { computed } from 'vue'
import type { PanelSource } from '../../startFields'
import type { Field, TypedName } from '../../types'
import { kindFor, kindOf, type Compared, type Kind } from '../../values/cases'
import { compares, conditionsFrom, conditionsToStore, IS, IS_WORDS, isText, type ConditionRow, type FieldKind, type Is } from '../../values/conditions'
import ComparedRows from './ComparedRows.vue'
import ComparedValue from './ComparedValue.vue'
import { neverEqualLines, noTextLines, rowLines } from './compared'
import FieldGroup from './FieldGroup.vue'
import { typeName } from './inputFields'
import { useKeyedRows, type KeyedRow } from './keyedRows'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass, fieldSubheadClass, noteClass, rowButtonClass, rowButtonOffClass } from './style'
import { focusAfter } from '../../navigation'
import { wrapClass } from '../../style'
import ErrorLine from '../ErrorLine.vue'

/**
 * The conditions of a trigger that listens, a row a condition, all of which must hold. Nothing is sent until a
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
  /** The record, the event or the mailbox the trigger has chosen, where it is registered, or the flow; `kept` what an event's newest kept start names. */
  source: PanelSource | null
  kept?: TypedName[]
  problems: string[]
  readOnly?: boolean
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

/** The most conditions and the most values of "is one of" the server takes. */
const MOST = 10
const MOST_IN = 50
/** The longest name of a field the server compares. */
const LONGEST = 64

const KINDS: { value: FieldKind; label: string }[] = [
  { value: 'string', label: 'Text' },
  { value: 'number', label: 'Number' },
  { value: 'boolean', label: 'Yes or no' },
  { value: 'null', label: 'Nothing' },
]
type Row = KeyedRow<ConditionRow>

const first = props.value === undefined ? [] : conditionsFrom(props.value)
const { rows, stored, restart, newRow, edit, mark, change: changeCondition, noValue, remove, controlId } = useKeyedRows(props.id, first, conditionsToStore, (): ConditionRow => ({ field: '', is: 'equals', value: '', values: [], none: true }), (value) => emit('update', value), (invalid) => emit('invalid', invalid))
/** The conditions read only, read again from `value` whenever it changes, as nothing here edits them. */
const read = computed(() => conditionsFrom(props.value) ?? [])

/** A flow trigger compares the fields it ticks and no other, so a field is always chosen. */
const ofFlow = computed(() => props.trigger === 'trigger.flow')

/**
 * The fields offered: the record's or the mailbox's, or those the event's registration names, else those its newest kept start names, or
 * the ticked ones of a flow that can be compared.
 */
const named = computed((): TypedName[] => {
  if (props.source === null) {
    return []
  }

  if (props.source.kind === 'flow') {
    return props.source.named.filter((one): one is TypedName => one.type !== 'group' && one.name.length <= LONGEST)
  }

  return props.source.kind === 'event' && props.source.named.length === 0 ? (props.kept ?? []) : props.source.named
})
const typedOf = (field: string): TypedName | null => named.value.find((one) => one.name === field) ?? null
const fixedOf = (one: Row): Kind | null => kindFor(typedOf(one.row.field))
/** The ways the choice offers a row: those the trigger and its field take, and the one a stored condition has. */
const isOf = (one: Row): Is[] => {
  const offered = compares(props.trigger, props.on, fixedOf(one))

  return IS.filter((is) => offered.includes(is) || is === one.row.is)
}

const single = (is: Is): boolean => is === 'equals' || is === 'not_equals' || isText(is)

/** Another field chosen: a compared value nobody touched is drawn again for the field's type. */
function chosen(one: Row, field: string): void {
  const kind = kindFor(typedOf(field))
  // A field that does not take the row's text word turns it to "is".
  const way: Partial<ConditionRow> = isText(one.row.is) && !compares(props.trigger, props.on, kind).includes(one.row.is) ? { is: 'equals' } : {}

  if (!one.fresh) {
    changeCondition(one.key, { field, ...way })

    return
  }

  changeCondition(one.key, { field, ...way, value: kind === 'string' || kind === null ? '' : one.row.value, values: [], none: true }, { drawn: undefined, epoch: one.epoch + 1, bad: false })
}

/**
 * Another way of comparing: a value carried between "is", "is not" and "is one of", a text alone into the two text
 * words, the others drawn new. "is one of" gives its first value only while every value holds one, and never an empty text.
 */
function compared(one: Row, is: Is): void {
  const { row } = one

  if (single(is) && single(row.is) && (!isText(is) || isText(row.is))) {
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

  const held = one.bad || (row.is !== 'in' && row.none === true) || row.is === 'changed' ? undefined : row.is === 'in' ? row.values[0] : row.value
  const carried = held === '' || (isText(is) && typeof held !== 'string') ? undefined : held

  changeCondition(one.key, { is, value: carried === undefined ? '' : carried, values: [], none: carried === undefined }, { drawn: carried, epoch: one.epoch + 1, bad: false })
}

/** No row can be added: there are as many as the server takes, or a flow trigger has no field to compare. */
const shut = computed(() => rows.value.length >= MOST || (ofFlow.value && named.value.length === 0))

function add(): void {
  if (shut.value) {
    return
  }

  const row = newRow()

  edit([...rows.value, row])
  focusAfter(controlId(row, 'field'))
}

const nameOf = (one: Row): string => (one.row.field === '' ? 'this condition' : one.row.field)

/** The fields a row's choice offers: those named, and a stored one they do not name in its place. */
const fieldsOf = (one: Row): { name: string; label: string }[] => {
  const untyped = props.source?.kind === 'flow' && props.source.reading
  const options = named.value.map((typed) => ({ name: typed.name, label: untyped ? typed.name : `${typed.name} (${typeName(typed.type, typed.list)})` }))

  return one.row.field === '' || typedOf(one.row.field) !== null ? options : [{ name: one.row.field, label: one.row.field }, ...options]
}

/** The server's sentences of a condition as its row says them: without the number, and ended by a full stop. */
const conditionLines = (index: number): string[] =>
  rowLines(props.problems, 'condition', index).map((line) => `${line.replace(/^condition \d+(: )?/, (_, colon?: string) => (colon === undefined ? 'The condition' : ''))}.`)

/**
 * The notes of a row: under a text word, that a field of a known type other than text never meets it; else each value
 * the field's type can never equal. None while a control holds no value, for a field nothing names, or for null.
 */
function neverLines(one: Row): string[] {
  const typed = typedOf(one.row.field)

  if (one.bad || typed === null) {
    return []
  }

  const held = one.row.is === 'in' ? one.row.values : one.row.is === 'changed' || one.row.none === true ? [] : [one.row.value]

  if (isText(one.row.is)) {
    return held.every((value) => value === '') ? [] : noTextLines(one.row.field, typed)
  }

  return neverEqualLines(one.row.field, typed, held)
}

/** What a stored condition is compared with, in words: each value with its kind, null as "Nothing". */
function comparedWords(row: ConditionRow): { value: string | null; kind: string }[] {
  const words = (value: Compared | null): { value: string | null; kind: string } =>
    value === null ? { value: null, kind: 'Nothing' } : { value: typeof value === 'boolean' ? (value ? 'Yes' : 'No') : String(value), kind: typeName(kindOf(value)!) }

  return row.is === 'in' ? row.values.map(words) : row.is === 'changed' || row.none === true ? [] : [words(row.value)]
}

</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="problems.filter((problem) => /^(when|condition) /.test(problem))" @restart="restart" />

  <ol v-else-if="readOnly" role="list" :aria-label="field.label" class="m-0 flex list-none flex-col gap-2 p-0 text-[13px] leading-[18px]">
    <li v-for="(row, at) in read" :key="at" class="rounded-lg border border-solid border-line px-3 py-2" :class="wrapClass">
      <span class="font-mono">{{ row.field }}</span>{{ ' ' }}{{ IS_WORDS[row.is] }}<template v-for="(part, p) in comparedWords(row)" :key="p"
        >{{ p === 0 ? ' ' : ', ' }}<span v-if="part.value === null" class="text-muted">{{ part.kind }}</span
        ><template v-else><span class="font-mono">{{ part.value }}</span><span class="text-muted"> ({{ part.kind }})</span></template></template
      >
    </li>
  </ol>

  <FieldGroup v-else :id="id" :label="field.label" :described-by="describedBy" :help="help">
    <fieldset v-for="(one, index) in rows" :key="one.key" class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
      <legend class="max-w-full px-1 font-mono text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]">
        <template v-if="one.row.field !== ''">{{ one.row.field }}</template><span v-else class="font-sans">New condition</span>
      </legend>
      <div class="flex min-w-0 flex-col gap-2">
        <ErrorLine v-for="line in conditionLines(index)" :key="line" role="alert">{{ line }}</ErrorLine>

        <div class="flex min-w-0 flex-col gap-1">
          <label :for="controlId(one, 'field')" :class="fieldSubheadClass">Field</label>
          <select
            v-if="ofFlow || named.length > 0"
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
            :maxlength="LONGEST"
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
          v-if="single(one.row.is)"
          :key="`${one.key}-${one.epoch}`"
          :id="controlId(one, 'value')"
          label="What it is compared with"
          kind-label="Kind of the compared value"
          :value="one.drawn"
          :kinds="KINDS"
          :fixed="isText(one.row.is) ? 'string' : fixedOf(one)"
          :needs-text="isText(one.row.is)"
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
          <button type="button" :aria-label="`Remove ${nameOf(one)}`" :class="rowButtonClass" @click="remove(index)">Remove</button>
        </div>
      </div>
    </fieldset>

    <div>
      <button :id="`${id}-add`" type="button" :aria-disabled="shut ? 'true' : undefined" :class="shut ? rowButtonOffClass : rowButtonClass" @click="add">Add a condition</button>
    </div>
  </FieldGroup>
</template>
