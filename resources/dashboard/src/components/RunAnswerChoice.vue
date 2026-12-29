<script setup lang="ts">
import { computed } from 'vue'
import { FROM_RUN } from '../cases/fromRun'
import { writeExample, type ExampleForm } from '../cases/examples'
import { replyOf } from '../output'
import { isObject, without } from '../plain'
import { wrapClass } from '../style'
import { faultAria } from './fields/ids'
import PairSwitch from './fields/PairSwitch.vue'
import { rowLegendClass, stackedRowBoxClass } from './fields/style'
import FieldFaults from './FieldFaults.vue'
import ReplyBody from './ReplyBody.vue'

/** The choice of whether a run's answer is a good or a bad example, under the answer while neither is chosen. */
const props = defineProps<{
  id: string
  run: number
  /** The answer shown in the box, while neither side is chosen; null once the answer stands in an example. */
  answer: ExampleForm | null
  side: 'good' | 'bad' | null
  /** The sentences said of the choice; empty for none. */
  faults: string[]
}>()
defineEmits<{ mark: [side: 'good' | 'bad'] }>()

const sides = [
  { value: 'good', words: FROM_RUN.good },
  { value: 'bad', words: FROM_RUN.bad },
] as const
const { errorId, described } = faultAria(() => props.id, () => props.faults)

/** The answer as the run's own page reads it; an example's earlier answers are no part of it. */
const reply = computed(() => {
  if (props.answer === null) {
    return null
  }

  const output = writeExample(props.answer)

  return replyOf(isObject(output) ? without(output, ['earlier']) : output)
})
</script>

<template>
  <div :id="id" class="flex min-w-0 flex-col gap-3">
    <fieldset v-if="reply !== null" :class="stackedRowBoxClass">
      <legend :class="rowLegendClass">{{ FROM_RUN.legend(run) }}</legend>
      <ReplyBody v-slot="{ text }" :reply="reply">
        <p :class="`m-0 whitespace-pre-wrap ${wrapClass}`">{{ text }}</p>
      </ReplyBody>
    </fieldset>
    <div class="flex min-w-0 flex-col gap-1">
      <PairSwitch :id="id" :name="FROM_RUN.choice(run)" :sides="sides" :side="side" :invalid="faults.length > 0" :describedby="described('')" @turn="$emit('mark', $event)" required />
      <FieldFaults :id="errorId('')" :lines="faults" />
    </div>
  </div>
</template>
