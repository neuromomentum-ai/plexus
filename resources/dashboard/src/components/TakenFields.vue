<script setup lang="ts">
import { useId } from 'vue'
import type { TakenLine } from './fields/inputFields'
import { groupHeadingClass } from './fields/style'
import { wrapClass } from '../style'

/**
 * The fields a run is given, read only: a line a field, under the note of where they are named. Without a `heading` the
 * lines stand under the caller's own label.
 */
defineProps<{ heading?: string; note?: string; lines: TakenLine[] }>()

const ids = useId()
</script>

<template>
  <div :role="heading === undefined ? undefined : 'group'" :aria-labelledby="heading === undefined ? undefined : `${ids}-heading`" class="flex min-w-0 flex-col gap-1">
    <span v-if="heading !== undefined" :id="`${ids}-heading`" :class="groupHeadingClass">{{ heading }}</span>
    <p v-if="note !== undefined" class="m-0 text-[13px] leading-[18px] text-muted" :class="wrapClass">{{ note }}</p>
    <ul role="list" class="m-0 mt-1 flex min-w-0 list-none flex-col gap-1 rounded-lg border border-line bg-ground px-3 py-2.5">
      <li v-for="(line, at) in lines" :key="at" class="text-[13px] leading-[18px]" :class="wrapClass">
        <code class="font-mono text-[13px] text-ink">{{ line.path }}</code>{{ ' ' }}<span class="text-muted">{{ line.words }}</span>
        <p v-if="line.what !== undefined && line.what !== ''" class="m-0 min-w-0 text-muted">{{ line.what }}</p>
      </li>
    </ul>
  </div>
</template>
