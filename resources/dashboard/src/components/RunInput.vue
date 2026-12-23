<script setup lang="ts">
import { computed, ref } from 'vue'
import { RUN_INPUT } from '../runInput'
import { alsoGivenParts } from '../runInputForm'
import { ariaDescribedBy } from './fields/ids'
import { areaClass, borderOf, errorClass, labelClass, noteClass, roomyAreaClass, roomyLabelClass, roomyNoteClass } from './fields/style'
import { codeClass } from '../style'

/** What a run is given, typed as a text (read as `{"text": …}`), and under it the stored keys the box does not show. */
const props = defineProps<{
  id: string
  problem: string | null
  /** The look of the form of a time, with three rows; without it, the look the other dialogs share, with four. */
  roomy?: boolean
  /** The keys the run is also given, which the box does not show. */
  also?: string[]
}>()
const model = defineModel<string>({ required: true })

const field = ref<HTMLTextAreaElement | null>(null)
const more = computed(() => alsoGivenParts(props.also ?? [], 'box'))
const describedBy = computed(() => ariaDescribedBy(`${props.id}-help`, more.value !== null ? `${props.id}-more` : '', props.problem !== null ? `${props.id}-problem` : ''))

defineExpose({ focus: () => field.value?.focus() })
</script>

<template>
  <div class="flex min-w-0 flex-col" :class="roomy ? 'gap-1' : 'gap-1.5'">
    <label :for="`${props.id}-field`" :class="roomy ? roomyLabelClass : labelClass">{{ RUN_INPUT.label }}</label>
    <textarea
      :id="`${props.id}-field`"
      ref="field"
      v-model="model"
      :rows="roomy ? 3 : 4"
      spellcheck="false"
      :aria-invalid="problem !== null ? 'true' : undefined"
      :aria-describedby="describedBy"
      :class="[roomy ? roomyAreaClass : areaClass, borderOf(problem !== null)]"
    ></textarea>
    <p :id="`${props.id}-help`" :class="[roomy ? roomyNoteClass : noteClass, 'text-muted']">{{ RUN_INPUT.asText }}</p>
    <p v-if="more !== null" :id="`${props.id}-more`" :class="[roomy ? roomyNoteClass : noteClass, 'text-muted [overflow-wrap:anywhere]']">
      <template v-for="(part, at) in more" :key="at"><code v-if="part.code" :class="codeClass">{{ part.text }}</code><template v-else>{{ part.text }}</template></template>
    </p>
    <p v-if="problem !== null" :id="`${props.id}-problem`" :class="errorClass">{{ problem }}</p>
  </div>
</template>
