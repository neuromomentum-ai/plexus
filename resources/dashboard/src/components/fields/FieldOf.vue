<script setup lang="ts">
import { ariaDescribedBy } from './ids'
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
import ReadWords from './ReadWords.vue'
import RowsField from './RowsField.vue'
import StoredOnly from './StoredOnly.vue'
import { fieldHelpClass } from './style'
import TextField from './TextField.vue'
import ToggleField from './ToggleField.vue'
import { provideNamed } from './unsent'
import { INNER_KINDS, readWords } from './values'
import ErrorLine from '../ErrorLine.vue'
import WarnLine from '../WarnLine.vue'

/**
 * One field of the kinds a guard's or a check's field may be, any other as stored, over its help, its holder's `refusal`
 * over the help and its changed line. `waiting` draws the fault with no sentence; of `siblings`, the
 * values beside it, a port reads its node; `nodeId` names the node in a long text's wide view.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; context: OptionContext; siblings: Record<string, unknown>; readOnly?: boolean; nodeId?: string; changed?: string | null; refusal?: string | null; waiting?: boolean }>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

// Its place among the fields beside it is another once the application describes one before it.
provideNamed((id) => (id.startsWith(props.id) ? props.id.replace(/(--field-)\d+$/, (_, stem: string) => stem + props.field.key) + id.slice(props.id.length) : id))

const helpId = `${props.id}-help`
const help = computed(() => (props.field.help === undefined || props.field.help === '' ? null : props.field.help))
const changedId = `${props.id}-changed`
const line = computed(() => props.changed ?? null)
const refusalId = `${props.id}-refusal`
const refusal = computed(() => props.refusal ?? null)
const refused = computed(() => refusal.value !== null || props.waiting === true)
const described = computed(() => {
  const said = [[refusal, refusalId], [help, helpId], [line, changedId]] as const

  return ariaDescribedBy(...said.map(([one, id]) => (one.value === null ? '' : id))) ?? ''
})
const drawn = computed(() => INNER_KINDS.includes(props.field.kind) || props.field.kind === 'group' || props.field.kind === 'rows')
const holds = computed(() => props.field.kind === 'group' || props.field.kind === 'rows')
const words = computed(() => readWords(props.value))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <ReadWords v-if="readOnly && !holds" :label="field.label" :text="words" />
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
      <ErrorLine v-if="refusal !== null" :id="refusalId">{{ refusal }}</ErrorLine>
      <p v-if="help !== null" :id="helpId" :class="fieldHelpClass">{{ help }}</p>
      <WarnLine v-if="line !== null" warn wrap :id="changedId">{{ line }}</WarnLine>
    </template>
    <StoredOnly v-else-if="value !== undefined" :id="id" :label="field.label" :value="value" :problems="[]" @restart="emit('update', undefined)" />
  </div>
</template>
