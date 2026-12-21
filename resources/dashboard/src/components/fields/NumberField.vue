<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { Field } from '../../types'
import { borderOf, controlOf, errorClass, labelClass, offControlOf, shortClass } from './style'
import { numberFrom, numberNote, rangeWords } from './values'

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
const described = computed(() => [props.describedBy, bad.value !== null || note.value !== null ? errorId : ''].filter((part) => part !== '').join(' ') || undefined)
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="labelClass">{{ field.label }}</label>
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
    <p v-if="bad !== null || note !== null" :id="errorId" :role="bad !== null ? 'alert' : undefined" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ bad ?? note }}</span>
    </p>
  </div>
</template>
