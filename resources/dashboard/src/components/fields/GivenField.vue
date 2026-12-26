<script setup lang="ts">
import { computed, nextTick, shallowRef, watch } from 'vue'
import { sameConfig, type Graph } from '../../graph/edit'
import { sourceKey } from '../../graph/shape'
import { focusControlAfter } from '../../navigation'
import { GIVEN } from '../../startFields'
import { wrapClass } from '../../style'
import type { Field, GraphNode, TypedName } from '../../types'
import { givenFrom, missing, notTaken, recast, withoutUnread, type GivenLevel, type GivenState } from '../../values/given'
import NothingNamed from '../NothingNamed.vue'
import { notTakenWords, type CalledForm } from './calledForm'
import { changesOf, type Change } from './changes'
import GivenRows, { type GivenPlace } from './GivenRows.vue'
import { useFaults } from './faults'
import { ariaDescribedBy } from './ids'
import type { InputField } from './inputFields'
import StoredOnly, { FIELD_STORED } from './StoredOnly.vue'
import { fieldNameClass, labelClass, noteClass } from './style'
import { provideLeaving } from './unsent'
import { groupFrom } from './values'

/**
 * What a sub-flow node gives the run it calls, by the fields the called version takes. Nothing is drawn with no version,
 * and what is held stays for the next one: a field that is the same keeps both sides of its switch, any other is read from
 * `value`. Every edit sends the whole setting, undefined for one with no entry.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  node: GraphNode
  /** What the called version takes; null while no version is known. */
  called: CalledForm | null
  graph: Graph
  problems: string[]
  /** What the newest kept start of this flow's own event names. */
  kept?: TypedName[]
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean]; history: [step: 'undo' | 'redo']; seal: [] }>()

const { mark } = useFaults((invalid) => emit('invalid', invalid))

/** Null for what is stored as no map of names. */
const read = computed(() => groupFrom(props.value))
const stored = computed(() => read.value ?? {})

const fields = computed(() => props.called?.fields ?? null)
const rows = shallowRef<GivenState>({})
let before: readonly InputField[] = []
/** While the boxes of another version's fields take the place of these: a text that cannot be sent waits for its box. */
let changing = false

provideLeaving(() => changing)
watch(
  () => props.called,
  () => {
    changing = true
    void nextTick(() => (changing = false))
  },
)

watch(
  fields,
  (now) => {
    if (now !== null) {
      rows.value = recast(now, before, rows.value, stored.value)
      before = now
    } else {
      // Its text is kept by its key, and may be removed there meanwhile.
      rows.value = withoutUnread(before, rows.value)
    }
  },
  { immediate: true },
)

/** The entries no field of the version names. */
const others = computed(() => notTaken(fields.value ?? [], stored.value))
const ungiven = computed(() => missing(fields.value ?? [], rows.value))

const made = changesOf(() => props.value)

function write(change: Change<GivenLevel>): void {
  let changed = false
  const next = made((now) => {
    const held = groupFrom(now) ?? {}
    const { rows: given, others: left } = change({ rows: rows.value, others: notTaken(fields.value ?? [], held) })
    const input = givenFrom(fields.value ?? [], given, left, held)

    rows.value = given
    changed = !sameConfig(input, held)

    return !changed ? now : Object.keys(input).length === 0 ? undefined : input
  })

  if (changed) {
    emit('update', next)
  }
}

function restart(): void {
  emit('update', undefined)
  focusControlAfter(props.id)
}

const labelId = `${props.id}-label`
const helpId = `${props.id}-help`

const place = computed(
  (): GivenPlace => ({
    node: props.node,
    graph: props.graph,
    key: props.field.key,
    problems: props.problems,
    kept: props.kept,
    heading: labelId,
    refusal: notTakenWords(props.called),
  }),
)

const help = computed(() => {
  if (props.called === null) {
    return ''
  }

  const { flow, version, from } = props.called

  if (from === 'text') {
    return `${flow} names no field, so the called run is given a text.`
  }

  return from === 'unshown'
    ? `This form cannot show the fields version ${version} of ${flow} names.`
    : `What the called run is given: the fields version ${version} of ${flow} names. Each is written here, with the control of its type, or chosen from the run.`
})
const described = computed(() => ariaDescribedBy(...new Set([...props.describedBy.split(' '), helpId])))
</script>

<template>
  <StoredOnly
    v-if="called !== null && read === null"
    :id="id"
    :label="field.label"
    :value="value"
    :problems="[]"
    v-bind="FIELD_STORED"
    @restart="restart"
  />

  <div v-else-if="called !== null" :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="described" class="flex min-w-0 flex-col gap-3">
    <span :id="labelId" tabindex="-1" :class="labelClass">{{ field.label }}</span>

    <div v-if="called.source !== null" class="flex min-w-0 flex-col gap-1">
      <span :class="wrapClass">
        <code :class="fieldNameClass">{{ sourceKey(called.source.kind) }}</code>{{ ' ' }}<span class="text-[13px] leading-[18px] text-muted">{{ GIVEN.always(called.source.name) }}</span>
      </span>
      <NothingNamed v-if="called.from === 'kept' && called.fields === null" :name="called.source.name" :unread="called.source.unread" />
      <p v-else-if="called.from === 'kept'" :class="[noteClass, 'text-muted']">{{ GIVEN.kept }}</p>
    </div>

    <GivenRows
      v-if="called.from !== 'reading' && (called.fields !== null || Object.keys(others).length > 0)"
      :id="id"
      :fields="called.fields ?? []"
      :rows="rows"
      :others="others"
      :path="[]"
      :missing="ungiven"
      :place="place"
      @update="write"
      @invalid="mark"
      @history="emit('history', $event)"
      @seal="emit('seal')"
    />

    <p :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>
  </div>
</template>
