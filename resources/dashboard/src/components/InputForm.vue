<script setup lang="ts">
import { computed, ref } from 'vue'
import { RUN_INPUT } from '../runInput'
import { kindOf, ownOf, placed, problemsAt, type FieldState, type FormState } from '../runInputForm'
import type { InputField } from './fields/inputFields'
import FieldLabel from './fields/FieldLabel.vue'
import FieldName from './fields/FieldName.vue'
import { groupBoxClass, labelClass } from './fields/style'
import { ariaDescribedBy } from './fields/ids'
import ErrorLine from './ErrorLine.vue'
import GivenControl from './GivenControl.vue'

/**
 * The form of a list: a control a field, in the list's order, a group's fields and an item's inside a box of their own.
 * Problems come keyed by path (`items.1.title`) and stand under the control they name.
 */
const props = defineProps<{
  /** The id the controls' ids are made of; with `path`, the whole id of the group or the item the fields are of. */
  id: string
  fields: InputField[]
  modelValue: FormState
  problems: Record<string, string[]>
  heading?: string
  /** The place of these fields inside the input: given for a group's and an item's own fields, which draw no heading. */
  path?: string[]
  /** The id of a note under the form that describes it whole, such as the line of the keys it does not show. */
  note?: string
  /** Drawn with no heading and no group of its own, under a box of the caller's that heads it: a chat turn's text. */
  bare?: boolean
}>()
const emit = defineEmits<{ 'update:modelValue': [state: FormState] }>()

const nested = computed(() => props.path !== undefined)
const pathOf = (field: InputField): string[] => [...(props.path ?? []), field.name]
// A path's dot, so that `order-id` and `order.id` are two ids. No name in a list, a record or a flow's output holds one;
// a key kept of an event may.
const controlId = (field: InputField): string => (nested.value ? `${props.id}.${field.name}` : `${props.id}-field-${field.name}`)

const problemsOf = (field: InputField): string[] => problemsAt(props.problems, pathOf(field), field)

/** A group's and a list's box is described by its problems alone. */
const describedBy = (field: InputField): string | undefined => ariaDescribedBy(problemsOf(field).length > 0 ? `${controlId(field)}--problem` : null)

// A field the state does not hold is drawn empty.
const stateOf = (field: InputField): FieldState => ownOf(props.modelValue, field.name) ?? { text: '' }

const set = (field: InputField, state: FieldState): void => emit('update:modelValue', { ...props.modelValue, [field.name]: state })

/** At the top: the problems whose path names no place the form draws, said below it. */
const elsewhere = computed(() => (nested.value ? [] : Object.entries(props.problems).flatMap(([path, lines]) => (placed(props.fields, props.modelValue, path) ? [] : lines))))

/** The fields drawn: a group with no field of its own is no box, unless a problem is said of it. */
const drawn = computed(() => props.fields.filter((field) => kindOf(field) !== 'group' || field.fields.length > 0 || problemsOf(field).length > 0))

const headingId = `${props.id}-heading`
const root = ref<HTMLElement | null>(null)

defineExpose({ focus: () => root.value?.querySelector<HTMLElement>('input, textarea, select, button')?.focus() })
</script>

<template>
  <div
    ref="root"
    :role="nested || bare ? undefined : 'group'"
    :aria-labelledby="nested || bare ? undefined : headingId"
    :aria-describedby="nested || bare ? undefined : note"
    class="flex min-w-0 flex-col gap-3"
  >
    <span v-if="!nested && !bare" :id="headingId" :class="labelClass">{{ heading ?? RUN_INPUT.label }}</span>

    <template v-for="field in drawn" :key="field.name">
      <fieldset v-if="kindOf(field) === 'group' || kindOf(field) === 'items'" :aria-describedby="describedBy(field)" :class="groupBoxClass">
        <legend class="max-w-full px-1 [overflow-wrap:anywhere]">
          <FieldName :field="field" />
        </legend>
        <GivenControl :id="controlId(field)" :field="field" :model-value="stateOf(field)" :problems="problems" :path="pathOf(field)" @update:model-value="set(field, $event)" />
      </fieldset>

      <div v-else class="flex min-w-0 flex-col gap-1">
        <FieldLabel :id="controlId(field)" :field="field" />
        <GivenControl :id="controlId(field)" :field="field" :model-value="stateOf(field)" :problems="problems" :path="pathOf(field)" @update:model-value="set(field, $event)" />
      </div>
    </template>

    <ErrorLine v-if="elsewhere.length > 0" :id="`${id}-elsewhere`" role="alert" bare>{{ elsewhere.join(' ') }}</ErrorLine>
  </div>
</template>
