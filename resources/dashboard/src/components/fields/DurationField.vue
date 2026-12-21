<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import type { Field } from '../../types'
import { COUNT, parsed, UNITS, unitWords, written, type Unit } from './duration'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlOf, errorClass, labelClass, shortClass, unitClass } from './style'
import { drawsStored } from './values'

/**
 * A length of time, a number and its unit. A stored text is written back as it is until the number or the unit changes;
 * one the server would not read is shown as stored. An emptied number writes no key.
 */
const props = defineProps<{ field: Field; value: unknown; id: string; describedBy: string; refused?: boolean }>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

const offered = computed<Unit[]>(() => props.field.units ?? UNITS)

const count = ref('')
const unit = ref<Unit>(offered.value[0] ?? 'hour')
const stored = ref(false)
/** The text this field was given from outside, written back while the number and the unit say what it says. */
let given: unknown = undefined
let emitted: unknown = undefined

function drawFrom(value: unknown): void {
  const read = parsed(value)

  given = value
  emitted = value
  stored.value = !drawsStored('duration', value)
  count.value = read === null ? '' : String(read.count)
  unit.value = read?.unit ?? offered.value[0] ?? 'hour'
}

drawFrom(props.value)

/** The reason a stored value is shown as stored, said only for a text. */
const why = computed(() => (typeof props.value === 'string' ? 'It is not a number and a unit.' : undefined))

/** Whether a value is the one this field sent: an emptied number may come back as the empty value stored before it. */
const sent = (now: unknown): boolean => Object.is(now, emitted) || (emitted === undefined && (now === '' || now === null))

watch(
  () => props.value,
  (now) => {
    if (!sent(now)) {
      drawFrom(now)
      report()
    }
  },
)

/** The units the choice offers: the field's, and a stored one it does not name, so it is never put in the place of another. */
const units = computed<Unit[]>(() => UNITS.filter((one) => offered.value.includes(one) || one === unit.value))

/** What is missing: a number that is no whole number from 1, or none where the field must be filled. */
const fault = computed(() => !stored.value && (count.value === '' ? props.field.required === true : !COUNT.test(count.value)))

let reported = false

function report(): void {
  if (fault.value !== reported) {
    reported = fault.value
    emit('invalid', reported)
  }
}

onMounted(report)

function send(next: unknown): void {
  if (!Object.is(next, props.value)) {
    emitted = next
    emit('update', next)
  }
}

/** The value of the number and the unit: the given text while it says the same, else the text written for them. */
function changed(): void {
  if (COUNT.test(count.value)) {
    const read = parsed(given)
    const number = Number(count.value)

    send(read !== null && read.count === number && read.unit === unit.value ? given : written(number, unit.value))
  } else if (count.value === '') {
    send(undefined)
  }

  report()
}

function typed(event: Event): void {
  const input = event.target as HTMLInputElement

  // A browser answers an empty text for what is no number: it is kept as a fault, not read as emptied.
  count.value = input.validity.badInput ? '\u0000' : input.value
  changed()
}

function chosen(event: Event): void {
  unit.value = (event.target as HTMLSelectElement).value as Unit
  changed()
}

/** The stored value is emptied in one edit, so one Undo brings it back. */
function restart(): void {
  stored.value = false
  count.value = ''
  unit.value = offered.value[0] ?? 'hour'
  given = undefined
  send(undefined)
  report()
}

const errorId = `${props.id}-error`
const described = computed(() => [props.describedBy, fault.value ? errorId : ''].filter((part) => part !== '').join(' ') || undefined)
</script>

<template>
  <StoredOnly v-if="stored" :id="id" :label="field.label" :value="value" :problems="[]" :why="why" @restart="restart" />
  <div v-else class="flex min-w-0 flex-col gap-1">
    <label :for="id" :class="labelClass">{{ field.label }}</label>
    <div class="flex min-w-0 gap-2">
      <input
        :id="id"
        type="number"
        min="1"
        step="1"
        inputmode="numeric"
        :value="count === '\u0000' ? '' : count"
        :aria-describedby="described"
        :aria-invalid="fault || refused === true ? 'true' : undefined"
        autocomplete="off"
        :class="[controlOf(shortClass), borderOf(fault || refused === true)]"
        @input="typed"
      />
      <select :id="`${id}-unit`" :aria-label="`${field.label}, unit`" :class="[unitClass, borderOf(false), 'flex-none cursor-pointer']" @change="chosen">
        <option v-for="one in units" :key="one" :value="one" :selected="one === unit">{{ unitWords(one) }}</option>
      </select>
    </div>
    <p v-if="fault" :id="errorId" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">Type how many {{ unitWords(unit) }}.</span>
    </p>
  </div>
</template>
