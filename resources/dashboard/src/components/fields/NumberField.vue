<script setup lang="ts">
import { ariaDescribedBy } from './ids'
import { computed, onMounted, ref, watch } from 'vue'
import type { Field } from '../../types'
import { ANSWER } from './answer'
import FieldBox from './FieldBox.vue'
import { borderOf, controlOf, offControlOf, shortClass } from './style'
import { numberFault, numberFrom, numberNote } from './values'
import ErrorLine from '../ErrorLine.vue'
import { BAD_INPUT, useUnsent } from './unsent'

/**
 * A number; one outside `min` and `max` is refused and not written. `off` shows the value and takes no typing. `refused`
 * draws the box in its fault state, for a sentence said under it by its holder.
 * `short` draws a box 96 px wide, in mono. `whole` refuses all but a whole number, an emptied box too.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  min?: number
  max?: number
  off?: boolean
  refused?: boolean
  short?: boolean
  whole?: boolean
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

// The input's own text is kept here: a browser answers an empty text for what is no number, and writing the config's
// value over that would take away what the person typed.
const text = ref(typeof props.value === 'number' ? String(props.value) : '')
const bad = ref<string | null>(null)
let emitted: unknown = props.value
/** Whether the browser reads no number in the input's text, which it then does not give. */
let unread = false

watch(
  () => props.value,
  (now) => {
    if (!Object.is(now, emitted)) {
      emitted = now
      text.value = typeof now === 'number' ? String(now) : ''
      setBad(null)
    }
  },
)

function setBad(now: string | null): void {
  if (bad.value !== now) {
    const was = bad.value !== null
    bad.value = now

    if (was !== (now !== null)) {
      emit('invalid', now !== null)
    }
  }
}

function typed(event: Event): void {
  if (props.off === true) {
    return
  }

  const input = event.target as HTMLInputElement
  unread = input.validity.badInput

  const read = numberFrom(input.value, unread)

  text.value = input.value

  const fault = faultOf(read)

  setBad(fault)

  if (fault === null && read.ok) {
    emitted = read.value
    emit('update', read.value)
  }
}

/** The sentence of a text that cannot be sent, or none. */
const faultOf = (read: ReturnType<typeof numberFrom>): string | null =>
  numberFault(read, props.min, props.max) ?? (props.whole === true && !isWhole(read) ? ANSWER.notWholeNumber : null)

/** Whether a text is read as a whole number a browser holds exactly. */
const isWhole = (read: ReturnType<typeof numberFrom>): boolean => read.ok && Number.isSafeInteger(read.value)

/** Until the box is mounted: the kept text is a number the field takes by now, and is sent. */
const taken = ref(false)
const unsent = useUnsent(() => props.id)
const was = unsent.was()

if (was !== undefined && props.off !== true) {
  unread = was === BAD_INPUT

  const typedBefore = unread ? '' : was
  const read = numberFrom(typedBefore, unread)

  text.value = typedBefore
  bad.value = faultOf(read)

  if (bad.value === null && read.ok) {
    taken.value = true
    emitted = read.value
  }
}

unsent.hold(() => (bad.value === null && !taken.value ? null : unread ? BAD_INPUT : text.value))

onMounted(() => {
  if (bad.value !== null) {
    emit('invalid', true)
  }

  if (taken.value) {
    emit('update', emitted)
    taken.value = false
  }
})

/** The box's width: the short number box where `short` is set, else the column's. */
const width = computed(() => (props.short === true ? shortClass : 'w-full'))

const note = computed(() => (bad.value !== null ? null : numberNote(props.value)))
const errorId = `${props.id}-error`
const described = computed(() => ariaDescribedBy(props.describedBy, bad.value !== null || note.value !== null ? errorId : ''))
</script>

<template>
  <FieldBox :id="id" :label="field.label">
    <input
      :id="id"
      type="number"
      step="any"
      inputmode="decimal"
      :min="min"
      :max="max"
      :value="text"
      :readonly="off === true"
      :aria-disabled="off === true ? 'true' : undefined"
      :aria-describedby="described"
      :aria-invalid="bad !== null || refused === true ? 'true' : undefined"
      autocomplete="off"
      :class="off === true ? [offControlOf(width), borderOf(false)] : [controlOf(width), borderOf(bad !== null || refused === true)]"
      @input="typed"
    />
    <ErrorLine v-if="bad !== null || note !== null" :id="errorId" :role="bad !== null ? 'alert' : undefined">{{ bad ?? note }}</ErrorLine>
  </FieldBox>
</template>
