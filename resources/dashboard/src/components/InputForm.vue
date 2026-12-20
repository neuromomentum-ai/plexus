<script setup lang="ts">
import { computed, nextTick, ref, type Directive } from 'vue'
import { RUN_INPUT } from '../runInput'
import { itemAdded, itemMoved, itemRemoved, kindOf, NOT_GIVEN, ownOf, placed, YES_OR_NO, type FieldState, type FormState, type ItemsState } from '../runInputForm'
import { typeWords, type InputField } from './fields/inputFields'
import { borderOf, controlClass, errorClass, labelClass, lineAreaClass, noteClass } from './fields/style'
import ValueRows from './fields/ValueRows.vue'

/**
 * The form of a list: a control a field, in the list's order, a group's fields and an item's inside a box of their own.
 * Problems come keyed by path (`items.1.title`) and stand under the control they name.
 */
const props = defineProps<{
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

const NOT_GIVEN_HELP = 'Left at "Not given", the run is not given it.'
const ANY_HELP = 'Its type is not named, so it is given as a number where it reads as one, else as a text.'

const nested = computed(() => props.path !== undefined)
const pathOf = (field: InputField): string[] => [...(props.path ?? []), field.name]
const keyOf = (field: InputField): string => pathOf(field).join('.')
const controlId = (field: InputField): string => `${props.id}-field-${pathOf(field).join('-')}`
const itemId = (field: InputField, at: number): string => `${controlId(field)}-${at}`

/** The problems of a field: its own, and for a list of values those of each value. */
function problemsOf(field: InputField): string[] {
  const key = keyOf(field)
  const kind = kindOf(field)

  return Object.entries(props.problems).flatMap(([path, lines]) => (path === key || (kind !== 'group' && kind !== 'items' && path.startsWith(`${key}.`)) ? lines : []))
}

/** A field's type in words; ticks leave their values out, since each value stands beside its tick. */
const wordsOf = (field: InputField): string => typeWords(kindOf(field) === 'ticks' ? { ...field, values: [] } : field)

const helpOf = (field: InputField): string | null => (kindOf(field) === 'any' ? ANY_HELP : kindOf(field) === 'choice' && !field.required ? NOT_GIVEN_HELP : null)

function describedBy(field: InputField): string | undefined {
  const ids = [helpOf(field) !== null ? `${controlId(field)}--help` : null, problemsOf(field).length > 0 ? `${controlId(field)}--problem` : null].filter((id) => id !== null)

  return ids.length > 0 ? ids.join(' ') : undefined
}

const stateOf = (field: InputField): FieldState => ownOf(props.modelValue, field.name)!
const textOf = (field: InputField): string => {
  const state = stateOf(field)

  return state !== undefined && 'text' in state ? state.text : ''
}
const choiceOf = (field: InputField): string => {
  const state = stateOf(field)

  return state !== undefined && 'choice' in state ? state.choice : NOT_GIVEN
}
const valuesOf = (field: InputField): string[] => {
  const state = stateOf(field)

  return state !== undefined && 'values' in state ? state.values : []
}
const tickedOf = (field: InputField): string[] => {
  const state = stateOf(field)

  return state !== undefined && 'ticked' in state ? state.ticked : []
}
const groupOf = (field: InputField): FormState => {
  const state = stateOf(field)

  return state !== undefined && 'group' in state ? state.group : {}
}
const itemsOf = (field: InputField): ItemsState => {
  const state = stateOf(field)

  return state !== undefined && 'items' in state ? state : { items: [] }
}

/**
 * The choices of a field: first "Not given" where it is not required, "Choose" where it is and nothing is chosen;
 * last a stored value its list does not hold.
 */
function choicesOf(field: InputField): { value: string; label: string }[] {
  const listed = field.type === 'boolean' ? [...YES_OR_NO] : field.values.map((value) => ({ value, label: value }))
  const chosen = choiceOf(field)
  const stray = chosen !== NOT_GIVEN && !listed.some((one) => one.value === chosen) ? [{ value: chosen, label: chosen }] : []
  const none = !field.required ? [{ value: NOT_GIVEN, label: 'Not given' }] : chosen === NOT_GIVEN ? [{ value: NOT_GIVEN, label: 'Choose' }] : []

  return [...none, ...listed, ...stray]
}

const set = (field: InputField, state: FieldState): void => emit('update:modelValue', { ...props.modelValue, [field.name]: state })

function setGroup(field: InputField, group: FormState): void {
  const state = stateOf(field)

  set(field, { ...(state !== undefined && 'group' in state ? state : {}), group })
}

/** The ticked values in the order of the field's values, any stored value it does not hold after them. */
function tick(field: InputField, value: string, on: boolean): void {
  const ticked = new Set(tickedOf(field))

  if (on) {
    ticked.add(value)
  } else {
    ticked.delete(value)
  }

  set(field, { ticked: [...field.values.filter((one) => ticked.has(one)), ...[...ticked].filter((one) => !field.values.includes(one))] })
}

function setItem(field: InputField, at: number, item: FormState): void {
  const state = itemsOf(field)

  set(field, { ...state, items: state.items.map((one, index) => (index === at ? item : one)) })
}

/** The control a field is reached by first: its box, its first tick, or a list's "Add a value". */
function firstControlId(field: InputField, at: number): string {
  const first = field.fields[0]!
  const id = `${itemId(field, at)}-${first.name}`
  const kind = kindOf(first)

  return kind === 'values' ? `${id}-add-value` : kind === 'ticks' ? `${id}--0` : id
}

function focusAfter(id: string): void {
  void nextTick(() => document.getElementById(id)?.focus())
}

function addItem(field: InputField): void {
  const state = itemsOf(field)

  set(field, itemAdded(field, state))

  if (field.fields.length > 0) {
    focusAfter(firstControlId(field, state.items.length))
  }
}

function moveItem(field: InputField, at: number, by: -1 | 1): void {
  set(field, itemMoved(itemsOf(field), at, by))
  focusAfter(`${itemId(field, Math.min(Math.max(at + by, 0), itemsOf(field).items.length - 1))}--${by === -1 ? 'up' : 'down'}`)
}

function removeItem(field: InputField, at: number): void {
  set(field, itemRemoved(itemsOf(field), at))
  focusAfter(`${controlId(field)}--add`)
}

/** At the top: the problems whose path names no place the form draws, said below it. */
const elsewhere = computed(() => (nested.value ? [] : Object.entries(props.problems).flatMap(([path, lines]) => (placed(props.fields, props.modelValue, path) ? [] : lines))))

const headingId = `${props.id}-heading`
const root = ref<HTMLElement | null>(null)

defineExpose({ focus: () => root.value?.querySelector<HTMLElement>('input, textarea, select, button')?.focus() })

/**
 * A text box as high as its text, borders included: measured as it is drawn, each time the form is drawn again and
 * when its size changes, as when its hidden dialog is shown or its width rewraps the text. Unmeasured while hidden.
 */
function grow(box: HTMLTextAreaElement): void {
  box.style.height = 'auto'

  if (box.scrollHeight === 0) {
    box.style.height = ''

    return
  }

  box.style.height = `${box.scrollHeight + box.offsetHeight - box.clientHeight}px`
}

const watching = new WeakMap<HTMLTextAreaElement, ResizeObserver>()

const vGrow: Directive<HTMLTextAreaElement> = {
  mounted(box) {
    grow(box)

    if (typeof ResizeObserver !== 'undefined') {
      const observer = new ResizeObserver(() => grow(box))
      observer.observe(box)
      watching.set(box, observer)
    }
  },
  updated: grow,
  unmounted(box) {
    watching.get(box)?.disconnect()
  },
}

const small = 'text-[13px] leading-[18px] text-muted'
const button = 'h-7 flex-none rounded-md border border-solid border-line-strong px-2 text-[12px] font-medium leading-4'
const live = `${button} cursor-pointer bg-surface text-ink`
const inert = `${button} cursor-not-allowed bg-badge text-muted`
// Narrower at the sides under 640 px, so an item's three buttons keep to one line inside two boxes at 375 px.
const box = 'm-0 min-w-0 rounded-lg border border-solid border-line px-2 pb-3 pt-1 sm:px-3'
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

    <template v-for="field in fields" :key="field.name">
      <fieldset v-if="kindOf(field) === 'group'" :aria-describedby="describedBy(field)" :class="box">
        <legend class="max-w-full px-1 [overflow-wrap:anywhere]">
          <code class="font-mono text-[13px] font-semibold text-ink">{{ field.name }}</code>
          {{ ' ' }}<span :class="small">{{ typeWords(field) }}</span>
        </legend>
        <div class="flex min-w-0 flex-col gap-2">
          <p v-if="problemsOf(field).length > 0" :id="`${controlId(field)}--problem`" role="alert" :class="errorClass">
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ problemsOf(field).join(' ') }}</span>
          </p>
          <InputForm :id="id" :fields="field.fields" :model-value="groupOf(field)" :problems="problems" :path="pathOf(field)" @update:model-value="setGroup(field, $event)" />
        </div>
      </fieldset>

      <fieldset v-else-if="kindOf(field) === 'items'" :aria-describedby="describedBy(field)" :class="box">
        <legend class="max-w-full px-1 [overflow-wrap:anywhere]">
          <code class="font-mono text-[13px] font-semibold text-ink">{{ field.name }}</code>
          {{ ' ' }}<span :class="small">{{ typeWords(field) }}</span>
        </legend>
        <div class="flex min-w-0 flex-col gap-2">
          <p v-if="itemsOf(field).items.length === 0" :class="[noteClass, 'text-muted']">No item. The run is given none.</p>
          <fieldset v-for="(item, at) in itemsOf(field).items" :key="at" :class="box">
            <legend class="max-w-full px-1 text-[13px] font-semibold leading-[18px] text-ink">Item {{ at + 1 }}</legend>
            <div class="flex min-w-0 flex-col gap-2">
              <p v-if="(problems[`${keyOf(field)}.${at}`] ?? []).length > 0" role="alert" :class="errorClass">
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ problems[`${keyOf(field)}.${at}`]!.join(' ') }}</span>
              </p>
              <InputForm :id="id" :fields="field.fields" :model-value="item" :problems="problems" :path="[...pathOf(field), String(at)]" @update:model-value="setItem(field, at, $event)" />
              <div class="flex flex-wrap gap-2">
                <button
                  :id="`${itemId(field, at)}--up`"
                  type="button"
                  :aria-label="`Move up item ${at + 1}`"
                  :aria-disabled="at === 0 ? 'true' : undefined"
                  :class="at === 0 ? inert : live"
                  @click="moveItem(field, at, -1)"
                >
                  Move up
                </button>
                <button
                  :id="`${itemId(field, at)}--down`"
                  type="button"
                  :aria-label="`Move down item ${at + 1}`"
                  :aria-disabled="at === itemsOf(field).items.length - 1 ? 'true' : undefined"
                  :class="at === itemsOf(field).items.length - 1 ? inert : live"
                  @click="moveItem(field, at, 1)"
                >
                  Move down
                </button>
                <button type="button" :class="live" @click="removeItem(field, at)">Remove item {{ at + 1 }}</button>
              </div>
            </div>
          </fieldset>
          <div>
            <button :id="`${controlId(field)}--add`" type="button" :class="live" @click="addItem(field)">Add an item to {{ field.name }}</button>
          </div>
          <p v-if="problemsOf(field).length > 0" :id="`${controlId(field)}--problem`" role="alert" :class="errorClass">
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ problemsOf(field).join(' ') }}</span>
          </p>
        </div>
      </fieldset>

      <div v-else class="flex min-w-0 flex-col gap-1">
        <label v-if="kindOf(field) !== 'values' && kindOf(field) !== 'ticks'" :for="controlId(field)" class="min-w-0 [overflow-wrap:anywhere]">
          <code class="font-mono text-[13px] font-semibold text-ink">{{ field.name }}</code>
          {{ ' ' }}<span :class="small">{{ wordsOf(field) }}</span>
        </label>
        <span v-else :id="`${controlId(field)}--label`" class="min-w-0 [overflow-wrap:anywhere]">
          <code class="font-mono text-[13px] font-semibold text-ink">{{ field.name }}</code>
          {{ ' ' }}<span :class="small">{{ wordsOf(field) }}</span>
        </span>

        <textarea
          v-if="kindOf(field) === 'text'"
          :id="controlId(field)"
          v-grow
          rows="1"
          :value="textOf(field)"
          :aria-invalid="problemsOf(field).length > 0 ? 'true' : undefined"
          :aria-describedby="describedBy(field)"
          :class="[lineAreaClass, borderOf(problemsOf(field).length > 0)]"
          @input="set(field, { text: ($event.target as HTMLTextAreaElement).value })"
        ></textarea>

        <input
          v-else-if="kindOf(field) === 'number' || kindOf(field) === 'any'"
          :id="controlId(field)"
          type="text"
          :inputmode="kindOf(field) === 'any' ? undefined : field.type === 'integer' ? 'numeric' : 'decimal'"
          :value="textOf(field)"
          spellcheck="false"
          autocomplete="off"
          :aria-invalid="problemsOf(field).length > 0 ? 'true' : undefined"
          :aria-describedby="describedBy(field)"
          :class="[controlClass, borderOf(problemsOf(field).length > 0), kindOf(field) === 'number' ? 'sm:max-w-40 font-mono text-[13px]' : '']"
          @input="set(field, { text: ($event.target as HTMLInputElement).value })"
        />

        <select
          v-else-if="kindOf(field) === 'choice'"
          :id="controlId(field)"
          :aria-invalid="problemsOf(field).length > 0 ? 'true' : undefined"
          :aria-describedby="describedBy(field)"
          :class="[controlClass, borderOf(problemsOf(field).length > 0), 'cursor-pointer']"
          @change="set(field, { choice: ($event.target as HTMLSelectElement).value })"
        >
          <option v-for="choice in choicesOf(field)" :key="choice.value" :value="choice.value" :selected="choice.value === choiceOf(field)">{{ choice.label }}</option>
        </select>

        <ValueRows
          v-else-if="kindOf(field) === 'values'"
          :id="controlId(field)"
          :values="valuesOf(field)"
          :label="field.name"
          :mono="field.type !== 'string'"
          :aria-invalid="problemsOf(field).length > 0 ? 'true' : undefined"
          :aria-describedby="describedBy(field)"
          @update="set(field, { values: $event })"
        />

        <div
          v-else
          :id="controlId(field)"
          role="group"
          :aria-labelledby="`${controlId(field)}--label`"
          :aria-invalid="problemsOf(field).length > 0 ? 'true' : undefined"
          :aria-describedby="describedBy(field)"
          class="flex min-w-0 flex-wrap gap-x-4 gap-y-1"
        >
          <label v-for="(value, at) in field.values" :key="value" :for="`${controlId(field)}--${at}`" class="flex min-w-0 cursor-pointer items-start gap-2 py-0.5 text-[13px] leading-[18px] text-ink">
            <input
              :id="`${controlId(field)}--${at}`"
              type="checkbox"
              :checked="tickedOf(field).includes(value)"
              class="mt-px size-4 flex-none cursor-pointer accent-ink"
              @change="tick(field, value, ($event.target as HTMLInputElement).checked)"
            />
            <span class="min-w-0 break-words">{{ value }}</span>
          </label>
        </div>

        <p v-if="helpOf(field) !== null" :id="`${controlId(field)}--help`" :class="[noteClass, 'text-muted']">{{ helpOf(field) }}</p>
        <p v-if="problemsOf(field).length > 0" :id="`${controlId(field)}--problem`" role="alert" :class="errorClass">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ problemsOf(field).join(' ') }}</span>
        </p>
      </div>
    </template>

    <p v-if="elsewhere.length > 0" :id="`${id}-elsewhere`" role="alert" :class="errorClass">
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ elsewhere.join(' ') }}</span>
    </p>
  </div>
</template>
