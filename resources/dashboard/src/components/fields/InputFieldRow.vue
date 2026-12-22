<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { ANSWER } from './answer'
import { typeChoice, type InputField } from './inputFields'
import Note from './Note.vue'
import { borderOf, controlClass, fieldSubheadClass, rowButtonClass, rowButtonOffClass } from './style'
import ValueRows from './ValueRows.vue'
import { rowControlId } from './ids'

/** A field as the rows hold it: `key` keeps its box, and focus, while it moves. */
export type Row = Omit<InputField, 'fields'> & { key: number; fields: Row[] }

/**
 * One field of a trigger's input, at the top or inside a group: its controls, ids `{id}-{key}-{part}`, and what is
 * edited sent up. A group's own rows stand in the slot.
 */
const props = defineProps<{
  row: Row
  at: number
  count: number
  choices: { value: string; label: string }[]
  id: string
  /** The field as its buttons name it: its name, or its path inside a group. */
  named: string
  refused: boolean
  describedBy: string | undefined
  orderId: string
}>()
const emit = defineEmits<{ name: [name: string]; type: [choice: string]; required: [required: boolean]; values: [values: string[]]; move: [by: -1 | 1]; remove: [] }>()

const controlId = (part: string): string => rowControlId(props.id, props.row.key, part)


/** A text that is no list can be one of values; the box opens on a press or an edit, and stays while the panel is drawn. */
const valued = computed(() => props.row.type === 'string' && !props.row.list)
const valuesOpen = ref(false)
const valuesShown = computed(() => valued.value && (valuesOpen.value || props.row.values.length > 0))

function openValues(): void {
  valuesOpen.value = true
  void nextTick(() => document.getElementById(controlId('values'))?.querySelector('input')?.focus())
}

function setValues(values: string[]): void {
  valuesOpen.value = true
  emit('values', values)
}
</script>

<template>
  <fieldset class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
    <legend class="max-w-full px-1 text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]">{{ row.name === '' ? 'New field' : row.name }}</legend>
    <div class="@container flex min-w-0 flex-col gap-2">
      <div class="grid grid-cols-1 gap-2 @min-[20rem]:grid-cols-2">
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="controlId('name')" :class="fieldSubheadClass">Name</label>
          <input
            :id="controlId('name')"
            type="text"
            :value="row.name"
            :aria-describedby="describedBy"
            :aria-invalid="refused ? 'true' : undefined"
            spellcheck="false"
            autocomplete="off"
            autocapitalize="off"
            :class="[controlClass, borderOf(refused), 'font-mono text-[13px]']"
            @input="emit('name', ($event.target as HTMLInputElement).value)"
          />
        </div>
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="controlId('type')" :class="fieldSubheadClass">Type</label>
          <select :id="controlId('type')" :aria-describedby="describedBy" :class="[controlClass, borderOf(false), 'cursor-pointer']" @change="emit('type', ($event.target as HTMLSelectElement).value)">
            <option v-for="choice in choices" :key="choice.value" :value="choice.value" :selected="choice.value === typeChoice(row)">{{ choice.label }}</option>
          </select>
        </div>
      </div>

      <label :for="controlId('required')" class="flex min-w-0 cursor-pointer items-start gap-2 py-0.5 text-[13px] font-medium leading-[18px] text-ink">
        <input
          :id="controlId('required')"
          type="checkbox"
          :checked="row.required"
          :aria-describedby="describedBy"
          class="mt-px size-4 flex-none cursor-pointer accent-ink"
          @change="emit('required', ($event.target as HTMLInputElement).checked)"
        />
        <span class="min-w-0 break-words">Required</span>
      </label>

      <div v-if="valuesShown" class="flex min-w-0 flex-col gap-1">
        <span :class="fieldSubheadClass">One of</span>
        <ValueRows :id="controlId('values')" :values="row.values" label="One of" opened :most="50" @update="setValues" />
        <Note :id="controlId('values-note')" text="With none, any text." />
      </div>

      <div v-if="row.type === 'group'" class="flex min-w-0 flex-col gap-2">
        <span :class="fieldSubheadClass">Its fields</span>
        <slot />
      </div>

      <div v-if="valued && !valuesShown" class="flex flex-wrap gap-2">
        <button type="button" :aria-label="`${ANSWER.addValues} ${named}`" :class="rowButtonClass" @click="openValues">{{ ANSWER.addValues }}</button>
      </div>

      <div class="flex flex-wrap gap-2">
        <button
          :id="controlId('up')"
          type="button"
          :aria-label="`Move up ${named}`"
          :aria-disabled="at === 0 ? 'true' : undefined"
          :aria-describedby="orderId"
          :class="at === 0 ? rowButtonOffClass : rowButtonClass"
          @click="emit('move', -1)"
        >
          Move up
        </button>
        <button
          :id="controlId('down')"
          type="button"
          :aria-label="`Move down ${named}`"
          :aria-disabled="at === count - 1 ? 'true' : undefined"
          :aria-describedby="orderId"
          :class="at === count - 1 ? rowButtonOffClass : rowButtonClass"
          @click="emit('move', 1)"
        >
          Move down
        </button>
        <button type="button" :aria-label="`Remove ${named}`" :class="rowButtonClass" @click="emit('remove')">Remove</button>
      </div>
    </div>
  </fieldset>
</template>
