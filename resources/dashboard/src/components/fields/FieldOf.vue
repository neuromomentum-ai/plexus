<script setup lang="ts">
import { lineIconClass } from '../../style'
import { computed } from 'vue'
import type { OptionContext } from '../../registry'
import type { Field } from '../../types'
import ChoiceField from './ChoiceField.vue'
import DurationField from './DurationField.vue'
import GroupField from './GroupField.vue'
import ListField from './ListField.vue'
import LongTextField from './LongTextField.vue'
import NodeField from './NodeField.vue'
import NumberField from './NumberField.vue'
import PatternField from './PatternField.vue'
import PortField from './PortField.vue'
import RowsField from './RowsField.vue'
import StoredOnly from './StoredOnly.vue'
import { errorClass, labelClass, noteClass } from './style'
import TextField from './TextField.vue'
import ToggleField from './ToggleField.vue'
import { INNER_KINDS, readWords } from './values'

/**
 * One field of the kinds a guard's or a check's field may be, its help, its holder's `refusal` and its changed line under
 * it. `waiting` draws it in its fault state with no sentence. `siblings` are the values beside it, of which a port reads
 * its node; `nodeId` names the node in a long text's wide view. Another kind is shown as stored.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; context: OptionContext; siblings: Record<string, unknown>; readOnly?: boolean; nodeId?: string; changed?: string | null; refusal?: string | null; waiting?: boolean }>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

const helpId = `${props.id}-help`
const help = computed(() => (props.field.help === undefined || props.field.help === '' ? null : props.field.help))
const changedId = `${props.id}-changed`
const line = computed(() => props.changed ?? null)
const refusalId = `${props.id}-refusal`
const refusal = computed(() => props.refusal ?? null)
const refused = computed(() => refusal.value !== null || props.waiting === true)
const described = computed(() => [help.value === null ? '' : helpId, refusal.value === null ? '' : refusalId, line.value === null ? '' : changedId].filter((part) => part !== '').join(' '))
const drawn = computed(() => INNER_KINDS.includes(props.field.kind) || props.field.kind === 'group' || props.field.kind === 'rows')
const holds = computed(() => props.field.kind === 'group' || props.field.kind === 'rows')
const words = computed(() => readWords(props.value))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <div v-if="readOnly && !holds" class="flex min-w-0 flex-col gap-0.5">
      <span :class="labelClass">{{ field.label }}</span>
      <p :class="[noteClass, 'whitespace-pre-wrap']">{{ words }}</p>
    </div>
    <template v-else-if="drawn">
      <TextField v-if="field.kind === 'text'" :field="field" :value="value" :id="id" :described-by="described" :refused="refused" @update="emit('update', $event)" />
      <LongTextField v-else-if="field.kind === 'long_text'" :field="field" :value="value" :id="id" :described-by="described" :node-id="nodeId ?? ''" :help="help" :changed="line" :refused="refused" @update="emit('update', $event)" />
      <NumberField v-else-if="field.kind === 'number'" :field="field" :value="value" :id="id" :described-by="described" :refused="refused" @update="emit('update', $event)" @invalid="emit('invalid', $event)" />
      <ToggleField v-else-if="field.kind === 'toggle'" :field="field" :value="value" :id="id" :described-by="described" :refused="refused" @update="emit('update', $event)" />
      <ChoiceField v-else-if="field.kind === 'choice'" :field="field" :value="value" :id="id" :described-by="described" :context="context" :refused="refused" @update="emit('update', $event)" />
      <ListField v-else-if="field.kind === 'list'" :field="field" :value="value" :id="id" :described-by="described" @update="emit('update', $event)" />
      <DurationField v-else-if="field.kind === 'duration'" :field="field" :value="value" :id="id" :described-by="described" :refused="refused" @update="emit('update', $event)" @invalid="emit('invalid', $event)" />
      <PatternField v-else-if="field.kind === 'pattern'" :field="field" :value="value" :id="id" :described-by="described" :refused="refused" @update="emit('update', $event)" />
      <NodeField v-else-if="field.kind === 'node'" :field="field" :value="value" :id="id" :described-by="described" :context="context" :refused="refused" @update="emit('update', $event)" />
      <PortField v-else-if="field.kind === 'port'" :field="field" :value="value" :id="id" :described-by="described" :context="context" :siblings="siblings" :refused="refused" @update="emit('update', $event)" />
      <GroupField
        v-else-if="field.kind === 'group'"
        :field="field"
        :value="value"
        :id="id"
        :described-by="described"
        :context="context"
        :read-only="readOnly"
        :node-id="nodeId"
        @update="emit('update', $event)"
        @invalid="emit('invalid', $event)"
      />
      <RowsField v-else :field="field" :value="value" :id="id" :described-by="described" :context="context" :read-only="readOnly" :node-id="nodeId" @update="emit('update', $event)" @invalid="emit('invalid', $event)" />
      <p v-if="help !== null" :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>
      <p v-if="refusal !== null" :id="refusalId" :class="errorClass">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" :class="lineIconClass"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ refusal }}</span>
      </p>
      <p v-if="line !== null" :id="changedId" :class="[noteClass, 'flex items-start gap-1.5 text-warn-ink']">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
      </p>
    </template>
    <StoredOnly v-else-if="value !== undefined" :id="id" :label="field.label" :value="value" :problems="[]" @restart="emit('update', undefined)" />
  </div>
</template>
