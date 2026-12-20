<script setup lang="ts">
import { computed } from 'vue'
import RunCost from './RunCost.vue'
import RunStatus from './RunStatus.vue'
import { TIME } from '../schedules/write'
import { entryWords, missedWords, NEVER_WORDS } from '../trigger'
import { switchWords } from '../triggerWrite'
import type { ScheduleEntry } from '../types'

// The list of a flow's times, as the box draws it awake and asleep: one markup, so the two cannot drift. An asleep time has no
// "Next:" and no missed line, for nothing starts it.
// `notes`: what the last save said of a time, by its name.
const props = defineProps<{ entries: ScheduleEntry[]; may: boolean; busy?: boolean; awake: boolean; queued: boolean; notes?: Record<string, string[]> }>()
defineEmits<{ edit: [name: string]; switch: [name: string]; remove: [name: string] }>()

// A row is keyed by its time's name, unique in a flow, so a time deleted or added above it leaves it as it was. A name that
// is there twice (a stored name that is not a string comes as none) is keyed by its place instead.
const items = computed(() => {
  const names = new Map<string, number>()
  props.entries.forEach((entry) => names.set(entry.name, (names.get(entry.name) ?? 0) + 1))

  return props.entries.map((entry, i) => ({
    key: names.get(entry.name) === 1 ? `name-${entry.name}` : `place-${i}`,
    entry,
    words: entryWords(entry, props.awake && !props.queued),
    missed: props.awake ? missedWords(entry) : null,
    flip: switchWords(entry),
  }))
})
</script>

<template>
  <ul role="list" class="m-0 flex list-none flex-col p-0">
    <li v-for="{ key, entry, words, missed, flip } in items" :key="key" class="flex min-w-0 flex-col gap-1 border-t border-line py-3 first:border-t-0 first:pt-1">
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <h3 class="m-0 font-mono text-[13px] font-semibold [overflow-wrap:anywhere]">{{ entry.name }}</h3>
        <span v-if="entry.words !== null" class="font-semibold">{{ entry.words }}</span>
        <span v-else class="font-mono text-[13px] [overflow-wrap:anywhere]">{{ entry.cron }}</span>
        <span class="text-muted [overflow-wrap:anywhere]">{{ entry.timezone }}</span>
        <span
          class="rounded-full border px-2 text-[13px] font-medium"
          :class="entry.on ? 'border-pass-ink text-pass-ink' : 'border-line-strong text-muted'"
        >{{ entry.on ? 'On' : 'Off' }}</span>
        <span v-if="may" class="ml-auto flex flex-wrap gap-2">
          <button
            type="button"
            :aria-label="`${TIME.edit} the time ${entry.name}`"
            :aria-disabled="busy ? 'true' : undefined"
            class="h-[30px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink"
            @click="$emit('edit', entry.name)"
          >
            {{ TIME.edit }}
          </button>
          <button
            type="button"
            :aria-label="flip.label"
            :aria-disabled="busy ? 'true' : undefined"
            class="h-[30px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink"
            @click="$emit('switch', entry.name)"
          >
            {{ flip.button }}
          </button>
          <button
            type="button"
            :aria-label="`Delete the time ${entry.name}`"
            :aria-disabled="busy ? 'true' : undefined"
            class="h-[30px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink"
            @click="$emit('remove', entry.name)"
          >
            Delete
          </button>
        </span>
      </div>
      <p class="m-0 flex flex-wrap items-center gap-x-2 gap-y-1">
        <template v-if="words.last !== null && entry.last !== null">
          <span>Last:</span>
          <RouterLink :to="`/runs/${words.last.id}`" class="font-medium text-ink underline">{{ words.last.at }}</RouterLink>
          <RunStatus :status="entry.last.status" :failure="entry.last.failure" :expired="entry.last.expired" />
          <span class="font-mono text-[13px]"><RunCost :run="entry.last" /></span>
        </template>
        <span v-else class="text-muted">{{ words.none }}</span>
      </p>
      <p v-if="missed !== null" class="m-0 max-w-[80ch] text-warn-ink">{{ missed }}</p>
      <p v-for="(note, at) in notes?.[entry.name] ?? []" :key="at" class="m-0 max-w-[80ch] text-warn-ink [overflow-wrap:anywhere]">{{ note }}</p>
      <p v-if="entry.fault !== null" class="m-0 text-warn-ink">{{ entry.fault }}</p>
      <p v-else-if="awake && words.next !== null" class="m-0" :class="words.next === NEVER_WORDS ? 'text-warn-ink' : entry.on ? '' : 'text-muted'">{{ words.next }}</p>
    </li>
  </ul>
</template>
