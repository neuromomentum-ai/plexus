<script setup lang="ts">
import { computed, ref } from 'vue'
import { modeOf, RUN_INPUT, type InputMode } from '../runInput'
import { areaClass, borderOf, errorClass, labelClass, noteClass } from './fields/style'

/**
 * What a run is given, typed as a text (the run reads it as `{"text": …}`) or as a JSON object (the run reads it as it
 * stands). The label, the field, the line under it that says what is sent with the button that switches, and the
 * problem under that. Switching carries over what can be carried: a text typed goes into JSON as `{"text": …}`, and JSON
 * of that shape goes back as its text; any other JSON leaves the text empty, and the words under the field say what is sent.
 */
const props = defineProps<{ id: string; problem: string | null }>()
const model = defineModel<{ mode: InputMode; text: string }>({ required: true })

const field = ref<HTMLTextAreaElement | null>(null)
const json = computed(() => model.value.mode === 'json')

function switchMode(): void {
  if (json.value) {
    let carried = ''

    try {
      const read = modeOf(JSON.parse(model.value.text) as unknown)

      carried = read.mode === 'text' ? read.text : ''
    } catch {
      carried = ''
    }

    model.value = { mode: 'text', text: carried }
  } else {
    model.value = { mode: 'json', text: model.value.text === '' ? '' : JSON.stringify({ text: model.value.text }, null, 2) }
  }
}

function type(event: Event): void {
  model.value = { ...model.value, text: (event.target as HTMLTextAreaElement).value }
}

defineExpose({ focus: () => field.value?.focus() })
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1.5">
    <label :for="`${props.id}-field`" :class="labelClass">{{ RUN_INPUT.label }}</label>
    <textarea
      :id="`${props.id}-field`"
      ref="field"
      rows="4"
      spellcheck="false"
      :value="model.text"
      :aria-invalid="problem !== null ? 'true' : undefined"
      :aria-describedby="problem !== null ? `${props.id}-help ${props.id}-problem` : `${props.id}-help`"
      :class="[areaClass, borderOf(problem !== null), json ? 'font-mono text-[13px]' : '']"
      @input="type"
    ></textarea>
    <p :id="`${props.id}-help`" :class="[noteClass, 'flex flex-wrap items-center gap-x-2 gap-y-1 text-muted']">
      <span>{{ json ? RUN_INPUT.asJson : RUN_INPUT.asText }}</span>
      <button type="button" class="cursor-pointer border-0 bg-transparent p-0 font-medium text-ink underline" @click="switchMode">
        {{ json ? RUN_INPUT.toText : RUN_INPUT.toJson }}
      </button>
    </p>
    <p v-if="problem !== null" :id="`${props.id}-problem`" :class="errorClass">{{ problem }}</p>
  </div>
</template>
