<script setup lang="ts">
import { computed, ref } from 'vue'
import { modeOf, RUN_INPUT, type InputMode } from '../runInput'
import { areaClass, borderOf, errorClass, labelClass, noteClass, roomyAreaClass, roomyLabelClass, roomyNoteClass } from './fields/style'

/**
 * What a run is given, typed as a text (read as `{"text": …}`) or as a JSON object. Switching carries over what can
 * be carried: a text goes into JSON as `{"text": …}`, JSON of that shape goes back as text, other JSON empties it.
 */
const props = defineProps<{
  id: string
  problem: string | null
  /** The look of the form of a time, with three rows; without it, the look the other dialogs share, with four. */
  roomy?: boolean
}>()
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
  <div class="flex min-w-0 flex-col" :class="roomy ? 'gap-1' : 'gap-1.5'">
    <label :for="`${props.id}-field`" :class="roomy ? roomyLabelClass : labelClass">{{ RUN_INPUT.label }}</label>
    <textarea
      :id="`${props.id}-field`"
      ref="field"
      :rows="roomy ? 3 : 4"
      spellcheck="false"
      :value="model.text"
      :aria-invalid="problem !== null ? 'true' : undefined"
      :aria-describedby="problem !== null ? `${props.id}-help ${props.id}-problem` : `${props.id}-help`"
      :class="[roomy ? roomyAreaClass : areaClass, borderOf(problem !== null), json ? 'font-mono text-[13px]' : '']"
      @input="type"
    ></textarea>
    <p :id="`${props.id}-help`" :class="[roomy ? [roomyNoteClass, 'gap-x-1'] : [noteClass, 'gap-x-2'], 'flex flex-wrap items-center gap-y-1 text-muted']">
      <span>{{ json ? RUN_INPUT.asJson : RUN_INPUT.asText }}</span>
      <button type="button" class="cursor-pointer border-0 bg-transparent p-0 underline" :class="roomy ? '' : 'font-medium text-ink'" @click="switchMode">
        {{ json ? RUN_INPUT.toText : RUN_INPUT.toJson }}
      </button>
    </p>
    <p v-if="problem !== null" :id="`${props.id}-problem`" :class="errorClass">{{ problem }}</p>
  </div>
</template>
