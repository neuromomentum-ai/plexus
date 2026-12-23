<script setup lang="ts">
import { ariaDescribedBy } from './ids'
import { computed, onMounted, ref } from 'vue'
import type { Field } from '../../types'
import { useGrowing } from './grow'
import { areaClass, borderOf, labelClass, wideButtonClass } from './style'
import { useRereads } from './rereads'
import { jsonText, parseJson } from './values'
import { wideHeading } from './wide'
import WideEditor from './WideEditor.vue'
import ErrorLine from '../ErrorLine.vue'
import { useUnsent } from './unsent'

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

const area = ref<HTMLTextAreaElement | null>(null)
const wide = ref<InstanceType<typeof WideEditor> | null>(null)
const { fit, refit, opened, closed } = useGrowing(area)

const sent = useRereads(
  () => props.value,
  (now) => {
    text.value = jsonText(now)

    if (error.value !== null) {
      error.value = null
      emit('invalid', false)
    }

    refit()
  },
)

/** What typing the text does, here or in the wide view: the text is kept as typed, and a value is sent only when it parses and may be set. */
function edit(typedText: string): void {
  text.value = typedText

  const parsed = parseJson(text.value)

  error.value = faultOf(parsed)

  if (!parsed.ok || error.value !== null) {
    emit('invalid', true)

    return
  }

  sent(parsed.value)
  emit('invalid', false)
  emit('update', parsed.value)
}

/** The sentence of a text that cannot be sent, or none. */
function faultOf(parsed: ReturnType<typeof parseJson>): string | null {
  return parsed.ok ? (props.refuse?.(parsed.value) ?? null) : 'This is not valid JSON.'
}

const unsent = useUnsent(() => props.id)
const was = unsent.was()

if (was !== undefined) {
  const fault = faultOf(parseJson(was))

  if (fault !== null) {
    text.value = was
    error.value = fault
  }
}

unsent.hold(() => (error.value === null ? null : text.value))

onMounted(() => {
  if (error.value !== null) {
    emit('invalid', true)
  }
})

function typed(event: Event): void {
  fit()
  edit((event.target as HTMLTextAreaElement).value)
}

const errorId = `${props.id}-error`
const described = computed(() => ariaDescribedBy(props.describedBy, error.value === null ? '' : errorId))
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
    <ErrorLine v-if="error !== null" :id="errorId" role="alert">{{ error }}</ErrorLine>
    <WideEditor
      ref="wide"
      mono
      :heading="wideHeading(nodeId, field.label)"
      :help="help"
      :changed="changed"
      :error="error"
      :text="text"
      @input="edit"
      @opened="opened"
      @closed="closed"
    />
  </div>
</template>
