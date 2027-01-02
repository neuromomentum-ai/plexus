<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { textBoxOf } from '../../navigation'
import { textFieldOf } from '../../values/given'
import ErrorLine from '../ErrorLine.vue'
import type { GraphFieldProps } from './fieldProps'
import { typeName } from './inputFields'
import { borderOf, controlClass, labelClass, wideButtonClass } from './style'
import { namedMap, namedTexts } from './values'
import ValueText from './ValueText.vue'

/**
 * The arguments of a tool that does not say them: a text with values for each stored one, and a box to add one by its
 * name. An emptied argument is not written.
 */
const props = defineProps<Omit<GraphFieldProps, 'help' | 'describedBy' | 'changed'>>()
const emit = defineEmits<{ update: [value: unknown]; history: [step: 'undo' | 'redo']; seal: [] }>()

interface Row {
  name: string
  text: string
}

const rows = ref<Row[]>(namedTexts(props.value ?? null) ?? [])

function typed(name: string, text: unknown): void {
  rows.value = rows.value.map((row) => (row.name === name ? { name, text: typeof text === 'string' ? text : '' } : row))
  emit('update', namedMap(rows.value.filter((row) => row.text !== '')))
}

/** The name typed in the box: a row of its own, written once its text is typed. */
const adding = ref('')
/** Whether "Add an argument" was pressed with no name typed. */
const nameless = ref(false)

/** A new name gets a row; a name already held takes the focus to its editor. */
function add(): void {
  const name = adding.value
  const held = rows.value.findIndex((row) => row.name === name)
  nameless.value = name === ''

  if (nameless.value) {
    return
  }

  adding.value = ''

  if (held !== -1) {
    void nextTick(() => textBoxOf(`${props.id}-held-${held}-label`)?.focus())

    return
  }

  rows.value = [...rows.value, { name, text: '' }]
}

/** The word beside each argument: what is written for it is a text. */
const TEXT = typeName('string')
</script>

<template>
  <ValueText
    v-for="(row, at) in rows"
    :key="row.name"
    :field="textFieldOf(field.key, row.name)"
    :value="row.text"
    :id="`${id}-held-${at}`"
    described-by=""
    :node-id="nodeId"
    :help="null"
    :type="TEXT"
    :changed="null"
    :graph="graph"
    :problems="problems"
    :kept="kept"
    :rows="1"
    code
    in-row
    @update="typed(row.name, $event)"
    @history="emit('history', $event)"
    @seal="emit('seal')"
  />
  <div class="flex min-w-0 flex-col gap-1">
    <label :for="`${id}-adding`" :class="labelClass">Argument</label>
    <div class="flex min-w-0 flex-wrap items-center gap-2">
      <input
        :id="`${id}-adding`"
        v-model="adding"
        type="text"
        spellcheck="false"
        autocomplete="off"
        autocapitalize="off"
        :aria-invalid="nameless ? 'true' : undefined"
        :aria-describedby="nameless ? `${id}-nameless` : undefined"
        :class="[controlClass, borderOf(nameless), 'min-w-[8rem] flex-1 font-mono text-[13px]']"
        @input="nameless = false"
        @keydown.enter.prevent="add"
      />
      <button type="button" :class="wideButtonClass" @click="add">Add an argument</button>
    </div>
    <ErrorLine v-if="nameless" :id="`${id}-nameless`" role="alert">Type the name of the argument first.</ErrorLine>
  </div>
</template>
