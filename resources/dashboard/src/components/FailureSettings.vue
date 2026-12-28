<script setup lang="ts">
import { computed, useId } from 'vue'
import { FIXED_WORDS_CONTEXT } from '../registry'
import type { Field } from '../types'
import FieldGroup from './fields/FieldGroup.vue'
import FieldOf from './fields/FieldOf.vue'
import { groupedClass } from './fields/style'
import { FAILURE_LABEL, failureShown, failureStored, ON_FAILURE } from './fields/values'
import { FAILURE_PORT } from '../graph/shape'

/** What a failed step does, as a group of its choices. A value that is not one of those stored is shown as stored. */
const props = defineProps<{ fields: Field[]; config: Record<string, unknown>; id?: string; describedBy?: string }>()
const emit = defineEmits<{ set: [key: string, value: unknown] }>()

const ids = useId()
/** The help of "Then" speaks of the port, so it stands only while the port is chosen. */
const drawn = computed(() => props.fields.map((field) => (field.key === ON_FAILURE && props.config[ON_FAILURE] !== FAILURE_PORT ? { ...field, help: undefined } : field)))
</script>

<template>
  <FieldGroup :id="id ?? ids" :label="FAILURE_LABEL" :described-by="describedBy ?? ''">
    <div :class="groupedClass">
      <FieldOf v-for="field in drawn" :key="field.key" :field="field" :value="failureShown(field, config)" :id="`${ids}-${field.key}`" :context="FIXED_WORDS_CONTEXT" :siblings="config" @update="emit('set', field.key, failureStored(field, $event))" />
    </div>
  </FieldGroup>
</template>
