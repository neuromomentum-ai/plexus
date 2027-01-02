<script setup lang="ts">
import { computed } from 'vue'
import type { Graph } from '../../graph/edit'
import { sourceKey } from '../../graph/listens'
import { focusControlAfter } from '../../navigation'
import { GIVEN, unshownWords } from '../../startFields'
import { wrapClass } from '../../style'
import type { Field, GraphNode, TypedName } from '../../types'
import NothingNamed from '../NothingNamed.vue'
import { notTakenWords, type CalledForm } from './calledForm'
import { useGivenForm } from './givenForm'
import GivenRows, { type GivenPlace } from './GivenRows.vue'
import { problemsOf, useFaults } from './faults'
import { ariaDescribedBy } from './ids'
import StoredOnly, { FIELD_STORED } from './StoredOnly.vue'
import { fieldHelpClass, fieldNameClass, labelClass, noteClass } from './style'

/** What a sub-flow node gives the run it calls, by the fields the called version takes. Nothing is drawn with no version. */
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

const { read, rows, others, ungiven, write } = useGivenForm(
  () => props.value,
  () => props.called?.fields ?? null,
  (next) => emit('update', next),
)

function restart(): void {
  emit('update', undefined)
  focusControlAfter(props.id)
}

const labelId = `${props.id}-label`
const helpId = `${props.id}-help`

const refusal = computed(() => notTakenWords(props.called))
const place = computed(
  (): GivenPlace => ({
    node: props.node,
    graph: props.graph,
    key: props.field.key,
    problems: props.problems,
    kept: props.kept,
    heading: labelId,
    refusal: () => refusal.value,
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

  return from === 'unshown' ? unshownWords(version, flow) : (props.field.help ?? '')
})
const described = computed(() => ariaDescribedBy(...new Set([...props.describedBy.split(' '), helpId])))
</script>

<template>
  <StoredOnly
    v-if="called !== null && read === null"
    :id="id"
    :label="field.label"
    :value="value"
    :problems="problemsOf(problems, field.key, true)"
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

    <slot />
    <p :id="helpId" :class="fieldHelpClass">{{ help }}</p>
  </div>
  <slot v-else />
</template>
