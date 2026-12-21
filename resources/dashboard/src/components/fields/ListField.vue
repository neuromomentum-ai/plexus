<script setup lang="ts">
import { computed, ref } from 'vue'
import type { Field } from '../../types'
import StoredOnly from './StoredOnly.vue'
import { labelClass } from './style'
import ValueRows from './ValueRows.vue'
import { drawsStored, textsFrom } from './values'

/** A list of texts, a row a text; with `of: 'pattern'` a row a pattern. A stored value that is no list of texts is shown as stored. */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string }>()
const emit = defineEmits<{ update: [value: unknown] }>()

const stored = ref(!drawsStored('list', props.value))
const values = computed(() => textsFrom(props.value) ?? [])

/** The stored value is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  emit('update', undefined)
}
</script>

<template>
  <StoredOnly v-if="stored" :id="id" :label="field.label" :value="value" :problems="[]" @restart="restart" />
  <div v-else class="flex min-w-0 flex-col gap-1">
    <span :class="labelClass">{{ field.label }}</span>
    <ValueRows
      :id="id"
      :values="values"
      :label="field.label"
      :mono="field.of === 'pattern'"
      :add="field.add ?? 'Add a text'"
      :aria-describedby="describedBy || undefined"
      @update="emit('update', $event)"
    />
  </div>
</template>
