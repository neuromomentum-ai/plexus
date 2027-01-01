<script setup lang="ts">
import { computed, ref } from 'vue'
import FieldFaults from './FieldFaults.vue'
import { fieldHelpClass, borderOf } from './fields/style'
import { ariaDescribedBy, ariaInvalid, pathId } from './fields/ids'
import { formLabelClass, tallInputClass } from '../style'

/** The description line of a writing form, its count and faults; the slot holds a note after the help, `after` its id. `ids`: the form's id. */
const props = defineProps<{
  ids: string
  words: { descriptionLabel: string; descriptionHelp: string }
  count: { text: string; over: boolean }
  faults: string[]
  required?: boolean
  after?: string | null
}>()

const model = defineModel<string>({ required: true })
const emit = defineEmits<{ typed: [] }>()

const input = ref<HTMLInputElement | null>(null)
const helpId = computed(() => pathId(props.ids, 'description-help'))
const errorId = computed(() => pathId(props.ids, 'description-error'))

defineExpose({ focus: (): void => input.value?.focus() })
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1.5">
    <label :for="`${ids}-description`" :class="formLabelClass">{{ words.descriptionLabel }}</label>
    <input
      :id="`${ids}-description`"
      ref="input"
      v-model="model"
      type="text"
      :aria-required="required ? 'true' : undefined"
      autocomplete="off"
      :aria-describedby="ariaDescribedBy(helpId, faults.length > 0 ? errorId : null, after)"
      :aria-invalid="ariaInvalid(faults)"
      :class="[tallInputClass, borderOf(faults.length > 0)]"
      @input="emit('typed')"
    />
    <p :id="helpId" :class="fieldHelpClass">
      {{ words.descriptionHelp }}{{ ' ' }}<span :class="count.over ? 'font-medium text-fail-ink' : ''">{{ count.text }}</span>
    </p>
    <slot />
    <FieldFaults :id="errorId" :lines="faults" />
  </div>
</template>
