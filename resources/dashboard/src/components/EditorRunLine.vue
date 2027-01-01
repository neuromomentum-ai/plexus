<script setup lang="ts">
import { computed } from 'vue'
import { aroundId, nowWords, runOfWords } from '../runs'
import { nameLink, secondaryButtonClass } from '../style'
import type { ResourceState } from '../resource'
import type { RunDetail, RunStep } from '../types'
import PageState from './PageState.vue'
import RunStatusLine from './RunStatusLine.vue'
import RunTold from './RunTold.vue'
import StaleLine from './StaleLine.vue'

/** The line over the editor's drawing: the run asked for, what it does now and, before it is read, why it is not. */
const props = defineProps<{
  asked: { run: number; number: number }
  run: RunDetail | null
  /** The run as a screen reader is told of it. */
  told: RunDetail | null
  unread: ResourceState | null
  failedAt: Date | null
  readAt: Date | null
  working: RunStep | null
  workingMs: number | null
  waitingStep: RunStep | null
}>()
defineEmits<{ clear: [] }>()

/** Said while the run asked for is not read: the line reads it again, and a reload of the page would lose it. */
const UNREAD = 'This run could not be read yet. The dashboard tries again by itself.'

const words = computed(() => (props.run === null ? '' : nowWords(props.run, props)))
const named = computed(() => runOfWords(props.run ?? { id: props.asked.run, version: { number: props.asked.number } }))
const parts = computed(() => {
  const step = props.waitingStep ?? props.working

  return step !== null && words.value.includes(`, ${step.node_id}`) ? aroundId(words.value, step.node_id) : null
})
</script>

<template>
  <div class="flex flex-none flex-wrap items-center gap-x-4 gap-y-1.5 border-b border-line bg-ground px-4 py-2">
    <RunStatusLine v-if="run" :run="run" />
    <p class="m-0 min-w-0 break-words">{{ named }} <template v-if="parts">{{ parts.before }}<code class="font-mono text-[13px]">{{ parts.id }}</code>{{ parts.after }}</template><template v-else>{{ words }}</template></p>
    <span class="flex flex-wrap items-center gap-4 sm:ml-auto">
      <RouterLink :to="`/runs/${asked.run}`" :class="nameLink">Open the run</RouterLink>
      <button type="button" :class="secondaryButtonClass" @click="$emit('clear')">Clear the marks</button>
    </span>
    <PageState :state="unread ?? 'ready'" look="part" :message="UNREAD" />
    <StaleLine :state="run === null ? 'loading' : 'ready'" :failed-at="failedAt" :read-at="readAt" />
    <RunTold :run="told" />
  </div>
</template>
