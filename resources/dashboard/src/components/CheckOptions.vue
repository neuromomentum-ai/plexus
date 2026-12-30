<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { waitingPorts, type CheckForm, type CheckSaid } from '../cases/checks'
import { nodesOf, portsOf } from '../cases/graph'
import { CASES } from '../cases/page'
import { withoutAt, type Graph } from '../graph/edit'
import type { OptionContext } from '../registry'
import type { Field } from '../types'
import AlsoStored from './fields/AlsoStored.vue'
import { changesOf, type Change } from './fields/changes'
import { reportInvalid, useFaults } from './fields/faults'
import { pathId } from './fields/ids'
import FieldOf from './fields/FieldOf.vue'
import { KEPT_FAULT, partOfCheck, type Part } from './fields/keptText'
import OptionRows from './fields/OptionRows.vue'
import { rowsOf, written, type OptionRow } from './fields/options'
import { noteClass } from './fields/style'
import { drawsStored, nestedId, optionFields, withField, type StoredEntry } from './fields/values'
import { has } from '../plain'
import KeptTexts from './KeptTexts.vue'

/**
 * A check's options under its name: the fields the check says, then a row for each option no field describes. A check
 * that says no fields draws every stored option as a row. `faults` are the server's sentences by the option's key,
 * and `row` is the check's number among those of its case.
 */
const props = defineProps<{
  check: CheckForm
  said: CheckSaid | null
  graph: Graph | null
  number: number | null
  row?: number
  id: string
  faults: Record<string, string[]>
}>()
const emit = defineEmits<{ update: [check: CheckForm]; invalid: [invalid: boolean] }>()

const fields = computed(() => (props.said === null ? [] : optionFields(props.said)))
const requires = computed(() => props.said?.requires ?? [])
const options = computed(() => props.check.options)
const fieldKeys = computed(() => fields.value.map((field) => field.key))

/** Every key beside the fields that the check does not require: "Also stored in this check" holds them. */
const stray = computed(() => (fields.value.length === 0 ? [] : Object.keys(options.value).filter((key) => !fieldKeys.value.includes(key) && !requires.value.includes(key))))
const owned = computed(() => [...fieldKeys.value, ...stray.value])
const rows = computed(() => rowsOf(options.value, owned.value, requires.value))
const adds = computed(() => props.said !== null && props.said.validates && fields.value.length === 0)
const drawsRows = computed(() => rows.value.length > 0 || adds.value || props.said === null)
const keptPart = (): Part => partOfCheck(fields.value, drawsRows.value)
const entries = computed<StoredEntry[]>(() => stray.value.map((key) => ({ path: [key], value: options.value[key] })))

/** The nodes as the choices list them: the output nodes first, each part by id, each with the ports a run may leave it by. */
const inOrder = computed(() => {
  const { outputs, others } = nodesOf(props.graph)

  return [...outputs, ...others].flatMap((id) =>
    (props.graph?.nodes ?? []).filter((node) => node.id === id).map((node) => ({ ...node, ports: portsOf(props.graph, id) })),
  )
})

const context = computed<OptionContext>(() => ({
  registry: null,
  knowledge: [],
  skills: [],
  graph: { nodes: inOrder.value, edges: props.graph?.edges },
  places: { stored: 'Stored in this case', lacking: CASES.notNodeOf(props.number), outputsFirst: true },
}))

const made = changesOf(() => props.check.options)
const send = (change: Change<Record<string, unknown>>): void => emit('update', { ...props.check, options: made(change) })

function set(field: Field, value: unknown): void {
  const read = props.check.read
  const was = has(read, field.key) && drawsStored(field.kind, read[field.key]) ? { set: true, value: read[field.key] } : { set: false, value: undefined }

  send((now) => withField(now, field, value, was))
}

function setRows(next: OptionRow[]): void {
  const taken = owned.value

  send((now) => written(now, next, taken))
}

function removeStored(path: string[]): void {
  send((now) => withoutAt(now, path))
}

const refusalOf = (key: string): string | null => (props.faults[key] === undefined ? null : props.faults[key]!.join(' '))
const refusals = computed(() => Object.fromEntries(Object.keys(props.faults).filter((key) => !fieldKeys.value.includes(key)).map((key) => [key, refusalOf(key)!])))
const optionId = (key: string): string => pathId(props.id, key)

const ROWS = '\u0000rows'
const unfinished = ref(false)
const holder = useFaults((invalid) => {
  unfinished.value = invalid
})

// The fields of the check before go with it, and every fault of theirs: the new check's fields report their own.
watch(
  () => props.check.use,
  () => {
    holder.keep((key) => key === ROWS)
  },
)

const waiting = computed(() => waitingPorts(props.check, props.said, props.graph))
const waits = computed(() => waiting.value.length > 0)

/** Why a port waits where it is stored as no text, so that no choice is drawn to be marked. */
const storedPort = (field: Field): string | null =>
  waiting.value.includes(field.key) && !drawsStored(field.kind, options.value[field.key]) ? CASES.portStored(String(options.value[field.of ?? ''])) : null

/** Said to the page: a field or a row half made, or a port still to choose. */
reportInvalid(() => unfinished.value || waits.value, (invalid) => emit('invalid', invalid))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-3">
    <div v-for="(field, at) in fields" :id="optionId(field.key)" :key="`${said?.name}\u0000${field.key}`" class="flex min-w-0 flex-col gap-1">
      <FieldOf
        :field="field"
        :value="has(options, field.key) ? options[field.key] : undefined"
        :id="nestedId(id, at)"
        :context="context"
        :siblings="options"
        :refusal="refusalOf(field.key) ?? storedPort(field)"
        :waiting="waiting.includes(field.key)"
        @update="set(field, $event)"
        @invalid="holder.mark(field.key, $event)"
      />
    </div>
    <OptionRows
      v-if="drawsRows"
      :key="said?.name ?? ''"
      :rows="rows"
      :requires="requires"
      :validates="adds"
      whose="check"
      :id="`${id}--options`"
      :taken="owned"
      :described="fields.length > 0"
      :refusals="refusals"
      :link-id="optionId"
      @update="setRows"
      @invalid="holder.mark(ROWS, $event)"
    />
    <p v-else-if="said !== null && fields.length === 0" :class="[noteClass, 'text-muted']">{{ CASES.noOptions }}</p>
    <AlsoStored v-if="entries.length > 0" :id="`${id}-also`" :label="CASES.alsoInCheck" :help="null" :entries="entries" @remove="removeStored" />
    <KeptTexts :key="check.use" :id="`${id}-kept`" :stem="`${id}-`" :part="keptPart" :owner="() => check.use" :check="row" @invalid="holder.mark(KEPT_FAULT, $event)" />
  </div>
</template>
