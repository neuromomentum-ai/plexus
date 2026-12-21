<script setup lang="ts">
import { computed, ref } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field } from '../../types'
import NodeSelect from '../NodeSelect.vue'
import StoredOnly from './StoredOnly.vue'
import { labelClass } from './style'
import { drawsStored, GRAPH_PLACES } from './values'

/** A node of the graph, by its id; `types` narrows the nodes offered. Choosing none writes no key. */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; context: OptionContext; refused?: boolean }>()
const emit = defineEmits<{ update: [value: unknown] }>()

const stored = ref(!drawsStored('node', props.value))
const places = computed(() => props.context.places ?? GRAPH_PLACES)

const offered = computed(() => props.context.graph.nodes.filter((node) => props.field.types === undefined || props.field.types.includes(node.type)))
const nodes = computed(() => {
  const ids = offered.value.map((node) => node.id)

  return places.value.outputsFirst
    ? { outputs: offered.value.filter((node) => node.type === 'output').map((node) => node.id), others: offered.value.filter((node) => node.type !== 'output').map((node) => node.id) }
    : ids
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
    <NodeSelect
      :id="id"
      :value="typeof value === 'string' ? value : ''"
      :nodes="nodes"
      :none="field.none ?? 'Choose a node'"
      :stored="places.stored"
      :lacking="places.lacking"
      :aria-describedby="describedBy || undefined"
      :refused="refused"
      @update="emit('update', $event === '' ? undefined : $event)"
    />
  </div>
</template>
