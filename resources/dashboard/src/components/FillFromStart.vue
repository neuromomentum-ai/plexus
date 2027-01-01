<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ApiError, get } from '../api'
import { shortDate } from '../format'
import { runEndedWords } from '../listener'
import { STARTED_BY } from '../runs/names'
import type { StartSource } from '../startFields'
import type { FlowStart, StartsAnswer } from '../types'
import { fieldHelpClass, borderOf, controlClass, labelClass, noteClass } from './fields/style'

/**
 * A choice among the flow's kept starts, newest first, that fills the form below; the slot stands under its help. Nothing is
 * drawn where the read answers none, is refused or finds no flow, and another failure is said. `none`: the read, done or
 * failed, listed nothing. `source`: what the trigger listens to, null where it listens to nothing.
 */
const props = defineProps<{ id: string; slug: string; kind: 'firing' | 'run'; source: StartSource | null }>()
const emit = defineEmits<{ fill: [input: Record<string, unknown>]; none: [] }>()

const WORDS = {
  firing: { label: 'Fill it from a firing', help: "What this flow's trigger caught, newest first. The fields below take what it held.", unread: "What this flow's trigger caught could not be read. Fill the fields by hand, or reload the page." },
  run: { label: 'Fill it from an earlier run', help: "This flow's runs that kept what they were given, newest first. The fields below take what it was given.", unread: 'The earlier runs could not be read. Fill the fields by hand, or reload the page.' },
}

/** How a run started, by its `triggered_by`. */
const HOW: Record<string, string> = {
  manual: 'by hand', draft: 'from the editor', schedule: 'at a time', webhook: 'by a webhook', mcp: 'by an outside agent',
}

const starts = ref<FlowStart[]>([])
const chosen = ref('')
// The read failed otherwise than by a refusal or a missing flow.
const unread = ref(false)

/** The flow of a run that ended, where the trigger does not listen to it; null where it does. */
const otherFlow = (start: FlowStart): string | null => (props.source?.kind === 'flow' && props.source.name === start.source ? null : start.source)

/** What a firing caught: a run that ended, or `{event}, {source} {subject}`; an outside agent's start says who made it. */
const caught = (start: FlowStart): (string | null)[] => {
  if (start.by === STARTED_BY.mcp) {
    return [startedHow(start)]
  }

  return start.by === 'flow'
    ? [runEndedWords(start.subject ?? '', start.event ?? '', otherFlow(start)).join('')]
    : [start.event, [start.source, start.subject].filter((part) => part !== null && part !== '').join(' ')]
}

/** A firing by what it caught and its date and time, each part it lacks left out. */
const firingWords = (start: FlowStart): string => [...caught(start), shortDate(start.at, false)].filter((part) => part !== null && part !== '').join(', ')

/** How a run started; one that another flow called names that flow. */
const startedHow = (start: FlowStart): string =>
  start.by === STARTED_BY.subflow ? (start.source === null ? 'by a call' : `called by ${start.source}`) : (HOW[start.by] ?? start.by)

const wordsOf = (start: FlowStart): string =>
  props.kind === 'run' ? `${shortDate(start.at, false)}, ${startedHow(start)}, version ${start.version ?? ''}` : firingWords(start)

onMounted(async () => {
  try {
    const answer = await get<StartsAnswer>(`flows/${encodeURIComponent(props.slug)}/starts`)
    starts.value = Array.isArray(answer.starts) ? answer.starts : []
  } catch (error) {
    starts.value = []
    unread.value = !(error instanceof ApiError && (error.status === 403 || error.status === 404))
  }

  if (starts.value.length === 0) {
    emit('none')
  }
})

function choose(value: string): void {
  chosen.value = value
  const start = starts.value[Number(value)]

  if (value !== '' && start !== undefined) {
    emit('fill', { ...start.input })
  }
}
</script>

<template>
  <div v-if="starts.length > 0" class="flex min-w-0 flex-col gap-1">
    <label :for="`${id}-choice`" :class="labelClass">{{ WORDS[kind].label }}</label>
    <select
      :id="`${id}-choice`"
      :value="chosen"
      :aria-describedby="`${id}-help`"
      :class="[controlClass, borderOf(false), 'cursor-pointer']"
      @change="choose(($event.target as HTMLSelectElement).value)"
    >
      <!-- Nothing is chosen until a start is: a fill changes what the form holds. -->
      <option value="" disabled></option>
      <option v-for="(start, at) in starts" :key="at" :value="String(at)">{{ wordsOf(start) }}</option>
    </select>
    <p :id="`${id}-help`" :class="fieldHelpClass">{{ WORDS[kind].help }}</p>
    <slot />
  </div>
  <p v-else-if="unread" :class="[noteClass, 'text-muted']">{{ WORDS[kind].unread }}</p>
</template>
