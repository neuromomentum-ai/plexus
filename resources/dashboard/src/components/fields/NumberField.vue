<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { Field } from '../../types'
import { borderOf, controlClass, errorClass, labelClass } from './style'
import { numberFrom, numberNote } from './values'

const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string }>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

// The input's own text is kept here: a browser answers an empty text for what is no number, and writing the config's
// value over that would take away what the person typed.
const text = ref(typeof props.value === 'number' ? String(props.value) : '')
const bad = ref(false)
let emitted: unknown = props.value

watch(
  () => props.value,
  (now) => {
    if (!Object.is(now, emitted)) {
      emitted = now
      text.value = typeof now === 'number' ? String(now) : ''
      setBad(false)
    }
  },
)

function setBad(now: boolean): void {
  if (bad.value !== now) {
    bad.value = now
    emit('invalid', now)
  }
}

function typed(event: Event): void {
  const input = event.target as HTMLInputElement
  const read = numberFrom(input.value, input.validity.badInput)

  text.value = input.value

  if (!read.ok) {
    setBad(true)

    return
  }

  setBad(false)
  emitted = read.value
  emit('update', read.value)
}

const note = computed(() => (bad.value ? null : numberNote(props.value)))
const errorId = `${props.id}-error`
const described = computed(() => [props.describedBy, bad.value || note.value !== null ? errorId : ''].filter((part) => part !== '').join(' ') || undefined)
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="labelClass">{{ field.label }}</label>
    <input
      :id="id"
      type="number"
      step="any"
      inputmode="decimal"
      :value="text"
      :aria-describedby="described"
      :aria-invalid="bad ? 'true' : undefined"
      autocomplete="off"
      :class="[controlClass, borderOf(bad)]"
      @input="typed"
    />
    <p v-if="bad || note !== null" :id="errorId" :role="bad ? 'alert' : undefined" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ bad ? 'This is not a number.' : note }}</span>
    </p>
  </div>
</template>
