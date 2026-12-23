<script setup lang="ts">
import { ariaDescribedBy } from './ids'
import { computed, ref, watch } from 'vue'
import type { Field } from '../../types'
import FieldBox from './FieldBox.vue'
import { borderOf, controlOf, offControlOf, shortClass } from './style'
import { numberFrom, numberNote, rangeWords } from './values'
import ErrorLine from '../ErrorLine.vue'

/**
 * A number; one outside `min` and `max` is refused and not written. `off` shows the value and takes no typing. `refused`
 * draws the box in its fault state, for a sentence said under it by its holder.
 * `short` draws a box 96 px wide, in mono.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; min?: number; max?: number; off?: boolean; refused?: boolean; short?: boolean }>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

// The input's own text is kept here: a browser answers an empty text for what is no number, and writing the config's
// value over that would take away what the person typed.
const text = ref(typeof props.value === 'number' ? String(props.value) : '')
const bad = ref<string | null>(null)
let emitted: unknown = props.value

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
  const read = numberFrom(input.value, input.validity.badInput)

  text.value = input.value

  if (!read.ok) {
    setBad('This is not a number.')

    return
  }

  if (read.value !== undefined && ((props.min !== undefined && read.value < props.min) || (props.max !== undefined && read.value > props.max))) {
    setBad(rangeWords(props.min, props.max))

    return
  }

  setBad(null)
  emitted = read.value
  emit('update', read.value)
}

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
