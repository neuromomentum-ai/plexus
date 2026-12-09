<script setup lang="ts">
import { computed } from 'vue'
import { optionsOf, type OptionContext } from '../../registry'
import type { Field } from '../../types'
import Note from './Note.vue'
import { borderOf, controlClass, labelClass } from './style'
import { choiceOptions, STORED_OPTION, textFrom, textNote, textShown } from './values'

const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; context: OptionContext }>()
const emit = defineEmits<{ update: [value: unknown] }>()

/** A model is typed and the list only suggests; every other choice is made from its list. */
const typed = computed(() => props.field.options === 'models')
const offered = computed(() => optionsOf(props.field, props.context))
const chosen = computed(() => choiceOptions(props.value, offered.value, props.field.options))
const current = computed(() => (props.value === undefined ? '' : typeof props.value === 'string' ? props.value : STORED_OPTION))

// A typed model that is no text is shown as an empty box with a note; the select shows it as an option of its own.
const note = computed(() => (typed.value ? textNote(props.value) : null))
const noteId = `${props.id}-note`
const described = computed(() => [props.describedBy, note.value === null ? '' : noteId].filter((part) => part !== '').join(' ') || undefined)

/** Choosing the option that stands for the stored value changes nothing: it is already what is stored. */
function chosenFrom(value: string): void {
  if (value !== STORED_OPTION) {
    emit('update', textFrom(value))
  }
}
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="labelClass">{{ field.label }}</label>
    <template v-if="typed">
      <input
        :id="id"
        type="text"
        :list="`${id}-suggestions`"
        :value="textShown(value)"
        :aria-describedby="described"
        autocomplete="off"
        spellcheck="false"
        :class="[controlClass, borderOf(false)]"
        @input="emit('update', textFrom(($event.target as HTMLInputElement).value))"
      />
      <datalist :id="`${id}-suggestions`">
        <option v-for="option in offered" :key="option.value" :value="option.value">{{ option.label === option.value ? '' : option.label }}</option>
      </datalist>
    </template>
    <select
      v-else
      :id="id"
      :aria-describedby="described"
      :class="[controlClass, borderOf(false), 'cursor-pointer']"
      @change="chosenFrom(($event.target as HTMLSelectElement).value)"
    >
      <option value="" :selected="current === ''">Not set</option>
      <option v-for="option in chosen" :key="option.value" :value="option.value" :selected="option.value === current">{{ option.label }}</option>
    </select>
    <Note v-if="note !== null" :id="noteId" :text="note" />
  </div>
</template>
