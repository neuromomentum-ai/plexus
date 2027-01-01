<script setup lang="ts">
import { sidePanelBandClass } from '../style'
import { fieldHelpClass } from './fields/style'
import FoldHead from './FoldHead.vue'
import ProblemCount from './ProblemCount.vue'

/** A group of a step's panel: a head that folds it, its sentence, and a body that stays in the page while closed. */
defineProps<{
  id: string
  title: string
  says: string
  line: string | null
  open: boolean
  problems?: number
  changed?: boolean
}>()
const emit = defineEmits<{ press: [] }>()
</script>

<template>
  <section :class="[sidePanelBandClass, 'flex min-w-0 flex-col', open ? 'pb-4.5' : '']">
    <!-- The whole band of the head is pressed, from edge to edge, with the outline of the focus inside it. -->
    <h3 class="-mx-4 my-0 text-sm font-normal leading-[22px]">
      <FoldHead
        :open="open"
        :controls="id"
        :class="['px-4 pt-3 focus-visible:-outline-offset-2!', open ? 'pb-2' : 'pb-3']"
        @press="emit('press')"
      >
        {{ title }}
        <template #line>
          <span
            v-if="!open && (line !== null || changed)"
            class="flex min-w-0 flex-1 justify-end text-[13px] text-muted"
          >
            <span v-if="line !== null" class="truncate">{{ line }}</span>
            <span v-if="changed" class="flex-none">{{ line === null ? 'changed' : ', changed' }}</span>
          </span>
        </template>
        <template v-if="problems" #aside>
          <span class="inline-flex items-center gap-1.5 text-[13px] text-fail-ink">
            <ProblemCount :problems="problems" />
          </span>
        </template>
      </FoldHead>
    </h3>
    <p v-if="open" :class="fieldHelpClass">{{ says }}</p>
    <div v-show="open" :id="id" class="flex min-w-0 flex-col gap-4 pt-4">
      <slot />
    </div>
  </section>
</template>
