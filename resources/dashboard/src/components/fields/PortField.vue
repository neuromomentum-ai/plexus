<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { portRows } from '../../graph/panelWords'
import type { OptionContext } from '../../registry'
import type { Field, GraphEdge } from '../../types'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass, labelClass } from './style'
import { drawsStored, GRAPH_PLACES, PORT_PLACES } from './values'

/**
 * A port of the node that the field `of` beside it chose, as the canvas lists the node's ports. It is emptied when that
 * node changes; a stored port the node does not list stays chosen, as stored, with the reason beside it. `refused` draws
 * it in its fault state.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; context: OptionContext; siblings: Record<string, unknown>; refused?: boolean }>()
const emit = defineEmits<{ update: [value: unknown] }>()

const stored = ref(!drawsStored('port', props.value))
const chosenNode = computed(() => (props.field.of === undefined ? undefined : props.siblings[props.field.of]))
const nodeName = computed(() => (typeof chosenNode.value === 'string' && chosenNode.value !== '' ? chosenNode.value : null))

/** The graph's edges, where the graph given carries them: an edge may leave by a port the node's type does not list. */
const edges = computed<GraphEdge[]>(() => props.context.graph.edges ?? [])
const ports = computed(() => {
  const node = props.context.graph.nodes.find((one) => one.id === chosenNode.value)

  return node === undefined ? [] : portRows(node, edges.value).map((row) => row.port)
})
const current = computed(() => (typeof props.value === 'string' ? props.value : ''))
const lacks = computed(() => current.value !== '' && !ports.value.includes(current.value))

watch(chosenNode, (now, before) => {
  if (!Object.is(now, before) && props.value !== undefined && !stored.value) {
    emit('update', undefined)
  }
})

/** The stored value is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  emit('update', undefined)
}
</script>

<template>
  <StoredOnly v-if="stored" :id="id" :label="field.label" :value="value" :problems="[]" @restart="restart" />
  <div v-else class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="labelClass">{{ field.label }}</label>
    <select
      :id="id"
      :aria-describedby="describedBy || undefined"
      :aria-invalid="refused === true ? 'true' : undefined"
      :class="[controlClass, borderOf(refused === true), 'cursor-pointer']"
      @change="emit('update', ($event.target as HTMLSelectElement).value === '' ? undefined : ($event.target as HTMLSelectElement).value)"
    >
      <option value="" :selected="current === ''">Choose a port</option>
      <template v-if="lacks">
        <optgroup :label="(context.places ?? GRAPH_PLACES).stored">
          <option :value="current" selected>{{ nodeName === null ? current : `${current} (${PORT_PLACES.lacking(nodeName)})` }}</option>
        </optgroup>
        <optgroup v-if="nodeName !== null && ports.length > 0" :label="PORT_PLACES.ports(nodeName)">
          <option v-for="port in ports" :key="port" :value="port">{{ port }}</option>
        </optgroup>
      </template>
      <template v-else>
        <option v-for="port in ports" :key="port" :value="port" :selected="port === current">{{ port }}</option>
      </template>
    </select>
  </div>
</template>
