<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import type { Field } from '../../types'
import { useGrowing } from './grow'
import { areaClass, borderOf, errorClass, labelClass, wideButtonClass } from './style'
import { jsonRereads, jsonText, parseJson } from './values'
import { wideHeading } from './wide'
import WideEditor from './WideEditor.vue'

/**
 * `refuse`: a sentence for a value that parses but may not be set here, or nothing. `nodeId`, `help` and `changed` are
 * what the wide view says of the field: the node it is of, its help and its changed line.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  help: string | null
  changed: string | null
  refuse?: (value: unknown) => string | null
}>()
const emit = defineEmits<{ update: [value: unknown]; invalid: [invalid: boolean] }>()

const text = ref(jsonText(props.value))
const error = ref<string | null>(null)
/** What this field last put into the config: while the config still holds it, the text is the person's own and is left alone. */
let last: { value: unknown } | null = null
/** The value the field was last given: one that arrives again as it was (another field changed) is no reason to read the text again. */
let seen: { value: unknown } = { value: props.value }

const area = ref<HTMLTextAreaElement | null>(null)
const wide = ref<InstanceType<typeof WideEditor> | null>(null)
// While the wide view is open the text is not measured: the field behind it is not seen, and a long text is costly to measure on each keystroke.
const measured = ref(true)
const { fit } = useGrowing(area)

watch(
  () => props.value,
  (now) => {
    const reread = jsonRereads(now, last, seen)

    seen = { value: now }

    if (reread) {
      text.value = jsonText(now)
      last = null

      if (error.value !== null) {
        error.value = null
        emit('invalid', false)
      }

      if (measured.value) {
        void nextTick(fit)
      }
    }
  },
)

/** What typing the text does, here or in the wide view: the text is kept as typed, and a value is sent only when it parses and may be set. */
function edit(typedText: string): void {
  text.value = typedText

  const parsed = parseJson(text.value)
  const refusal = parsed.ok ? (props.refuse?.(parsed.value) ?? null) : null

  if (!parsed.ok || refusal !== null) {
    error.value = parsed.ok ? refusal : 'This is not valid JSON.'
    emit('invalid', true)

    return
  }

  error.value = null
  last = { value: parsed.value }
  emit('invalid', false)
  emit('update', parsed.value)
}

function typed(event: Event): void {
  fit()
  edit((event.target as HTMLTextAreaElement).value)
}

function closed(): void {
  measured.value = true
  void nextTick(fit)
}

const errorId = `${props.id}-error`
const described = computed(() => [props.describedBy, error.value === null ? '' : errorId].filter((part) => part !== '').join(' ') || undefined)
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <div class="flex items-center justify-between gap-2">
      <label :for="id" :class="labelClass">{{ field.label }}</label>
      <span class="flex flex-wrap justify-end gap-2">
        <!-- A field drawn in other ways too puts here the button that leaves the JSON. -->
        <slot name="actions" />
        <button type="button" :class="wideButtonClass" @click="wide?.open()">Open{{ ' ' }}<span class="sr-only">{{ field.label }}{{ ' ' }}</span>wide</button>
      </span>
    </div>
    <slot name="above" />
    <textarea
      :id="id"
      ref="area"
      rows="4"
      :value="text"
      :aria-describedby="described"
      :aria-invalid="error === null ? undefined : 'true'"
      spellcheck="false"
      autocomplete="off"
      :class="[areaClass, 'font-mono text-[13px]', borderOf(error !== null)]"
      @input="typed"
    ></textarea>
    <p v-if="error !== null" :id="errorId" role="alert" :class="errorClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
      <span class="min-w-0 [overflow-wrap:anywhere]">{{ error }}</span>
    </p>
    <WideEditor
      ref="wide"
      mono
      :heading="wideHeading(nodeId, field.label)"
      :help="help"
      :changed="changed"
      :error="error"
      :text="text"
      @input="edit"
      @opened="measured = false"
      @closed="closed"
    />
  </div>
</template>
