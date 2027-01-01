<script setup lang="ts">
import { useId } from 'vue'
import { FIXED_WORDS_CONTEXT } from '../registry'
import type { Field } from '../types'
import { problemsOf } from './fields/faults'
import FieldOf from './fields/FieldOf.vue'
import { FAILURE_LABEL, failureShown, failureStored } from './fields/values'

/**
 * The choices of what a failed step does, under the head that names them. A value that is none of those stored is
 * shown as stored.
 */
defineProps<{
  fields: Field[]
  config: Record<string, unknown>
  problems?: string[]
  id?: string
  describedBy?: string
}>()
const emit = defineEmits<{ set: [key: string, value: unknown] }>()

const ids = useId()
</script>

<template>
  <div
    :id="id ?? ids"
    role="group"
    :aria-label="FAILURE_LABEL"
    :aria-describedby="describedBy || undefined"
    class="flex min-w-0 flex-col gap-4"
  >
    <FieldOf
      v-for="field in fields"
      :key="field.key"
      :field="field"
      :value="failureShown(field, config)"
      :id="`${id ?? ids}-${field.key}`"
      :context="FIXED_WORDS_CONTEXT"
      :siblings="config"
      :refusal="problemsOf(problems ?? [], field.key, true)[0]"
      @update="emit('set', field.key, failureStored(field, $event))"
    />
  </div>
</template>
