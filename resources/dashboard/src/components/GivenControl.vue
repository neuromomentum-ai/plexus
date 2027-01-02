<script setup lang="ts">
import { computed, onMounted, shallowRef, watch, type Directive } from 'vue'
import { itemAdded, itemMoved, itemRemoved, kindOf, NOT_GIVEN, problemsAt, YES_OR_NO, type FieldState, type FormState, type ItemsState } from '../runInputForm'
import { isUnread, unreadProblems } from '../values/given'
import { reportInvalid } from './fields/faults'
import { stateOfText, textOfState } from './fields/givenText'
import type { InputField } from './fields/inputFields'
import { useUnsent } from './fields/unsent'
import { fieldHelpClass, borderOf, controlClass, groupBoxClass, lineAreaClass, noteClass, rowButtonClass, rowButtonOffClass, rowLegendClass } from './fields/style'
import ValueRows from './fields/ValueRows.vue'
import { focusAfter } from '../navigation'
import { ariaDescribedBy, ariaInvalid } from './fields/ids'
import ErrorLine from './ErrorLine.vue'
import InputForm from './InputForm.vue'

/**
 * The control of one field of an input, with its help and its problems; the name over it is the parent's, ticks are
 * labelled by `{id}--label` and a list of values names itself. `id` is the control's whole id, `path` the field's place among the problems.
 * With `unsent`, the id its text is kept by, a text that cannot be read is held in the form, said under its box and told as `invalid`.
 */
const props = defineProps<{
  id: string
  field: InputField
  modelValue: FieldState
  problems: Record<string, string[]>
  path: string[]
  unsent?: string
  /** The field is said to be required above, so a list with no item says nothing of its own. */
  saidRequired?: boolean
}>()
const emit = defineEmits<{ 'update:modelValue': [state: FieldState]; invalid: [invalid: boolean] }>()

/** What is said of a choice left open, by who takes the value. */
const NOT_GIVEN_HELP = { run: 'Left at "Not given", the run is not given it.', tool: 'Left at "Not given", the tool is not given it.' }
const NO_ITEM = { run: 'No item. The run is given none.', tool: 'No item. The tool is given none.' }
const taker = computed(() => props.field.taker ?? 'run')
const ANY_HELP = 'Its type is not named, so it is given as a number where it reads as one, else as a text.'

/** What a kept text gives back, until the holder of the state has it. */
const restored = shallowRef<FieldState>()
const state = computed(() => restored.value ?? props.modelValue)

if (props.unsent !== undefined) {
  const unsent = useUnsent(() => props.unsent ?? '')
  const bad = computed(() => isUnread(props.field, state.value))

  restored.value = stateOfText(props.field, unsent.was())
  unsent.hold(() => (bad.value || restored.value !== undefined ? textOfState(props.field, state.value) : null))
  reportInvalid(() => bad.value, (invalid) => emit('invalid', invalid))
  watch(() => props.modelValue, () => (restored.value = undefined), { flush: 'sync' })
  onMounted(() => {
    if (restored.value !== undefined) {
      emit('update:modelValue', restored.value)
    }
  })
}

const said = computed(() => (props.unsent === undefined ? props.problems : { ...props.problems, ...unreadProblems(props.field, state.value, props.path) }))
const kind = computed(() => kindOf(props.field))
const itemId = (at: number): string => `${props.id}.${at}`
const ownProblems = computed(() => problemsAt(said.value, props.path, props.field))
const itemProblems = (at: number): string[] => said.value[`${props.path.join('.')}.${at}`] ?? []

const help = computed(() => (kind.value === 'any' ? ANY_HELP : kind.value === 'choice' && !props.field.required ? NOT_GIVEN_HELP[taker.value] : null))
/** What the one who takes the value says of it, under what is said of its kind. */
const what = computed(() => props.field.what ?? null)
const described = computed(() => ariaDescribedBy(help.value !== null ? `${props.id}--help` : null, what.value !== null ? `${props.id}--said` : null, ownProblems.value.length > 0 ? `${props.id}--problem` : null))

const text = computed(() => ('text' in state.value ? state.value.text : ''))
const choice = computed(() => ('choice' in state.value ? state.value.choice : NOT_GIVEN))
const values = computed(() => ('values' in state.value ? state.value.values : []))
const ticked = computed(() => ('ticked' in state.value ? state.value.ticked : []))
const group = computed((): FormState => ('group' in state.value ? state.value.group : {}))
const list = computed((): ItemsState => ('items' in state.value ? state.value : { items: [] }))

/**
 * The choices of a field: first "Not given" where it is not required, "Choose" where it is and nothing is chosen;
 * last a stored value its list does not hold.
 */
const choices = computed((): { value: string; label: string }[] => {
  const listed = props.field.type === 'boolean' ? [...YES_OR_NO] : props.field.values.map((value) => ({ value, label: value }))
  const chosen = choice.value
  const stray = chosen !== NOT_GIVEN && !listed.some((one) => one.value === chosen) ? [{ value: chosen, label: chosen }] : []
  const none = !props.field.required ? [{ value: NOT_GIVEN, label: 'Not given' }] : chosen === NOT_GIVEN ? [{ value: NOT_GIVEN, label: 'Choose' }] : []

  return [...none, ...listed, ...stray]
})

const set = (next: FieldState): void => emit('update:modelValue', next)

const setGroup = (next: FormState): void => set({ ...('group' in state.value ? state.value : {}), group: next })

/** The ticked values in the order of the field's values, any stored value it does not hold after them. */
function tick(value: string, on: boolean): void {
  const now = new Set(ticked.value)

  if (on) {
    now.add(value)
  } else {
    now.delete(value)
  }

  set({ ticked: [...props.field.values.filter((one) => now.has(one)), ...[...now].filter((one) => !props.field.values.includes(one))] })
}

const setItem = (at: number, item: FormState): void => set({ ...list.value, items: list.value.items.map((one, index) => (index === at ? item : one)) })

/** The control a field is reached by first: its box, its first tick, or a list's "Add a value". */
function firstControlId(at: number): string {
  const first = props.field.fields[0]!
  const id = `${itemId(at)}.${first.name}`
  const firstKind = kindOf(first)

  return firstKind === 'values' ? `${id}-add-value` : firstKind === 'ticks' ? `${id}--0` : id
}

function addItem(): void {
  const now = list.value

  set(itemAdded(props.field, now))

  if (props.field.fields.length > 0) {
    focusAfter(firstControlId(now.items.length))
  }
}

function moveItem(at: number, by: -1 | 1): void {
  set(itemMoved(list.value, at, by))
  focusAfter(`${itemId(Math.min(Math.max(at + by, 0), list.value.items.length - 1))}--${by === -1 ? 'up' : 'down'}`)
}

function removeItem(at: number): void {
  set(itemRemoved(list.value, at))
  focusAfter(`${props.id}--add`)
}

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
</script>

<template>
  <div v-if="kind === 'group'" class="flex min-w-0 flex-col gap-2">
    <ErrorLine v-if="ownProblems.length > 0" :id="`${id}--problem`" role="alert" bare>{{ ownProblems.join(' ') }}</ErrorLine>
    <InputForm :id="id" :fields="field.fields" :model-value="group" :problems="said" :path="path" @update:model-value="setGroup" />
  </div>

  <div v-else-if="kind === 'items'" class="flex min-w-0 flex-col gap-2">
    <p v-if="list.items.length === 0 && !saidRequired" :class="[noteClass, 'text-muted']">{{ NO_ITEM[taker] }}</p>
    <fieldset v-for="(item, at) in list.items" :key="at" :class="groupBoxClass">
      <legend :class="rowLegendClass">Item {{ at + 1 }}</legend>
      <div class="flex min-w-0 flex-col gap-2">
        <ErrorLine v-if="itemProblems(at).length > 0" role="alert" bare>{{ itemProblems(at).join(' ') }}</ErrorLine>
        <InputForm :id="itemId(at)" :fields="field.fields" :model-value="item" :problems="said" :path="[...path, String(at)]" @update:model-value="setItem(at, $event)" />
        <div class="flex flex-wrap gap-2">
          <button
            :id="`${itemId(at)}--up`"
            type="button"
            :aria-label="`Move up item ${at + 1}`"
            :aria-disabled="at === 0 ? 'true' : undefined"
            :class="at === 0 ? rowButtonOffClass : rowButtonClass"
            @click="moveItem(at, -1)"
          >
            Move up
          </button>
          <button
            :id="`${itemId(at)}--down`"
            type="button"
            :aria-label="`Move down item ${at + 1}`"
            :aria-disabled="at === list.items.length - 1 ? 'true' : undefined"
            :class="at === list.items.length - 1 ? rowButtonOffClass : rowButtonClass"
            @click="moveItem(at, 1)"
          >
            Move down
          </button>
          <button type="button" :class="rowButtonClass" @click="removeItem(at)">Remove item {{ at + 1 }}</button>
        </div>
      </div>
    </fieldset>
    <div>
      <button :id="`${id}--add`" type="button" :class="rowButtonClass" @click="addItem">Add an item to {{ field.name }}</button>
    </div>
    <ErrorLine v-if="ownProblems.length > 0" :id="`${id}--problem`" role="alert" bare>{{ ownProblems.join(' ') }}</ErrorLine>
  </div>

  <template v-else>
    <textarea
      v-if="kind === 'text'"
      :id="id"
      v-grow
      rows="1"
      :value="text"
      :aria-invalid="ariaInvalid(ownProblems)"
      :aria-describedby="described"
      :class="[lineAreaClass, borderOf(ownProblems.length > 0)]"
      @input="set({ text: ($event.target as HTMLTextAreaElement).value })"
    ></textarea>

    <input
      v-else-if="kind === 'number' || kind === 'any'"
      :id="id"
      type="text"
      :inputmode="kind === 'any' ? undefined : field.type === 'integer' ? 'numeric' : 'decimal'"
      :value="text"
      spellcheck="false"
      autocomplete="off"
      :aria-invalid="ariaInvalid(ownProblems)"
      :aria-describedby="described"
      :class="[controlClass, borderOf(ownProblems.length > 0), kind === 'number' ? 'sm:max-w-40 font-mono text-[13px]' : '']"
      @input="set({ text: ($event.target as HTMLInputElement).value })"
    />

    <select
      v-else-if="kind === 'choice'"
      :id="id"
      :aria-invalid="ariaInvalid(ownProblems)"
      :aria-describedby="described"
      :class="[controlClass, borderOf(ownProblems.length > 0), 'cursor-pointer']"
      @change="set({ choice: ($event.target as HTMLSelectElement).value })"
    >
      <option v-for="one in choices" :key="one.value" :value="one.value" :selected="one.value === choice">{{ one.label }}</option>
    </select>

    <ValueRows
      v-else-if="kind === 'values'"
      :id="id"
      :values="values"
      :label="field.name"
      :mono="field.type !== 'string'"
      :aria-invalid="ariaInvalid(ownProblems)"
      :aria-describedby="described"
      @update="set({ values: $event })"
    />

    <div
      v-else
      :id="id"
      role="group"
      :aria-labelledby="`${id}--label`"
      :aria-invalid="ariaInvalid(ownProblems)"
      :aria-describedby="described"
      class="flex min-w-0 flex-wrap gap-x-4 gap-y-1"
    >
      <label v-for="(value, at) in field.values" :key="value" :for="`${id}--${at}`" class="flex min-w-0 cursor-pointer items-start gap-2 py-0.5 text-[13px] leading-[18px] text-ink">
        <input
          :id="`${id}--${at}`"
          type="checkbox"
          :checked="ticked.includes(value)"
          class="mt-px size-4 flex-none cursor-pointer accent-ink"
          @change="tick(value, ($event.target as HTMLInputElement).checked)"
        />
        <span class="min-w-0 break-words">{{ value }}</span>
      </label>
    </div>

    <p v-if="help !== null" :id="`${id}--help`" :class="fieldHelpClass">{{ help }}</p>
    <p v-if="what !== null" :id="`${id}--said`" :class="fieldHelpClass">{{ what }}</p>
    <ErrorLine v-if="ownProblems.length > 0" :id="`${id}--problem`" role="alert">{{ ownProblems.join(' ') }}</ErrorLine>
  </template>
</template>
