<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Field, TypedName } from '../../types'
import FieldGroup from './FieldGroup.vue'
import NamedTextsRead from './NamedTextsRead.vue'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass, fieldSubheadClass, wideButtonClass } from './style'
import { namedMap, namedTexts } from './values'
import ValueText from './ValueText.vue'
import { keyMaker, patched } from '../../plain'
import { focusAfter, removeRow } from '../../navigation'
import { invalidSaid } from './faults'
import { useStored } from './stored'
import ErrorLine from '../ErrorLine.vue'
import { heldFrom, heldText, rowsWith, useUnsent } from './unsent'

/**
 * An output's named values, a row a value with its name and its text. Nothing is sent until a row is changed; a row
 * with no name is not written, and of two rows of one name the first is written and the second refused.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  help: string | null
  changed: string | null
  graph: Graph
  problems: string[]
  kept?: TypedName[]
  readOnly?: boolean
}>()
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

/** Whether a row before this one has its name. */
const twice = (index: number): boolean => rows.value[index]!.name !== '' && rows.value.slice(0, index).some((row) => row.name === rows.value[index]!.name)
/** The server's sentences of the row's name, as `data.{name} …`. */
const lines = (row: Row): string[] => (row.name === '' ? [] : props.problems.filter((problem) => problem.startsWith(`${props.field.key}.${row.name} `)))

const { say, said } = invalidSaid((invalid) => emit('invalid', invalid))

const unsent = useUnsent(() => props.id)
const was = heldFrom(unsent.was(), rowsWith<Omit<Row, 'key'>>('name', 'text'))

if (was !== null && !stored.value) {
  rows.value = was.map(({ name, text }) => ({ key: nextKey(), name, text }))
}

unsent.hold(() => (said.value ? heldText(rows.value.map(({ name, text }) => ({ name, text }))) : null))
onMounted(() => say(was !== null && rows.value.some((_, index) => twice(index))))

function edit(next: Row[]): void {
  rows.value = next

  say(next.some((_, index) => twice(index)))

  emit('update', namedMap(next.filter((_, index) => !twice(index))))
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

/** A row's value field, known by the row's name so the focus finds its row again when the form is drawn anew, and labelled by it. */
const valueField = (row: Row): Field => ({
  key: row.name === '' ? `${props.field.key}#${row.key}` : `${props.field.key}.${row.name}`,
  label: row.name.trim() === '' ? 'Value' : row.name,
  kind: 'long_text',
  template: true,
})

</script>

<template>
  <StoredOnly v-if="stored && !readOnly" :id="id" :label="field.label" :value="value" :problems="problems.filter((problem) => problem.startsWith(`${field.key} `))" @restart="restart" />

  <NamedTextsRead v-else-if="readOnly" :label="field.label" :rows="read" :node="node" />

  <FieldGroup v-else :id="id" :label="field.label" :described-by="describedBy" :help="help">
    <fieldset v-for="(row, index) in rows" :key="row.key" class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
      <legend class="max-w-full px-1 font-mono text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]">
        <template v-if="row.name !== ''">{{ row.name }}</template><span v-else class="font-sans">New value</span>
      </legend>
      <div class="flex min-w-0 flex-col gap-2">
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="`${id}-${row.key}-name`" :class="fieldSubheadClass">Name</label>
          <input
            :id="`${id}-${row.key}-name`"
            type="text"
            :value="row.name"
            spellcheck="false"
            autocomplete="off"
            autocapitalize="off"
            :aria-invalid="twice(index) || lines(row).length > 0 ? 'true' : undefined"
            :aria-describedby="twice(index) || lines(row).length > 0 ? `${id}-${row.key}-faults` : undefined"
            :class="[controlClass, borderOf(twice(index) || lines(row).length > 0), 'font-mono text-[13px]']"
            @input="change(row.key, { name: ($event.target as HTMLInputElement).value })"
          />
        </div>
        <div v-if="twice(index) || lines(row).length > 0" :id="`${id}-${row.key}-faults`" class="flex min-w-0 flex-col gap-1">
          <ErrorLine v-for="line in [...(twice(index) ? [`Two values are named ${row.name}.`] : []), ...lines(row)]" :key="line" role="alert">{{ line }}</ErrorLine>
        </div>
        <ValueText
          :field="valueField(row)"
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
        <div>
          <button type="button" :aria-label="`Remove ${row.name === '' ? 'this value' : row.name}`" :class="wideButtonClass" @click="remove(index)">Remove</button>
        </div>
      </div>
    </fieldset>

    <div>
      <button :id="`${id}-add`" type="button" :class="wideButtonClass" @click="add">Add a value</button>
    </div>
  </FieldGroup>
</template>
