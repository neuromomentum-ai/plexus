<script setup lang="ts">
import { computed } from 'vue'
import { ownKeys, storedSteps, type Held, type OutputForm, type Step } from '../cases/examples'
import { dataNames, nodesOf } from '../cases/graph'
import { CASES } from '../cases/page'
import type { Graph } from '../graph/edit'
import AlsoStored from './fields/AlsoStored.vue'
import { useFaults } from './fields/faults'
import StoredOnly from './fields/StoredOnly.vue'
import { groupHeadingClass, labelClass, noteClass } from './fields/style'
import HeldRows from './HeldRows.vue'
import NodeSelect from './NodeSelect.vue'
import StepRows from './StepRows.vue'

/**
 * What an output is besides its text: where the run ended, the way it went, the keys of the application it holds, and
 * what is stored that none of these draw.
 */
const props = defineProps<{ output: OutputForm; id: string; graph: Graph | null; number: number | null }>()
const emit = defineEmits<{ update: [output: OutputForm]; invalid: [invalid: boolean] }>()

const nodes = computed(() => nodesOf(props.graph))
/** Only an example holds `earlier`: an earlier output's own keys leave it out. */
const names = computed(() => {
  const own = ownKeys('earlier' in props.output)

  return dataNames(props.graph, props.output.ended_at === '' ? null : props.output.ended_at).filter((name) => !own.includes(name))
})
const steps = computed(() => (Array.isArray(props.output.route) ? props.output.route : null))
const entries = computed(() => Object.entries(props.output.also).map(([key, value]) => ({ path: [key], value })))

const change = (part: Partial<OutputForm>): void => emit('update', { ...props.output, ...part })
const setSteps = (route: Step[]): void => change({ route })
const setHeld = (holds: Held[]): void => change({ holds })
const removeAlso = (path: string[]): void => change({ also: Object.fromEntries(Object.entries(props.output.also).filter(([key]) => key !== path[0])) })

const holder = useFaults((invalid) => emit('invalid', invalid))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-3">
    <div class="flex min-w-0 flex-col gap-1">
      <label :for="`${id}-ended`" :class="labelClass">{{ CASES.ended }}</label>
      <NodeSelect :id="`${id}-ended`" :value="output.ended_at" :nodes="nodes" :none="CASES.notSaid" :stored="CASES.inThisExample" :lacking="CASES.notNodeOf(number)" @update="change({ ended_at: $event })" />
    </div>
    <StoredOnly v-if="steps === null" :id="`${id}-route`" :label="CASES.way" :value="'stored' in output.route ? output.route.stored : null" :problems="[]" :why="CASES.wayWhy" @restart="setSteps([])" />
    <div v-else role="group" :aria-labelledby="`${id}-route-heading`" class="flex min-w-0 flex-col gap-1">
      <span :id="`${id}-route-heading`" :class="labelClass">{{ CASES.way }}</span>
      <StepRows :id="`${id}-route`" :steps="steps" :stored="storedSteps(output)" :graph="graph" :number="number" @update="setSteps" @invalid="holder.mark('route', $event)" />
      <p :class="[noteClass, 'text-muted']">{{ CASES.wayHelp }}</p>
    </div>
    <div role="group" :aria-labelledby="`${id}-holds-heading`" class="flex min-w-0 flex-col gap-1">
      <span :id="`${id}-holds-heading`" :class="[groupHeadingClass]">{{ CASES.holds }}</span>
      <HeldRows :id="`${id}-holds`" :held="output.holds" :names="names" :ended="output.ended_at" @update="setHeld" @invalid="holder.mark('holds', $event)" />
      <p :class="[noteClass, 'text-muted']">{{ CASES.holdsHelp }}</p>
    </div>
    <AlsoStored v-if="entries.length > 0" :id="`${id}-also`" :label="CASES.alsoExample" :help="null" :entries="entries" @remove="removeAlso" />
  </div>
</template>
