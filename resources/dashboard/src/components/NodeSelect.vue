<script setup lang="ts">
import { computed } from 'vue'
import { borderOf, controlClass } from './fields/style'

/**
 * A choice of a node: `none` first, then the nodes, under "Output nodes" and "Other nodes" where they come in two lists.
 * A stored id that is none of them stays chosen, under the heading `stored` with the words `lacking`.
 */
const props = defineProps<{ id: string; value: string; nodes: { outputs: string[]; others: string[] } | string[]; none: string; stored: string; lacking: string; disabled?: boolean; refused?: boolean }>()
const emit = defineEmits<{ update: [id: string] }>()

const all = computed(() => (Array.isArray(props.nodes) ? props.nodes : [...props.nodes.outputs, ...props.nodes.others]))
const lacks = computed(() => props.value !== '' && !all.value.includes(props.value))
</script>

<template>
  <select :id="id" :disabled="disabled" :aria-invalid="refused === true ? 'true' : undefined" :class="[controlClass, borderOf(refused === true), disabled ? 'cursor-not-allowed' : 'cursor-pointer']" @change="emit('update', ($event.target as HTMLSelectElement).value)">
    <option value="" :selected="value === ''">{{ none }}</option>
    <template v-if="Array.isArray(nodes)">
      <option v-for="one in nodes" :key="one" :value="one" :selected="one === value">{{ one }}</option>
    </template>
    <template v-else>
      <optgroup v-if="nodes.outputs.length > 0" label="Output nodes">
        <option v-for="one in nodes.outputs" :key="one" :value="one" :selected="one === value">{{ one }}</option>
      </optgroup>
      <optgroup v-if="nodes.others.length > 0" label="Other nodes">
        <option v-for="one in nodes.others" :key="one" :value="one" :selected="one === value">{{ one }}</option>
      </optgroup>
    </template>
    <optgroup v-if="lacks" :label="stored">
      <option :value="value" selected>{{ value }} ({{ lacking }})</option>
    </optgroup>
  </select>
</template>
