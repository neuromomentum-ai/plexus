<script setup lang="ts">
import { computed, watch } from 'vue'
import type { OptionContext } from '../registry'
import type { Field, Registry } from '../types'
import type { Change } from './fields/changes'
import { useFaults } from './fields/faults'
import FieldOf from './fields/FieldOf.vue'
import OptionRows from './fields/OptionRows.vue'
import { optionRowId, refusalsOf, rowsOf, written, type OptionRow } from './fields/options'
import { labelClass } from './fields/style'
import { changedLine, drawsStored, guardFields, guardOf, nestedId, withField } from './fields/values'
import { has } from '../plain'

/**
 * A guard node's options under "Options of {guard}": the guard's fields, then a row for each option no field describes,
 * a required one first. Nothing is drawn for a guard the registry does not describe. `own` are the node's own keys.
 */
const props = defineProps<{
  config: Record<string, unknown>
  /** The node's problems, as the draft's check answers them: the guard's refusal of an option stands under it. */
  problems: string[]
  own: string[]
  registry: Registry | null
  context: OptionContext
  /** The node's config in the version shown: a field emptied whose key it holds with an empty value gets that value back. */
  stored: Record<string, unknown> | null
  versionNumber: number
  id: string
  nodeId: string
}>()
const emit = defineEmits<{ update: [change: Change<Record<string, unknown>>]; invalid: [invalid: boolean] }>()

const guard = computed(() => guardOf(props.registry, 'guard', props.config))
const fields = computed(() => (guard.value === null ? [] : guardFields(guard.value, props.own)))
const refusals = computed(() => (guard.value === null ? {} : refusalsOf(props.problems, guard.value)))
/**
 * The keys no row may hold: the node's own and the guard's fields', and where it says fields, every other key it does not
 * require, here or in the version shown, which "Also stored in this node" holds.
 */
const owned = computed(() => {
  const named = [...props.own, ...fields.value.map((field) => field.key)]
  const requires = guard.value?.requires ?? []
  const stray = fields.value.length === 0 ? [] : [...Object.keys(props.config), ...Object.keys(props.stored ?? {})].filter((key) => !named.includes(key) && !requires.includes(key))

  return [...new Set([...named, ...stray])]
})
const rows = computed(() => rowsOf(props.config, owned.value, guard.value?.requires ?? []))
/** A guard that describes its options takes no option added by name: the rows are for what its fields leave. */
const adds = computed(() => guard.value !== null && guard.value.validates && fields.value.length === 0)

function set(field: Field, value: unknown): void {
  const was = props.stored !== null && has(props.stored, field.key) && drawsStored(field.kind, props.stored[field.key]) ? { set: true, value: props.stored[field.key] } : { set: false, value: undefined }

  emit('update', (config) => withField(config, field, value, was))
}

/** The line under a field whose value differs from the version shown; none for a node that version does not hold. */
const lineOf = (field: Field): string | null =>
  props.stored === null
    ? null
    : changedLine(field.label, props.versionNumber, has(props.stored, field.key) ? { set: true, value: props.stored[field.key] } : { set: false, value: undefined }, has(props.config, field.key) ? props.config[field.key] : undefined)

function setRows(next: OptionRow[]): void {
  const taken = owned.value

  emit('update', (config) => written(config, next, taken))
}

const ROWS = '\u0000rows'
const faults = useFaults((invalid) => emit('invalid', invalid))

// The fields of the guard before go with it, and every fault of theirs: the new guard's fields report their own.
watch(
  () => guard.value?.name,
  () => {
    faults.keep((key) => key === ROWS)
  },
)

const headingId = `${props.id}-heading`
</script>

<template>
  <div v-if="guard !== null" role="group" :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-2">
    <span :id="headingId" :class="labelClass">Options of {{ guard.name }}</span>
    <div data-inner class="flex min-w-0 flex-col gap-3">
      <FieldOf
        v-for="(field, at) in fields"
        :key="`${guard.name}\u0000${field.key}`"
        :field="field"
        :value="has(config, field.key) ? config[field.key] : undefined"
        :id="nestedId(id, at)"
        :context="context"
        :siblings="config"
        :node-id="nodeId"
        :changed="lineOf(field)"
        :refusal="refusals[field.key] ?? null"
        @update="set(field, $event)"
        @invalid="faults.mark(field.key, $event)"
      />
      <OptionRows
        v-if="fields.length === 0 || rows.length > 0"
        :key="guard.name"
        :rows="rows"
        :requires="guard.requires"
        :validates="adds"
        whose="guard"
        :id="`${id}--options`"
        :taken="owned"
        :described="fields.length > 0"
        :stored="stored"
        :version-number="versionNumber"
        :refusals="refusals"
        :link-id="(name) => optionRowId(id, name)"
        @update="setRows"
        @invalid="faults.mark(ROWS, $event)"
      />
    </div>
  </div>
</template>
