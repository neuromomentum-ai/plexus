<script setup lang="ts">
import type { ModelEffort } from '../../types'
import { borderOf, controlClass, labelClass } from './style'
import { effortOptions, textFrom } from './values'

defineProps<{ choice: ModelEffort; value: unknown; id: string; describedBy: string }>()
const emit = defineEmits<{ update: [value: string | undefined] }>()
</script>

<template>
  <label :for="id" :class="labelClass">Effort</label>
  <select :id="id" :aria-describedby="describedBy" :class="[controlClass, borderOf(false), 'cursor-pointer']" @change="emit('update', textFrom(($event.target as HTMLSelectElement).value))">
    <option v-for="option in effortOptions(choice, value)" :key="option.value" :value="option.value" :selected="option.value === (typeof value === 'string' ? value : '')">{{ option.label }}</option>
  </select>
</template>
