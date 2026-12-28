<script setup lang="ts">
import { ariaDescribedBy } from './ids'
import { computed } from 'vue'
import { optionsOf, type OptionContext } from '../../registry'
import type { Field } from '../../types'
import { MODEL_WORDS, modelGroups } from './model'
import FieldBox from './FieldBox.vue'
import Note from './Note.vue'
import { borderOf, controlClass } from './style'
import { choiceOptions, STORED_OPTION, textFrom } from './values'

const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  context: OptionContext
  /** The words of choosing none; Not set when left out, and the provider's or the SDK's default for a model or a provider. */
  none?: string
  /** Only on the models: a model must be chosen, so there is no provider's default. */
  requireModel?: boolean
  /** Draws the select in its fault state, for a sentence said under it by its holder. */
  refused?: boolean
}>()
const emit = defineEmits<{ update: [value: unknown] }>()

const models = computed(() => props.field.options === 'models')
/** A model and a provider are chosen from what Settings and config/ai.php hold; a stored one they lack is kept apart and said. */
const named = computed(() => models.value || props.field.options === 'providers')
const offered = computed(() => optionsOf(props.field, props.context))
const current = computed(() => (props.value === undefined ? '' : typeof props.value === 'string' ? props.value : STORED_OPTION))
const noneWords = computed(() => props.none ?? (models.value ? MODEL_WORDS.providersDefault : named.value ? MODEL_WORDS.sdksDefault : 'Not set'))
const noNone = computed(() => models.value && props.requireModel === true)
/** The default of a fixed list, which the field stands on while nothing is stored; null for any other choice. */
const standing = computed(() => (typeof props.field.options !== 'string' && offered.value.some((option) => option.value === props.field.default) ? (props.field.default ?? null) : null))
const chosen = computed(() => (current.value === '' ? (standing.value ?? '') : current.value))

const listed = computed(() =>
  models.value
    ? modelGroups(offered.value, props.context.registry?.model_details ?? [])
    : { alone: named.value ? offered.value : choiceOptions(props.value, offered.value, props.field.options), groups: [] },
)

/** The stored value a model's or a provider's list lacks, kept chosen under its own heading; null where the list holds it. */
const kept = computed(() => {
  if (!named.value || current.value === '' || offered.value.some((option) => option.value === current.value)) {
    return null
  }

  return current.value === STORED_OPTION ? { value: STORED_OPTION, label: `${JSON.stringify(props.value)} (not a name)` } : { value: current.value, label: current.value }
})

/** What is said of a kept name: Settings or config/ai.php lacks it. A model turned off in Settings is not lacking. */
const note = computed(() => {
  if (kept.value === null || kept.value.value === STORED_OPTION) {
    return null
  }

  if (!models.value) {
    return MODEL_WORDS.providerLacking
  }

  return props.context.registry?.model_details?.some((detail) => detail.model === kept.value!.value) === true ? null : MODEL_WORDS.modelLacking
})
const noteId = `${props.id}-note`
const described = computed(() => ariaDescribedBy(props.describedBy, note.value === null ? '' : noteId))

/** Choosing the option that stands for the stored value changes nothing: it is already what is stored. */
function chosenFrom(value: string): void {
  if (value !== STORED_OPTION) {
    emit('update', value === standing.value ? undefined : textFrom(value))
  }
}
</script>

<template>
  <FieldBox :id="id" :label="field.label">
    <select :id="id" :aria-describedby="described" :aria-invalid="refused === true ? 'true' : undefined" :class="[controlClass, borderOf(refused === true), 'cursor-pointer']" @change="chosenFrom(($event.target as HTMLSelectElement).value)">
      <option v-if="!noNone && standing === null" value="" :selected="current === ''">{{ noneWords }}</option>
      <option v-else-if="noNone && current === ''" value="" disabled selected hidden></option>
      <option v-for="option in listed.alone" :key="option.value" :value="option.value" :selected="option.value === chosen">{{ option.label }}</option>
      <optgroup v-for="group in listed.groups" :key="group.provider" :label="group.provider">
        <option v-for="option in group.options" :key="option.value" :value="option.value" :selected="option.value === current">{{ option.label }}</option>
      </optgroup>
      <optgroup v-if="kept !== null" :label="MODEL_WORDS.stored">
        <option :value="kept.value" selected>{{ kept.label }}</option>
      </optgroup>
    </select>
    <Note v-if="note !== null" :id="noteId" :text="note" />
  </FieldBox>
</template>
