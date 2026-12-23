<script setup lang="ts">
import { computed } from 'vue'
import { exampleWaits, type Step } from '../cases/examples'
import { lacksNode, nodesOf, portsOf } from '../cases/graph'
import { CASES } from '../cases/page'
import type { Graph } from '../graph/edit'
import FieldFaults from './FieldFaults.vue'
import NodeSelect from './NodeSelect.vue'
import { borderOf, controlClass, noteClass, rowButtonClass } from './fields/style'
import { removedAt } from '../plain'
import { focusAfter } from '../navigation'
import { reportInvalid } from './fields/faults'
import { ariaDescribedBy } from './fields/ids'

/**
 * The steps a run took, a row each: the node, and the port it left by where the node has ports. A step whose node has
 * ports and none chosen says so and holds the save.
 */
const props = defineProps<{ id: string; steps: Step[]; stored: Step[]; graph: Graph | null; number: number | null }>()
const emit = defineEmits<{ update: [steps: Step[]]; invalid: [invalid: boolean] }>()

const nodes = computed(() => nodesOf(props.graph))
const waiting = computed(() => exampleWaits({ route: props.steps, holds: [] }, props.graph, props.stored))
const portsOfStep = (step: Step): string[] => portsOf(props.graph, step.node)
function halfOf(step: Step, at: number): string[] {
  if (!waiting.value.includes(`route.${at}`)) {
    return []
  }

  return step.node === '' ? [CASES.noNodeStep(at + 1)] : [CASES.halfStep(step.node)]
}
const lacksPort = (step: Step): boolean => step.port !== '' && !portsOfStep(step).includes(step.port)

/** The sentences under a row that the node select names: the port's too where no port select is drawn to name it. */
function describedNode(step: Step, at: number): string | undefined {
  return ariaDescribedBy(lacksNode(nodes.value, step.node) ? `${props.id}-${at}-lacks` : null, lacksPort(step) && portsOfStep(step).length === 0 ? `${props.id}-${at}-port-lacks` : null)
}

function change(at: number, step: Step): void {
  emit('update', props.steps.map((one, place) => (place === at ? step : one)))
}

/** The node changed: its ports are another's, so the port is emptied. */
const chooseNode = (at: number, node: string): void => change(at, { node, port: '' })

function add(): void {
  emit('update', [...props.steps, { node: '', port: '' }])
  focusAfter(`${props.id}-${props.steps.length}-node`)
}

function remove(at: number): void {
  emit('update', removedAt(props.steps, at))
  focusAfter(`${props.id}-add`)
}

reportInvalid(() => waiting.value.length > 0, (invalid) => emit('invalid', invalid))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-2">
    <div v-for="(step, at) in steps" :key="at" role="group" :aria-label="`Step ${at + 1}`" class="flex min-w-0 flex-col gap-1">
      <div class="flex min-w-0 flex-col items-stretch gap-2 sm:flex-row sm:items-center">
        <div class="min-w-0 sm:w-[140px] sm:flex-none">
          <NodeSelect
            :id="`${id}-${at}-node`"
            :value="step.node"
            :nodes="nodes"
            :none="CASES.notSaid"
            :stored="CASES.inThisExample"
            :lacking="CASES.notNodeOf(number)"
            :refused="step.node === ''"
            :aria-label="CASES.stepNode(at + 1)"
            :aria-describedby="describedNode(step, at)"
            bare
            @update="chooseNode(at, $event)"
          />
        </div>
        <select
          v-if="portsOfStep(step).length > 0"
          :id="`${id}-${at}-port`"
          :aria-label="CASES.stepPort(at + 1)"
          :aria-invalid="waiting.includes(`route.${at}`) ? 'true' : undefined"
          :aria-describedby="lacksPort(step) ? `${id}-${at}-port-lacks` : undefined"
          :class="[controlClass, borderOf(waiting.includes(`route.${at}`)), 'min-w-0 cursor-pointer sm:w-[110px] sm:flex-none']"
          @change="change(at, { node: step.node, port: ($event.target as HTMLSelectElement).value })"
        >
          <option value="" :selected="step.port === ''">{{ CASES.choosePort }}</option>
          <optgroup v-if="lacksPort(step)" :label="CASES.inThisExample">
            <option :value="step.port" selected>{{ step.port }}</option>
          </optgroup>
          <option v-for="port in portsOfStep(step)" :key="port" :value="port" :selected="port === step.port">{{ port }}</option>
        </select>
        <button type="button" :aria-label="CASES.removeStep(at + 1)" :class="[rowButtonClass, 'self-start']" @click="remove(at)">{{ CASES.remove }}</button>
      </div>
      <p v-if="lacksNode(nodes, step.node)" :id="`${id}-${at}-lacks`" :class="[noteClass, 'text-muted']">{{ CASES.nodeLack(step.node, number) }}</p>
      <p v-if="lacksPort(step)" :id="`${id}-${at}-port-lacks`" :class="[noteClass, 'text-muted']">{{ CASES.portLack(step.port, step.node) }}</p>
      <FieldFaults :id="`${id}-${at}-half`" :lines="halfOf(step, at)" />
    </div>
    <div>
      <button :id="`${id}-add`" type="button" :class="rowButtonClass" @click="add">{{ CASES.addStep }}</button>
    </div>
  </div>
</template>
