<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import type { GraphFieldProps } from './fieldProps'
import NamedRows, { anyTwice, namedTwice, valueField } from './NamedRows.vue'
import NamedTextsRead from './NamedTextsRead.vue'
import StoredOnly from './StoredOnly.vue'
import { namedMap, namedTexts } from './values'
import ValueText from './ValueText.vue'
import { keyMaker, patched } from '../../plain'
import { focusAfter, removeRow } from '../../navigation'
import { invalidSaid } from './faults'
import { useStored } from './stored'
import { heldFrom, heldText, rowsWith, useUnsent } from './unsent'

/**
 * An output's named values, a row a value with its name and its text. Nothing is sent until a row is changed; a row
 * with no name is not written, and of two rows of one name the first is written and the second refused.
 */
const props = defineProps<GraphFieldProps>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean]; history: [step: 'undo' | 'redo']; seal: [] }>()

interface Row {
  key: number
  name: string
  text: string
}

const nextKey = keyMaker()
const first = props.value === undefined ? [] : namedTexts(props.value)
const rows = ref<Row[]>((first ?? []).map((row) => ({ key: nextKey(), ...row })))
const { stored, restart } = useStored(first === null, () => {
  edit([])
  focusAfter(`${props.id}-add`)
})
/** The values read only, read again from `value` whenever it changes. */
const read = computed(() => namedTexts(props.value) ?? [])

const node = computed(() => props.graph.nodes.find((one) => one.id === props.nodeId) ?? null)

const { say, said } = invalidSaid((invalid) => emit('invalid', invalid))

const unsent = useUnsent(() => props.id)
const was = heldFrom(unsent.was(), rowsWith<Omit<Row, 'key'>>('name', 'text'))

if (was !== null && !stored.value) {
  rows.value = was.map(({ name, text }) => ({ key: nextKey(), name, text }))
}

unsent.hold(() => (said.value ? heldText(rows.value.map(({ name, text }) => ({ name, text }))) : null))
onMounted(() => say(was !== null && anyTwice(rows.value)))

function edit(next: Row[]): void {
  rows.value = next

  say(anyTwice(next))

  emit('update', namedMap(next.filter((_, index) => !namedTwice(next, index))))
}

const change = (key: number, part: Partial<Row>): void => edit(patched(rows.value, key, part))

function remove(index: number): void {
  removeRow(rows.value, index, edit, `${props.id}-add`)
}

/** A new row stands last, and is written once it has a name. */
function add(): void {
  const row = { key: nextKey(), name: '', text: '' }

  rows.value = [...rows.value, row]
  focusAfter(`${props.id}-${row.key}-name`)
}
</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="problems.filter((problem) => problem.startsWith(`${field.key} `))" @restart="restart" />

  <NamedTextsRead v-else-if="readOnly" :label="field.label" :rows="read" :node="node" />

  <NamedRows
    v-else
    :id="id"
    :field="field"
    :rows="rows"
    :problems="problems"
    :described-by="describedBy"
    :help="help"
    @name="(key, name) => change(key, { name })"
    @remove="remove"
    @add="add"
  >
    <template #default="{ row }">
      <ValueText
        :field="valueField(field, row)"
        :value="row.text"
        :id="`${id}-${row.key}-value`"
        described-by=""
        :node-id="nodeId"
        :help="null"
        :changed="null"
        :graph="graph"
        :problems="problems"
        :kept="kept"
        :rows="1"
        in-row
        @update="change(row.key, { text: typeof $event === 'string' ? $event : '' })"
        @history="emit('history', $event)"
        @seal="emit('seal')"
      />
    </template>
  </NamedRows>
</template>
