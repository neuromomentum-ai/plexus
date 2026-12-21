<script setup lang="ts">
import { computed, ref } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field } from '../../types'
import { useFaults } from './faults'
import FieldOf from './FieldOf.vue'
import StoredOnly from './StoredOnly.vue'
import { labelClass, noteClass } from './style'
import { drawsStored, groupFrom, has, INNER_KINDS, nestedId, readWords, withField } from './values'

/**
 * The fields named in `fields`, set in, stored as one object. A key no field names is kept as stored; a field of a kind
 * a group may not hold is shown as stored. A stored value that is no object is shown as stored.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; context: OptionContext; readOnly?: boolean; nodeId?: string }>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

const stored = ref(!drawsStored('group', props.value))
const group = computed(() => groupFrom(props.value) ?? {})
/** The object as it was drawn: a field emptied whose key it held with an empty value gets that value back. */
let start = group.value

const inner = computed(() => props.field.fields ?? [])
const drawable = (one: Field): boolean => INNER_KINDS.includes(one.kind)

function set(one: Field, value: unknown): void {
  emit('update', withField(group.value, one, value, { set: has(start, one.key), value: start[one.key] }))
}

const { mark } = useFaults((invalid) => emit('invalid', invalid))

/** The stored value is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  start = {}
  emit('update', undefined)
}

const labelId = `${props.id}-label`
</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="[]" @restart="restart" />
  <div v-else-if="stored" class="flex min-w-0 flex-col gap-0.5">
    <span :class="labelClass">{{ field.label }}</span>
    <p :class="[noteClass, 'whitespace-pre-wrap']">{{ readWords(value) }}</p>
  </div>
  <div v-else :id="id" role="group" :aria-labelledby="labelId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-2">
    <span :id="labelId" :class="labelClass">{{ field.label }}</span>
    <div class="flex min-w-0 flex-col gap-3 border-0 border-l-2 border-solid border-line pl-3">
      <template v-for="(one, at) in inner" :key="one.key">
        <FieldOf
          v-if="drawable(one)"
          :field="one"
          :value="group[one.key]"
          :id="nestedId(id, at)"
          :context="context"
          :siblings="group"
          :read-only="readOnly"
          :node-id="nodeId"
          @update="set(one, $event)"
          @invalid="mark(one.key, $event)"
        />
        <div v-else-if="readOnly && group[one.key] !== undefined" class="flex min-w-0 flex-col gap-0.5">
          <span :class="labelClass">{{ one.label }}</span>
          <p :class="[noteClass, 'whitespace-pre-wrap']">{{ readWords(group[one.key]) }}</p>
        </div>
        <StoredOnly v-else-if="group[one.key] !== undefined" :id="nestedId(id, at)" :label="one.label" :value="group[one.key]" :problems="[]" @restart="set(one, undefined)" />
      </template>
    </div>
  </div>
</template>
