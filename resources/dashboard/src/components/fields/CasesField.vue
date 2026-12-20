<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Field, TypedName } from '../../types'
import { casesFrom, casesToStore, COMPARES, comparesFor, kindFor, kindOf, neverEqual, type CaseRow, type Compare, type Compared, type Kind } from '../../values/cases'
import { said } from '../../values/editor'
import { sourcesFor, type Offered } from '../../values/offered'
import { inWords, pathWords } from '../../values/path'
import ComparedRows from './ComparedRows.vue'
import ComparedValue from './ComparedValue.vue'
import { typeInSentence } from './inputFields'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass, errorClass, labelClass, noteClass } from './style'
import ValueChoice from './ValueChoice.vue'

/**
 * A condition's cases, a row a case in the order they are tried. Nothing is sent until a row is changed, and then the
 * cases are written as a list; a stored value rows cannot draw is shown as stored. `readOnly` draws each case as words.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  help: string | null
  changed: string | null
  graph: Graph
  problems: string[]
  kept?: TypedName[]
  readOnly?: boolean
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

const COMPARE_WORDS: Record<Compare, string> = { equals: 'is', in: 'is one of', matches: 'matches the pattern', exists: 'is there', missing: 'is not there' }
const KINDS: { value: Kind; label: string }[] = [
  { value: 'string', label: 'Text' },
  { value: 'number', label: 'Number' },
  { value: 'boolean', label: 'Yes or no' },
]
const KIND_WORDS: Record<Kind, string> = { string: 'Text', number: 'Number', boolean: 'Yes or no' }
/** A value the type can never equal, in words: its kind, or the value itself, a fraction where the type is whole. */
const neverWords = (given: { type: string }, value: Compared): string => (kindOf(value) === kindFor(given) ? String(value) : typeInSentence(kindOf(value)!))

/**
 * A case as the page holds it. `drawn` is the value its compared controls were drawn with, made again when `epoch`
 * changes, undefined for a case of no value; `bad` holds that one of them holds no value; `fresh` that its compared
 * value was never touched.
 */
interface Row {
  key: number
  row: CaseRow
  drawn: Compared | undefined
  epoch: number
  bad: boolean
  fresh: boolean
}

let keys = 0
const rowOf = (row: CaseRow, fresh = false): Row => ({ key: keys++, row, drawn: row.none === true ? undefined : row.value, epoch: 0, bad: false, fresh: fresh || row.none === true })

const first = props.value === undefined ? [] : casesFrom(props.value)
const rows = ref<Row[]>((first ?? []).map((row) => rowOf(row)))
const stored = ref(first === null)
/** The cases read only, read again from `value` whenever it changes, as nothing here edits them. */
const read = computed((): Row[] => (casesFrom(props.value) ?? []).map((row, at) => ({ key: at, row, drawn: row.value, epoch: 0, bad: false, fresh: false })))

const sources = computed(() => sourcesFor(props.graph, props.nodeId, props.kept ?? []))
const offered = computed(() => new Map(sources.value.flatMap((source) => source.rows).map((row): [string, Offered] => [row.path, row])))
const givenOf = (path: string): Offered | null => offered.value.get(path) ?? null
const node = computed(() => props.graph.nodes.find((one) => one.id === props.nodeId) ?? null)
const stateOf = (path: string) => node.value?.states?.[path] ?? (offered.value.has(path) ? 'known' : null)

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
  emit('update', casesToStore(next.map((one) => one.row)))
}

/** A compared control that holds no value, or holds one again: said here, and written by `noValue` or an update. */
function mark(key: number, bad: boolean): void {
  rows.value = rows.value.map((one) => (one.key === key ? { ...one, bad } : one))
  report()
}

const changeCase = (key: number, part: Partial<CaseRow>, more: Partial<Row> = {}): void =>
  edit(rows.value.map((one) => (one.key === key ? { ...one, ...more, row: { ...one.row, ...part } } : one)))

/** The compared control holds no value: the case is written with no way of comparing. */
function noValue(one: Row): void {
  if (one.row.none !== true) {
    changeCase(one.key, { none: true })
  }
}

/** Another value chosen: a compared value nobody touched is drawn again for its type, and a way it cannot take goes. */
function chosen(one: Row, path: string): void {
  if (!one.fresh) {
    changeCase(one.key, { path })

    return
  }

  const given = givenOf(path)
  const compares = comparesFor(given)
  const compare = compares.includes(one.row.compare) ? one.row.compare : compares[0]!

  changeCase(one.key, { path, compare, value: kindFor(given) === 'string' || kindFor(given) === null ? '' : one.row.value, none: true }, { drawn: undefined, epoch: one.epoch + 1, bad: false })
}

/**
 * Another way of comparing: a value carried between "is" and "is one of", the others drawn new. "is one of" gives its
 * first value only while every value holds one, and never an empty text.
 */
function compared(one: Row, compare: Compare): void {
  const { row } = one
  const value = compare === 'equals' && row.compare === 'in' && !one.bad && row.values.length > 0 && row.values[0] !== '' ? row.values[0]! : undefined
  const values = compare === 'in' && row.compare === 'equals' && !one.bad && row.none !== true ? [row.value] : []

  changeCase(one.key, { compare, value: value ?? '', values, none: value === undefined }, { drawn: value, epoch: one.epoch + 1, bad: false })
}

function move(index: number, by: -1 | 1): void {
  const target = index + by

  if (target < 0 || target >= rows.value.length) {
    return
  }

  const next = [...rows.value]
  const row = next[index]!

  ;[next[index], next[target]] = [next[target]!, row]
  edit(next)
  focusAfter(controlId(row, by === -1 ? 'up' : 'down'))
}

function remove(index: number): void {
  edit(rows.value.filter((_, at) => at !== index))
  focusAfter(`${props.id}-add`)
}

function add(): void {
  const row = rowOf({ port: '', path: '', compare: 'equals', value: '', values: [], pattern: '', more: {}, none: true }, true)

  edit([...rows.value, row])
  focusAfter(controlId(row, 'port'))
}

/** The stored value rows cannot draw is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  edit([])
  focusAfter(`${props.id}-add`)
}

function focusAfter(id: string): void {
  void nextTick(() => document.getElementById(id)?.focus())
}

const controlId = (one: Row, part: string): string => `${props.id}-${one.key}-${part}`
const named = (one: Row): string => (one.row.port === '' ? 'this case' : one.row.port)

/** The ways the choice offers: those of the value's type, and the one a stored case has. */
const comparesOf = (one: Row): Compare[] => {
  const offer = comparesFor(givenOf(one.row.path))

  return COMPARES.filter((compare) => offer.includes(compare) || compare === one.row.compare)
}

/** The server's sentences of case n, matched by its number followed by a space or a colon. */
const caseLines = (index: number): string[] => props.problems.filter((problem) => /^case (\d+)(?=[ :])/.exec(problem)?.[1] === String(index + 1))
/** The sentences of a gone path the case reads, said of its "When" with the path in words. */
const whenLines = (one: Row): string[] =>
  props.problems.filter((problem) => one.row.path !== '' && /^reads (\S+), and /.exec(problem)?.[1] === one.row.path).map((problem) => `When ${inWords(problem)}`)

/** A note for each compared value the type can never equal, once each; none while a control holds no value. */
function neverLines(one: Row): string[] {
  if (one.bad) {
    return []
  }

  const given = givenOf(one.row.path)

  if (given === null) {
    return []
  }

  const held = one.row.compare === 'equals' ? (one.row.none === true ? [] : [one.row.value]) : one.row.compare === 'in' ? one.row.values : []
  const lines = held
    .filter((value) => neverEqual(given, value))
    .map((value) => `${pathWords(one.row.path)} is ${typeInSentence(given.type, given.list)}, and is never equal to ${neverWords(given, value)}.`)

  return [...new Set(lines)]
}

/** What a stored case is compared with, in words: each value with its kind (an empty text as ""), or the pattern. */
function comparedWords(one: Row): { value: string; kind: string | null }[] {
  const words = (value: Compared): { value: string; kind: string } => ({ value: typeof value === 'boolean' ? (value ? 'Yes' : 'No') : value === '' ? '""' : String(value), kind: KIND_WORDS[kindOf(value)!] })
  const { row } = one

  return row.compare === 'equals' ? (row.none === true ? [] : [words(row.value)]) : row.compare === 'in' ? row.values.map(words) : row.compare === 'matches' ? [{ value: row.pattern, kind: null }] : []
}

const labelId = `${props.id}-label`
const helpId = `${props.id}-help`

const button = 'h-7 flex-none rounded-md border border-solid border-line-strong px-2 text-[12px] font-medium leading-4'
const live = `${button} cursor-pointer bg-surface text-ink`
const inert = `${button} cursor-not-allowed bg-badge text-muted`
const small = 'text-[13px] font-semibold leading-[18px] text-muted'
</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="problems.filter((problem) => /^cases? /.test(problem))" @restart="restart" />

  <ol v-else-if="readOnly" role="list" :aria-label="field.label" class="m-0 flex list-none flex-col gap-2 p-0 text-[13px] leading-[18px]">
    <li v-for="one in read" :key="one.key" class="flex min-w-0 flex-col gap-0.5 rounded-lg border border-solid border-line px-3 py-2">
      <span class="min-w-0 [overflow-wrap:anywhere]"><span class="text-muted">Leaves by</span> <span class="font-mono">{{ one.row.port }}</span></span>
      <!-- A space between the lines, which their layout does not draw, so the case reads as words as one text. -->
      {{ ' ' }}
      <span class="min-w-0 [overflow-wrap:anywhere]"
        ><span class="text-muted">When</span>{{ ' ' }}<span :class="stateOf(one.row.path) === null ? 'cm-piece' : `cm-piece cm-piece-${stateOf(one.row.path)}`" :data-path="one.row.path"
          ><span aria-hidden="true">{{ pathWords(one.row.path) }}</span><span class="sr-only">{{ said({ words: pathWords(one.row.path), state: stateOf(one.row.path) }) }}</span></span
        >{{ ' ' }}{{ COMPARE_WORDS[one.row.compare] }}<template v-for="(part, p) in comparedWords(one)" :key="p"
          >{{ p === 0 ? ' ' : ', ' }}<span class="font-mono">{{ part.value }}</span><span v-if="part.kind !== null" class="text-muted"> ({{ part.kind }})</span></template
        ></span
      >
      <p v-for="line in neverLines(one)" :key="line" :class="[noteClass, 'text-muted']">{{ line }}</p>
    </li>
  </ol>

  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-2">
    <span :id="labelId" :class="labelClass">{{ field.label }}</span>
    <p v-if="help !== null" :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>

    <fieldset v-for="(one, index) in rows" :key="one.key" class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
      <legend class="max-w-full px-1 font-mono text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]">
        <template v-if="one.row.port !== ''">{{ one.row.port }}</template><span v-else class="font-sans">New case</span>
      </legend>
      <div class="flex min-w-0 flex-col gap-2">
        <p v-for="line in caseLines(index)" :key="line" role="alert" :class="errorClass">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
        </p>

        <div class="flex min-w-0 flex-col gap-1">
          <label :for="controlId(one, 'port')" :class="small">Leaves by</label>
          <input
            :id="controlId(one, 'port')"
            type="text"
            :value="one.row.port"
            spellcheck="false"
            autocomplete="off"
            autocapitalize="off"
            :class="[controlClass, borderOf(false), 'font-mono text-[13px]']"
            @input="changeCase(one.key, { port: ($event.target as HTMLInputElement).value })"
          />
        </div>

        <div class="flex min-w-0 flex-col gap-1">
          <span :id="`${controlId(one, 'when')}-label`" :class="small">When</span>
          <ValueChoice
            :id="controlId(one, 'when')"
            :path="one.row.path"
            :graph="graph"
            :node="nodeId"
            :kept="kept"
            :described-by="whenLines(one).length > 0 ? controlId(one, 'gone') : ''"
            :refused="whenLines(one).length > 0"
            @update="chosen(one, $event)"
          />
          <div v-if="whenLines(one).length > 0" :id="controlId(one, 'gone')" class="flex min-w-0 flex-col gap-1">
            <p v-for="line in whenLines(one)" :key="line" :class="errorClass">
              <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
              <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
            </p>
          </div>
        </div>

        <select
          :id="controlId(one, 'compare')"
          aria-label="How it is compared"
          :class="[controlClass, borderOf(false), 'cursor-pointer text-[13px]']"
          @change="compared(one, ($event.target as HTMLSelectElement).value as Compare)"
        >
          <option v-for="compare in comparesOf(one)" :key="compare" :value="compare" :selected="compare === one.row.compare">{{ COMPARE_WORDS[compare] }}</option>
        </select>

        <ComparedValue
          v-if="one.row.compare === 'equals'"
          :key="`${one.key}-${one.epoch}`"
          :id="controlId(one, 'equals')"
          label="What it is compared with"
          kind-label="Kind of the compared value"
          :value="one.drawn"
          :kinds="KINDS"
          :fixed="kindFor(givenOf(one.row.path))"
          @update="changeCase(one.key, { value: $event as Compared, none: false }, { bad: false, fresh: false })"
          @none="noValue(one)"
          @invalid="mark(one.key, $event)"
        />
        <ComparedRows
          v-else-if="one.row.compare === 'in'"
          :key="`${one.key}-${one.epoch}`"
          :id="controlId(one, 'in')"
          label="is one of"
          :values="one.row.values"
          :kinds="KINDS"
          :fixed="kindFor(givenOf(one.row.path))"
          @update="changeCase(one.key, { values: $event as Compared[] }, { fresh: false })"
          @invalid="mark(one.key, $event)"
        />
        <div v-else-if="one.row.compare === 'matches'" class="flex min-w-0 flex-col gap-1">
          <label :for="controlId(one, 'pattern')" :class="small">Pattern</label>
          <input
            :id="controlId(one, 'pattern')"
            type="text"
            :value="one.row.pattern"
            spellcheck="false"
            autocomplete="off"
            autocapitalize="off"
            :class="[controlClass, borderOf(false), 'font-mono text-[13px]']"
            @input="changeCase(one.key, { pattern: ($event.target as HTMLInputElement).value }, { fresh: false })"
          />
        </div>

        <p v-for="line in neverLines(one)" :key="line" :class="[noteClass, 'text-muted']">{{ line }}</p>

        <div class="flex flex-wrap gap-2">
          <button
            :id="controlId(one, 'up')"
            type="button"
            :aria-label="`Move up ${named(one)}`"
            :aria-disabled="index === 0 ? 'true' : undefined"
            :class="index === 0 ? inert : live"
            @click="move(index, -1)"
          >
            Move up
          </button>
          <button
            :id="controlId(one, 'down')"
            type="button"
            :aria-label="`Move down ${named(one)}`"
            :aria-disabled="index === rows.length - 1 ? 'true' : undefined"
            :class="index === rows.length - 1 ? inert : live"
            @click="move(index, 1)"
          >
            Move down
          </button>
          <button type="button" :aria-label="`Remove ${named(one)}`" :class="live" @click="remove(index)">Remove</button>
        </div>
      </div>
    </fieldset>

    <div>
      <button :id="`${id}-add`" type="button" :class="live" @click="add">Add a case</button>
    </div>
    <p :class="[noteClass, 'text-muted']">When none holds, the run leaves by <code class="font-mono text-[12px] text-ink">else</code>.</p>
  </div>
</template>
