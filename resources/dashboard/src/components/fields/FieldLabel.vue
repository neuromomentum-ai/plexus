<script setup lang="ts">
import { computed } from 'vue'
import { kindOf } from '../../runInputForm'
import { wrapClass } from '../../style'
import FieldName from './FieldName.vue'
import type { InputField } from './inputFields'

/** The name and the type over the control `id` of a field that stands in no box: the label of one control, the heading of ticks or rows. */
const props = defineProps<{ id: string; field: InputField }>()

const rows = computed(() => kindOf(props.field) === 'values' || kindOf(props.field) === 'ticks')
</script>

<template>
  <span v-if="rows" :id="`${id}--label`" :class="wrapClass"><FieldName :field="field" /></span>
  <label v-else :for="id" :class="wrapClass"><FieldName :field="field" /></label>
</template>
