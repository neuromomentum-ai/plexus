<script setup lang="ts">
import { useId } from 'vue'
import type { TakenLine } from './fields/inputFields'

/** The fields a run is given, read only: a line a field, under the note of where they are named. */
defineProps<{ heading: string; note?: string; lines: TakenLine[] }>()

const ids = useId()
</script>

<template>
  <div role="group" :aria-labelledby="`${ids}-heading`" class="flex min-w-0 flex-col gap-1">
    <span :id="`${ids}-heading`" class="text-[13px] font-medium leading-[18px] text-ink">{{ heading }}</span>
    <p v-if="note !== undefined" class="m-0 min-w-0 text-[13px] leading-[18px] text-muted [overflow-wrap:anywhere]">{{ note }}</p>
    <ul role="list" class="m-0 mt-1 flex min-w-0 list-none flex-col gap-1 rounded-lg border border-line bg-ground px-3 py-2.5">
      <li v-for="(line, at) in lines" :key="at" class="min-w-0 text-[13px] leading-[18px] [overflow-wrap:anywhere]">
        <code class="font-mono text-[13px] text-ink">{{ line.path }}</code>{{ ' ' }}<span class="text-muted">{{ line.words }}</span>
      </li>
    </ul>
  </div>
</template>
