<script setup lang="ts">
import { computed, ref } from 'vue'
import FieldFaults from './FieldFaults.vue'
import { fieldHelpClass, borderOf } from './fields/style'
import { ariaDescribedBy, ariaInvalid, pathId } from './fields/ids'
import { formLabelClass, helpClass, tallNameInputClass, wrapClass } from '../style'

/** The name field of a writing form: an input while the thing is new, its fixed name as text once it is made. `ids`: the form's id. */
const props = defineProps<{
  ids: string
  editing: boolean
  name?: string
  faults: string[]
  words: { nameLabel: string; nameHelp: string; nameFixed: string }
}>()

const model = defineModel<string>({ required: true })
const emit = defineEmits<{ typed: [] }>()

const input = ref<HTMLInputElement | null>(null)
const helpId = computed(() => pathId(props.ids, 'name-help'))
const errorId = computed(() => pathId(props.ids, 'name-error'))

defineExpose({ focus: (): void => input.value?.focus() })
</script>

<template>
  <div v-if="editing" class="flex min-w-0 flex-col gap-1">
    <span :class="formLabelClass">{{ words.nameLabel }}</span>
    <span class="font-mono" :class="wrapClass">{{ name }}</span>
    <p :class="helpClass">{{ words.nameFixed }}</p>
  </div>
  <div v-else class="flex min-w-0 flex-col gap-1.5">
    <label :for="`${ids}-name`" :class="formLabelClass">{{ words.nameLabel }}</label>
    <input
      :id="`${ids}-name`"
      ref="input"
      v-model="model"
      type="text"
      aria-required="true"
      spellcheck="false"
      autocomplete="off"
      autocapitalize="off"
      :aria-describedby="ariaDescribedBy(helpId, faults.length > 0 ? errorId : null)"
      :aria-invalid="ariaInvalid(faults)"
      :class="[tallNameInputClass, borderOf(faults.length > 0)]"
      @input="emit('typed')"
    />
    <p :id="helpId" :class="fieldHelpClass">{{ words.nameHelp }}</p>
    <FieldFaults :id="errorId" :lines="faults" />
  </div>
</template>
