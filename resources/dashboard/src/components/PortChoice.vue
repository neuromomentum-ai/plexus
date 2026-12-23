<script setup lang="ts">
import { useId } from 'vue'
import { borderOf, controlClass, labelClass } from './fields/style'
import { wrapClass } from '../style'

/**
 * Where one port of a node leads: a choice of `nowhere` and every node. It changes nothing itself: a change is said in
 * `change` with the id of the node chosen, or '' for nowhere. `describedBy`: the id of what describes the choice.
 * `nameId`: the id put on the port's name, so a button beside the choice can be described by the port.
 */
defineProps<{ port: string; value: string; targets: string[]; describedBy?: string; nameId?: string }>()
const emit = defineEmits<{ change: [to: string] }>()

const id = useId()
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="[wrapClass, labelClass]"><span :id="nameId" class="font-mono">{{ port }}</span> leads to</label>
    <select :id="id" :aria-describedby="describedBy" :class="[controlClass, borderOf(false), 'cursor-pointer font-mono text-[13px]']" @change="emit('change', ($event.target as HTMLSelectElement).value)">
      <option value="" :selected="value === ''">nowhere</option>
      <option v-for="target in targets" :key="target" :value="target" :selected="target === value">{{ target }}</option>
    </select>
  </div>
</template>
