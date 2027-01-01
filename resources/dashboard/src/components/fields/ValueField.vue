<script setup lang="ts">
import { computed } from 'vue'
import { noteCodeClass } from '../../style'
import { mayNotRunAt, sourcesFor } from '../../values/offered'
import { goneLines } from '../../values/path'
import ErrorLine from '../ErrorLine.vue'
import { drawsField } from './drawn'
import { problemsOf } from './faults'
import type { GraphFieldProps } from './fieldProps'
import { ariaDescribedBy } from './ids'
import { useStored } from './stored'
import StoredOnly, { FIELD_STORED } from './StoredOnly.vue'
import { fieldHelpClass, labelClass, noteClass } from './style'
import ValueChoice from './ValueChoice.vue'

/** One value of the run, chosen from the list and stored as its bare path; choosing none writes no key. */
const props = defineProps<Omit<GraphFieldProps, 'readOnly'>>()
const emit = defineEmits<{ update: [value: unknown] }>()

const { stored, restart } = useStored(!drawsField('value', props.value), () => emit('update', undefined))

const path = computed(() => (typeof props.value === 'string' ? props.value : ''))
/** The node's sentences, the ones about this setting said without its key: they stand under its label. */
const said = computed(() =>
  props.problems.map((problem) => (problem.startsWith(`${props.field.key} reads `) ? problem.slice(props.field.key.length + 1) : problem)),
)
/** What is wrong with it: the value it reads in vain, then what is said of the setting itself. */
const gone = computed(() => [
  ...goneLines(null, [path.value], said.value),
  ...problemsOf(said.value, props.field.key, true),
])
const goneId = `${props.id}-gone`
const missedId = `${props.id}-missed`
/** The step of the loop the value is of, where an item can pass it by. */
const missed = computed(() => (props.field.from === 'loop' ? mayNotRunAt(sourcesFor(props.graph, props.nodeId, [], 'loop'), path.value) : null))
const described = computed(() => ariaDescribedBy(gone.value.length > 0 ? goneId : '', props.describedBy, missed.value === null ? '' : missedId))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <StoredOnly
      v-if="stored"
      v-bind="FIELD_STORED"
      :id="id"
      :label="field.label"
      :value="value"
      :problems="problemsOf(problems, field.key, true)"
      @restart="restart"
    />
    <template v-else>
      <span :id="`${id}-label`" :class="labelClass">{{ field.label }}</span>
      <ValueChoice
        :id="id"
        :path="path"
        :graph="graph"
        :node="nodeId"
        :described-by="described ?? ''"
        :kept="kept"
        :refused="gone.length > 0"
        :lists="field.only === 'list'"
        :from="field.from"
        @update="emit('update', $event === '' ? undefined : $event)"
      />
      <ErrorLine v-if="gone.length > 0" :id="goneId" role="alert">{{ gone.join(' ') }}</ErrorLine>
    </template>
    <p v-if="help !== null" :id="`${id}-help`" :class="fieldHelpClass">{{ help }}</p>
    <p v-if="missed !== null" :id="missedId" :class="[noteClass, 'text-muted']">
      Not every item passes <code :class="noteCodeClass">{{ missed }}</code>. An item that does not gives nothing to results.
    </p>
  </div>
</template>
