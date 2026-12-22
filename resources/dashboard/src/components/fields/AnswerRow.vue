<script lang="ts">
import { newField, withRequired, type AnswerField } from './answer'
import { keyMaker } from '../../plain'

/** A field as the rows hold it: `key` keeps its box, and focus, while it moves; its fields are rows too. */
export type Row = Omit<AnswerField, 'fields'> & { key: number; fields: Row[] }

const nextKey = keyMaker()

/** Fields as rows, each with a key no other row holds. */
export const rowsOf = (fields: readonly AnswerField[]): Row[] => fields.map((field) => ({ ...field, key: nextKey(), fields: rowsOf(field.fields) }))

/** A field as it is added: a required text, unnamed. */
export const newRow = (): Row => rowsOf([newField()])[0]!

/** A level with the field at `index` as it was edited: one made required or not goes where Required puts it. */
export function withEdited(fields: Row[], index: number, next: Row): Row[] {
  const was = fields[index]!
  const edited = fields.map((one, at) => (at === index ? { ...next, required: was.required } : one))

  return next.required === was.required ? edited : withRequired(edited, index, next.required)
}
</script>

<script setup lang="ts">
import { lineIconClass } from '../../style'
import { computed, nextTick, ref } from 'vue'
import { ANSWER, added, moved, typesAt, valueFault, withType, type FieldType } from './answer'
import { FIELD_FAULTS } from './inputFields'
import Note from './Note.vue'
import { borderOf, controlClass, errorClass, labelClass, lineAreaClass, rowButtonClass, rowButtonOffClass } from './style'
import ValueRows from './ValueRows.vue'
import { removedAt } from '../../plain'
import { focusAfter } from '../../navigation'
import { rowControlId } from './ids'

/**
 * One field of an agent's answer, ids `{id}-{key}-{part}`, which edits its group's fields as rows of its own. It stands
 * apart from a flow's input's row, which holds no "What it is", no One of on a number and no list of groups.
 */
const props = defineProps<{
  field: Row
  id: string
  /** Its level, the answer's own fields the first. */
  level: number
  /** The names of the groups it stands in, from the first level down. */
  path: string[]
  /** Whether it is the first and the last of the required fields of its level. */
  first: boolean
  last: boolean
  faults: Map<AnswerField, string[]>
  disabled?: boolean
}>()
const emit = defineEmits<{ update: [field: Row]; move: [by: -1 | 1]; remove: [] }>()

const controlId = (part: string, row: Row = props.field): string => rowControlId(props.id, row.key, part)

const named = (name: string): string => (name === '' ? 'this field' : name)
// A button's name starts with its visible words, then says whose it is: a field inside a group by its path.
const said = computed(() => [...props.path, props.field.name].map(named).join(' › '))

const VALUE_FAULTS: readonly string[] = [ANSWER.notNumber, ANSWER.notWholeNumber]
/** The row's own faults; a value's is said under its box. */
const own = computed(() => (props.faults.get(props.field) ?? []).filter((fault) => !VALUE_FAULTS.includes(fault)))
const nameRefused = computed(() => own.value.some((fault) => fault === FIELD_FAULTS.unnamed || fault === FIELD_FAULTS.twice(props.field.name)))
const emptyGroup = computed(() => own.value.includes(FIELD_FAULTS.emptyGroup(props.field.name)))
const errorId = computed(() => controlId('error'))

const types = computed(() => typesAt(props.level))
/** A type as the choice says it: a group with what it holds, but in the box once chosen. */
const typeWords = (choice: { value: FieldType; label: string; said?: string }): string =>
  choice.said === undefined || choice.value === props.field.type ? choice.label : `${choice.label} (${choice.said})`

const valued = computed(() => props.field.type === 'string' || props.field.type === 'number' || props.field.type === 'integer')
const valueNote = computed(() => (props.field.type === 'number' ? ANSWER.anyNumber : props.field.type === 'integer' ? ANSWER.anyWholeNumber : ANSWER.anyText))
const valueFaultOf = computed(() => (props.field.type === 'string' ? undefined : (text: string) => valueFault(props.field.type, text)))
const grouped = computed(() => props.field.type === 'group' || props.field.type === 'group[]')
const requiredCount = computed(() => props.field.fields.filter((one) => one.required).length)

const set = (part: Partial<Row>): void => emit('update', { ...props.field, ...part })

// An empty "What it is" and an empty One of are folded behind a button; once opened or edited, each stays drawn.
const whatOpen = ref(false)
const valuesOpen = ref(false)
const whatShown = computed(() => whatOpen.value || props.field.what !== '')
const valuesShown = computed(() => valued.value && (valuesOpen.value || props.field.values.length > 0))

function setWhat(what: string): void {
  whatOpen.value = true
  set({ what })
}

function setValues(values: string[]): void {
  valuesOpen.value = true
  set({ values })
}

function openWhat(): void {
  whatOpen.value = true
  focusAfter(controlId('what'))
}

/** One of opened with one empty value, its box focused; a number holds its empty value, which is no number yet. */
function openValues(): void {
  valuesOpen.value = true

  if (props.field.type !== 'string') {
    set({ values: [''] })
  }

  void nextTick(() => document.getElementById(controlId('values'))?.querySelector('input')?.focus())
}

function setRequired(required: boolean): void {
  set({ required })
  focusAfter(controlId('required'))
}

function move(by: -1 | 1): void {
  emit('move', by)
  focusAfter(controlId(by === -1 ? 'up' : 'down'))
}

const setFields = (fields: Row[]): void => set({ fields })

function moveField(index: number, by: -1 | 1): void {
  const next = moved(props.field.fields, index, by)

  if (next !== props.field.fields) {
    setFields(next)
  }
}

function removeField(index: number): void {
  setFields(removedAt(props.field.fields, index))
  focusAfter(controlId('add'))
}

function addField(): void {
  const row = newRow()

  setFields(added(props.field.fields, row))
  focusAfter(controlId('name', row))
}
</script>

<template>
  <fieldset data-inner class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
    <legend class="max-w-full px-1 text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]">{{ field.name === '' ? ANSWER.newField : field.name }}</legend>
    <div class="@container flex min-w-0 flex-col gap-2">
      <div class="grid grid-cols-1 gap-2 @min-[20rem]:grid-cols-2">
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="controlId('name')" :class="labelClass">{{ ANSWER.name }}</label>
          <input
            :id="controlId('name')"
            type="text"
            :value="field.name"
            :disabled="disabled"
            :aria-describedby="nameRefused ? errorId : undefined"
            :aria-invalid="nameRefused ? 'true' : undefined"
            spellcheck="false"
            autocomplete="off"
            autocapitalize="off"
            :class="[controlClass, borderOf(nameRefused), 'font-mono text-[13px]']"
            @input="set({ name: ($event.target as HTMLInputElement).value })"
          />
        </div>
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="controlId('type')" :class="labelClass">{{ ANSWER.type }}</label>
          <select :id="controlId('type')" :disabled="disabled" :class="[controlClass, borderOf(false), 'cursor-pointer']" @change="emit('update', withType(field, ($event.target as HTMLSelectElement).value as FieldType))">
            <option v-for="choice in types" :key="choice.value" :value="choice.value" :selected="choice.value === field.type">{{ typeWords(choice) }}</option>
          </select>
        </div>
      </div>
      <p v-if="own.length > 0" :id="errorId" :class="errorClass">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" :class="lineIconClass"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ own.join(' ') }}</span>
      </p>

      <label :for="controlId('required')" class="flex min-w-0 cursor-pointer items-start gap-2 py-0.5 text-[13px] font-medium leading-[18px] text-ink">
        <input
          :id="controlId('required')"
          type="checkbox"
          :checked="field.required"
          :disabled="disabled"
          :aria-describedby="`${id}-order`"
          class="mt-px size-4 flex-none cursor-pointer accent-ink"
          @change="setRequired(($event.target as HTMLInputElement).checked)"
        />
        <span class="min-w-0 break-words">{{ ANSWER.required }}</span>
      </label>

      <div v-if="whatShown" class="flex min-w-0 flex-col gap-1">
        <label :for="controlId('what')" :class="labelClass">{{ ANSWER.what }}</label>
        <textarea
          :id="controlId('what')"
          :rows="Math.max(1, field.what.split('\n').length)"
          :value="field.what"
          :disabled="disabled"
          :class="[lineAreaClass, borderOf(false)]"
          @input="setWhat(($event.target as HTMLTextAreaElement).value)"
        ></textarea>
      </div>

      <div v-if="valuesShown" class="flex min-w-0 flex-col gap-1">
        <span :class="labelClass">{{ ANSWER.oneOf }}</span>
        <!-- Keyed by the type: a change of type draws the rows again from the values it keeps. -->
        <ValueRows
          :key="field.type"
          :id="controlId('values')"
          :values="field.values"
          opened
          :label="ANSWER.oneOf"
          :named="said"
          :most="50"
          :disabled="disabled"
          :fault="valueFaultOf"
          @update="setValues"
        />
        <Note :id="controlId('values-note')" :text="valueNote" />
      </div>

      <div v-if="grouped" class="flex min-w-0 flex-col gap-2 border-0 border-l-2 border-solid border-line pl-2.5">
        <span :class="labelClass">{{ field.type === 'group' ? ANSWER.itsFields : ANSWER.fieldsOfEachItem }}</span>
        <AnswerRow
          v-for="(one, at) in field.fields"
          :key="one.key"
          :field="one"
          :id="id"
          :level="level + 1"
          :path="[...path, field.name]"
          :first="at === 0"
          :last="at === requiredCount - 1"
          :faults="faults"
          :disabled="disabled"
          @update="setFields(withEdited(field.fields, at, $event))"
          @move="moveField(at, $event)"
          @remove="removeField(at)"
        />
        <div>
          <button :id="controlId('add')" type="button" :disabled="disabled" :aria-describedby="emptyGroup ? errorId : undefined" :class="rowButtonClass" @click="addField">{{ ANSWER.addFieldTo(named(field.name)) }}</button>
        </div>
      </div>

      <div v-if="!whatShown || (valued && !valuesShown)" class="flex flex-wrap gap-2">
        <button v-if="!whatShown" type="button" :disabled="disabled" :aria-label="`${ANSWER.addWhat} ${said}`" :class="rowButtonClass" @click="openWhat">{{ ANSWER.addWhat }}</button>
        <button v-if="valued && !valuesShown" type="button" :disabled="disabled" :aria-label="`${ANSWER.addValues} ${said}`" :class="rowButtonClass" @click="openValues">{{ ANSWER.addValues }}</button>
      </div>

      <div class="flex flex-wrap gap-2">
        <template v-if="field.required">
          <button
            :id="controlId('up')"
            type="button"
            :disabled="disabled"
            :aria-label="`${ANSWER.moveUp} ${said}`"
            :aria-disabled="first ? 'true' : undefined"
            :aria-describedby="`${id}-order`"
            :class="first ? rowButtonOffClass : rowButtonClass"
            @click="move(-1)"
          >
            {{ ANSWER.moveUp }}
          </button>
          <button
            :id="controlId('down')"
            type="button"
            :disabled="disabled"
            :aria-label="`${ANSWER.moveDown} ${said}`"
            :aria-disabled="last ? 'true' : undefined"
            :aria-describedby="`${id}-order`"
            :class="last ? rowButtonOffClass : rowButtonClass"
            @click="move(1)"
          >
            {{ ANSWER.moveDown }}
          </button>
        </template>
        <button type="button" :disabled="disabled" :aria-label="`${ANSWER.remove} ${said}`" :class="rowButtonClass" @click="emit('remove')">{{ ANSWER.remove }}</button>
      </div>
    </div>
  </fieldset>
</template>
