<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { kindOf, read, type Compared, type Kind } from '../../values/cases'
import { borderOf } from './style'
import { invalidOnce } from './faults'
import ErrorLine from '../ErrorLine.vue'
import { heldFrom, heldText, useUnsent } from './unsent'

/**
 * One value a case or a condition compares with, in its kind: a text box, a box that takes a number, a choice of "Yes"
 * and "No", or nothing for "Nothing". `value` undefined is a new value, which opens in `fixed`, or in the first kind;
 * the choice of the kind stands beside it where `fixed` is null or the value is of another kind, named `kindLabel`, else
 * `label` and ", kind".
 */
const props = defineProps<{
  id: string
  label: string
  kindLabel?: string
  value: Compared | null | undefined
  kinds: { value: Kind | 'null'; label: string }[]
  fixed: Kind | null
  disabled?: boolean
  /** An empty text is marked as a box in error is. */
  needsText?: boolean
  /** A text box that holds nothing holds the empty text. */
  emptyText?: boolean
}>()
/** `none`: the control holds no value after a change to it, so its row holds none of what it held. */
const emit = defineEmits<{ update: [value: Compared | null]; invalid: [invalid: boolean]; none: [] }>()

const kind = ref<Kind | 'null'>(props.value === undefined ? (props.fixed ?? props.kinds[0]!.value) : props.value === null ? 'null' : kindOf(props.value)!)
const text = ref(typeof props.value === 'string' || typeof props.value === 'number' ? String(props.value) : '')
/** The choice of a yes or no: empty while nothing is chosen. */
const choice = ref(props.value === true ? 'Yes' : props.value === false ? 'No' : '')
/**
 * Whether the text box holds a value: it was drawn with a text, a key was pressed in it since it became the text box,
 * or a switch of kind carried a text into it. An empty box nobody typed in holds none.
 */
const textGiven = ref(typeof props.value === 'string')

/** The value the controls hold now; undefined where they hold none. */
const held = computed((): Compared | null | undefined => {
  if (kind.value === 'null') {
    return null
  }

  if (kind.value === 'string' && !textGiven.value && props.emptyText !== true) {
    return undefined
  }

  return read(kind.value === 'boolean' ? choice.value : text.value, kind.value) ?? undefined
})
const bad = computed(() => held.value === undefined)
/** Whether the text box is marked: it holds no value, or an empty text where a text is needed. */
const marked = computed(() => bad.value || (props.needsText === true && held.value === ''))
/** The sentence under a control that holds no value, by its kind. */
const sentence = computed(() => (!bad.value ? null : { string: 'Type the text to compare with.', number: 'This is not a number.', boolean: 'Choose yes or no.', null: null }[kind.value]))
const showsKind = computed(() => props.fixed === null || kind.value !== props.fixed)

const say = invalidOnce((invalid) => emit('invalid', invalid))

/** What the controls show: the kind, the text, the choice of a yes or no and whether the text is a value. */
type Shown = [Kind | 'null', string, string, boolean]

const isShown = (held: unknown): held is Shown =>
  Array.isArray(held) && (held[0] === 'null' || props.kinds.some((one) => one.value === held[0])) && typeof held[1] === 'string' && typeof held[2] === 'string' && typeof held[3] === 'boolean'

const unsent = useUnsent(() => props.id)
const was = heldFrom(unsent.was(), isShown)
const drawn = [kind.value, text.value, choice.value] as const

if (was !== null) {
  ;[kind.value, text.value, choice.value, textGiven.value] = was
}

/** Whether a text was typed or a choice made since the box was drawn of its value. */
const touched = (): boolean => kind.value !== drawn[0] || text.value !== drawn[1] || choice.value !== drawn[2]

unsent.hold(() => (bad.value && touched() ? heldText([kind.value, text.value, choice.value, textGiven.value]) : null))

const report = (): void => say(bad.value)

/** What the control holds is given, a value as `update`, none as `none`. */
function changed(): void {
  report()

  if (held.value === undefined) {
    emit('none')

    return
  }

  emit('update', held.value)
}

function typed(event: Event): void {
  text.value = (event.target as HTMLInputElement).value
  textGiven.value = kind.value === 'string'
  changed()
}

function chose(event: Event): void {
  choice.value = (event.target as HTMLSelectElement).value
  changed()
}

/** Another kind: a typed text is kept as far as the kind takes it, and a yes or no starts at "Choose". */
function switched(event: Event): void {
  kind.value = (event.target as HTMLSelectElement).value as Kind | 'null'
  choice.value = ''
  textGiven.value = kind.value === 'string' && text.value !== ''
  changed()
}

// A value that holds none says so at once: a new one, and one drawn of no value.
onMounted(report)

const errorId = `${props.id}-error`
/** A control of the form's height that takes the width its row gives it, so the kind's choice stands beside the box. */
const boxClass = 'h-8 min-w-0 rounded-lg border bg-surface px-2 text-ink'
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <div class="flex min-w-0 flex-wrap items-center gap-2">
      <select
        v-if="showsKind"
        :id="`${id}-kind`"
        :aria-label="kindLabel ?? `${label}, kind`"
        :disabled="disabled"
        :class="[boxClass, borderOf(false), 'flex-none cursor-pointer text-[13px]']"
        @change="switched"
      >
        <option v-for="one in kinds" :key="one.value" :value="one.value" :selected="one.value === kind">{{ one.label }}</option>
      </select>
      <select
        v-if="kind === 'boolean'"
        :id="`${id}-value`"
        :aria-label="label"
        :aria-invalid="bad ? 'true' : undefined"
        :aria-describedby="bad ? errorId : undefined"
        :disabled="disabled"
        :class="[boxClass, borderOf(bad), 'min-w-24 flex-1 cursor-pointer text-[13px]']"
        @change="chose"
      >
        <option v-if="choice === ''" value="" selected>Choose</option>
        <option value="Yes" :selected="choice === 'Yes'">Yes</option>
        <option value="No" :selected="choice === 'No'">No</option>
      </select>
      <input
        v-else-if="kind !== 'null'"
        :id="`${id}-value`"
        type="text"
        :inputmode="kind === 'number' ? 'decimal' : undefined"
        :value="text"
        :aria-label="label"
        :aria-invalid="marked ? 'true' : undefined"
        :aria-describedby="bad ? errorId : undefined"
        :disabled="disabled"
        spellcheck="false"
        autocomplete="off"
        autocapitalize="off"
        :class="[boxClass, borderOf(marked), 'min-w-24 flex-1 text-[13px]', kind === 'string' ? 'font-mono' : '']"
        @input="typed"
      />
    </div>
    <ErrorLine v-if="sentence !== null" :id="errorId" role="alert">{{ sentence }}</ErrorLine>
  </div>
</template>
