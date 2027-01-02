<script setup lang="ts">
import { computed, useId } from 'vue'
import { has, isObject } from '../../plain'
import { ownOf, YES_OR_NO } from '../../runInputForm'
import { leftRuleClass, wrapClass, plainListOf } from '../../style'
import type { GraphNode } from '../../types'
import { entryForm } from '../../values/entry'
import { givenState, notTaken } from '../../values/given'
import FieldName from './FieldName.vue'
import GivenEntryRead from './GivenEntryRead.vue'
import type { InputField } from './inputFields'
import { fieldNameClass, noteClass } from './style'
import { EMPTY_LIST } from './values'

/**
 * A sub-flow's `input` or a tool's `arguments` read only, one level: each entry under its name and type, those the fields name first and in their
 * order. A group and each item of a list of groups are these lines again; `raw` says they hold values and no entries.
 */
const props = defineProps<{
  /** The fields of this level; null where nothing names them, and the entries are read by their names alone. */
  fields: readonly InputField[] | null
  entries: Record<string, unknown>
  node: GraphNode
  /** What is said of an entry no field names; null where no version says its fields. */
  refusal: string | null
  raw?: boolean
  /** What the whole of it is called, where no heading over it says so. */
  label?: string
}>()

/** The ids by which a name labels the list under it. */
const ids = useId()

/** What stands under a name. */
type Read =
  | { as: 'group'; entries: Record<string, unknown>; raw: boolean }
  | { as: 'items'; items: Record<string, unknown>[] }
  | { as: 'lines'; lines: string[] }
  | { as: 'text'; text: string }
  | { as: 'entry'; entry: unknown }

/** A fixed value in words; null for what is no one value. */
function fixedWords(value: unknown): string | null {
  if (typeof value === 'boolean') {
    return YES_OR_NO.find((one) => one.value === String(value))!.label
  }

  return typeof value === 'number' || (typeof value === 'string' && value !== '') ? String(value) : null
}

const isFilled = (value: unknown): value is Record<string, unknown> => isObject(value) && Object.keys(value).length > 0

/** A fixed value by its shape; what has none to read is shown as stored. */
function valueRead(value: unknown): Read {
  if (Array.isArray(value)) {
    if (value.length > 0 && value.every(isFilled)) {
      return { as: 'items', items: value }
    }

    const lines = value.map(fixedWords)

    if (lines.every((line) => line !== null)) {
      return { as: 'lines', lines }
    }
  } else if (isFilled(value)) {
    return { as: 'group', entries: value, raw: true }
  } else {
    const text = fixedWords(value)

    if (text !== null) {
      return { as: 'text', text }
    }
  }

  return { as: 'entry', entry: { value } }
}

/** An entry: a fixed value and a group's own entries are read here, a text and a value of the run as a piece. */
function entryRead(entry: unknown): Read {
  const given = entryForm(entry)

  if (given?.form === 'value') {
    return valueRead(given.held)
  }

  if (given?.form === 'fields' && isFilled(given.held)) {
    return { as: 'group', entries: given.held, raw: false }
  }

  return { as: 'entry', entry }
}

const lines = computed(() => {
  const named = (props.fields ?? []).filter((field) => has(props.entries, field.name))
  const others = Object.keys(notTaken(props.fields ?? [], props.entries))
  /** A row with `stored` is an entry its field's control cannot hold, as the editor judges it. */
  const rows = props.raw ? {} : givenState(named, props.entries)

  return [...named.map((field) => field.name), ...others].map((name) => {
    const field = named.find((one) => one.name === name)
    const held = ownOf(props.entries, name)

    const read: Read = props.raw ? valueRead(held) : ownOf(rows, name)?.stored !== undefined ? { as: 'entry', entry: held } : entryRead(held)

    return { name, field, read, refused: field === undefined && !props.raw ? props.refusal : null }
  })
})
</script>

<template>
  <dl :aria-label="label" :class="['m-0 flex min-w-0 flex-col gap-2', leftRuleClass]">
    <div v-for="(line, i) in lines" :key="line.name" class="flex min-w-0 flex-col gap-0.5">
      <dt :id="`${ids}-name-${i}`" class="min-w-0 leading-5" :class="wrapClass">
        <FieldName v-if="line.field !== undefined" :field="line.field" />
        <code v-else :class="fieldNameClass">{{ line.name }}</code>
      </dt>
      <dd class="m-0 min-w-0" :class="wrapClass">
        <GivenRead v-if="line.read.as === 'group'" :fields="line.field?.fields ?? null" :entries="line.read.entries" :node="node" :refusal="line.field === undefined ? null : refusal" :raw="line.read.raw" />
        <ul v-else-if="line.read.as === 'items'" role="list" :aria-labelledby="`${ids}-name-${i}`" :class="plainListOf('gap-2')">
          <li v-for="(item, at) in line.read.items" :key="at" class="flex min-w-0 flex-col gap-1">
            <span class="text-[13px] font-semibold leading-[18px]">Item {{ at + 1 }}</span>
            <GivenRead :fields="line.field?.fields ?? null" :entries="item" :node="node" :refusal="null" raw />
          </li>
        </ul>
        <template v-else-if="line.read.as === 'lines'">
          <ul v-if="line.read.lines.length > 0" role="list" :aria-labelledby="`${ids}-name-${i}`" class="m-0 flex list-none flex-col p-0">
            <li v-for="(one, at) in line.read.lines" :key="at" class="min-w-0 whitespace-pre-wrap">{{ one }}</li>
          </ul>
          <p v-else class="m-0 text-muted">{{ EMPTY_LIST }}</p>
        </template>
        <span v-else-if="line.read.as === 'text'" class="whitespace-pre-wrap">{{ line.read.text }}</span>
        <GivenEntryRead v-else :entry="line.read.entry" :node="node" inherit />
      </dd>
      <dd v-if="line.refused !== null" class="m-0 text-muted" :class="noteClass">{{ line.refused }}</dd>
    </div>
  </dl>
</template>
