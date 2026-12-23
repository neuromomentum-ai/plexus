<script setup lang="ts">
import { computed } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field } from '../../types'
import { changesOf } from './changes'
import { useFaults } from './faults'
import FieldOf from './FieldOf.vue'
import FieldGroup from './FieldGroup.vue'
import ReadWords from './ReadWords.vue'
import StoredOnly from './StoredOnly.vue'
import { drawsStored, groupFrom, INNER_KINDS, nestedId, readWords, withField } from './values'
import { has } from '../../plain'
import { useStored } from './stored'

/**
 * The fields named in `fields`, set in, stored as one object. A key no field names is kept as stored; a field of a kind
 * a group may not hold is shown as stored. A stored value that is no object is shown as stored.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; context: OptionContext; readOnly?: boolean; nodeId?: string }>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

const { stored, restart } = useStored(!drawsStored('group', props.value), () => {
  start = {}
  emit('update', undefined)
})
const group = computed(() => groupFrom(props.value) ?? {})
/** The object as it was drawn: a field emptied whose key it held with an empty value gets that value back. */
let start = group.value

const inner = computed(() => props.field.fields ?? [])
const drawable = (one: Field): boolean => INNER_KINDS.includes(one.kind)

const made = changesOf(() => group.value)

function set(one: Field, value: unknown): void {
  emit('update', made((now) => withField(now, one, value, { set: has(start, one.key), value: start[one.key] })))
}

const { mark } = useFaults((invalid) => emit('invalid', invalid))

</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="[]" @restart="restart" />
  <ReadWords v-else-if="stored" :label="field.label" :text="readWords(value)" />
  <FieldGroup v-else :id="id" :label="field.label" :described-by="describedBy">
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
        <ReadWords v-else-if="readOnly && group[one.key] !== undefined" :label="one.label" :text="readWords(group[one.key])" />
        <StoredOnly v-else-if="group[one.key] !== undefined" :id="nestedId(id, at)" :label="one.label" :value="group[one.key]" :problems="[]" @restart="set(one, undefined)" />
      </template>
    </div>
  </FieldGroup>
</template>
