<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { headingClass, plainListOf, smallHeadingClass, wrapClass } from '../style'

/** A line of the block: who made a change, as the muted words begin it, and what it changed. */
export interface ChangeLine {
  key: string | number
  who: string
  said: string
}

/** "Its last changes": the heading, the way to all of them and a line for each, or the sentence of none. The caller draws the box. */
defineProps<{ id: string; level: 2 | 3; all: { to: RouteLocationRaw; text: string }; none: string; lines: ChangeLine[] }>()
</script>

<template>
  <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
    <component :is="`h${level}`" :id="id" :class="[level === 2 ? headingClass : smallHeadingClass, 'flex-[1_1_240px]']">Its last changes</component>
    <RouterLink :to="all.to" class="text-ink underline">{{ all.text }}</RouterLink>
  </div>
  <p v-if="lines.length === 0" class="m-0 text-muted">{{ none }}</p>
  <ul v-else :aria-labelledby="id" role="list" :class="plainListOf('gap-1.5')">
    <li v-for="line in lines" :key="line.key" :class="wrapClass">
      <span class="text-muted">{{ line.who }}</span> {{ line.said }}
    </li>
  </ul>
</template>
