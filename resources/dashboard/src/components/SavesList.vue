<script setup lang="ts" generic="Change extends Pick<Saved, 'at' | 'actor' | 'via'>, Row">
import ChangePager from './ChangePager.vue'
import { byWords } from '../fences/page'
import { date } from '../format'
import { cellClass, wrapClass } from '../style'
import type { Change as Saved } from '../types'

/**
 * A page of saves, newest first: each with when, by whom and through what, and a table of what was and became; then the
 * links between the pages and the foot. The `row` slot draws a row's three cells; `under` stands under a save's table.
 */
defineProps<{
  saves: { id: number; change: Change; rows: Row[] }[]
  /** What an id of a save's line begins with; the save's own id ends it. */
  ids: string
  /** The classes of a save's padding. */
  padding: string
  /** The width class of each column. */
  widths: [string, string, string]
  /** What the first column is headed. */
  first: string
  words: { was: string; became: string; newer: string; older: string }
  /** What is said where the page holds no save. */
  none: string
  /** The foot's first sentence; the `foot` slot follows it. */
  footer: string
  route: string
  params?: Record<string, string>
  page: number
  /** The older page, null when there is none; undefined while nothing is read, when no link is drawn. */
  next: number | null | undefined
}>()

defineSlots<{ row: (of: { row: Row }) => unknown; under?: (of: { change: Change }) => unknown; foot?: () => unknown }>()
</script>

<template>
  <p v-if="saves.length === 0" class="m-0 text-muted">{{ none }}</p>
  <ol v-else role="list" class="m-0 flex list-none flex-col gap-3 p-0">
    <li v-for="{ id, change, rows } in saves" :key="id" :class="['flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface', padding]">
      <!-- The line of when and by whom names the save's table. -->
      <p :id="`${ids}${id}`" class="m-0 flex flex-wrap gap-x-2">
        <b class="font-semibold">{{ date(change.at) }}</b>
        <span class="text-muted" :class="wrapClass">{{ byWords(change) }}</span>
      </p>
      <table :aria-labelledby="`${ids}${id}`" class="w-full border-collapse text-left">
        <thead>
          <tr class="text-muted">
            <th v-for="(heading, at) in [first, words.was, words.became]" :key="at" scope="col" :class="[cellClass, widths[at], 'font-medium']">{{ heading }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(row, at) in rows" :key="at" class="border-t border-line">
            <slot name="row" :row="row" />
          </tr>
        </tbody>
      </table>
      <slot name="under" :change="change" />
    </li>
  </ol>

  <ChangePager v-if="next !== undefined" :route="route" :params="params" :page="page" :next="next" :newer="words.newer" :older="words.older" />
  <p class="m-0 text-muted">{{ footer }}<slot name="foot" /></p>
</template>
