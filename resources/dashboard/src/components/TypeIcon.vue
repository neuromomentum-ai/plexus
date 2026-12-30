<script setup lang="ts">
import { FOR_EACH, TRANSFORM } from '../graph/builtIn'

/**
 * A small drawn mark of a node's type: one for each built-in type and one for any other (a
 * host's). It only repeats the type's words beside it, so it is hidden from assistive technology. The types that call a
 * model are drawn in the accent, the rest in ink.
 */
defineProps<{ type: string }>()
</script>

<template>
  <svg aria-hidden="true" width="18" height="18" viewBox="0 0 18 18" class="flex-none fill-none stroke-[1.8]">
    <circle v-if="type === 'agent'" cx="9" cy="9" r="6" class="fill-accent stroke-none" />
    <template v-else-if="type === 'classify'">
      <circle cx="5" cy="9" r="3.5" class="fill-accent stroke-none" />
      <path d="M9 9h3l3 -4M12 9l3 4" class="stroke-accent stroke-[1.6]" />
    </template>
    <template v-else-if="type === 'judge'">
      <circle cx="9" cy="9" r="6.2" class="stroke-accent" />
      <path d="M6 9.2l2.2 2.2L12.2 7" class="stroke-accent" />
    </template>
    <path v-else-if="type === 'condition'" d="M9 2.5L15.5 9L9 15.5L2.5 9z" class="stroke-ink" />
    <path v-else-if="type === 'guard'" d="M9 2l6 2.2v4.6c0 3.4 -2.4 5.8 -6 7.2c-3.6 -1.4 -6 -3.8 -6 -7.2V4.2z" class="stroke-ink" />
    <template v-else-if="type === 'tool'">
      <rect x="3" y="3" width="12" height="12" rx="2" class="stroke-ink" />
      <path d="M6.5 9h5" class="stroke-ink" />
    </template>
    <template v-else-if="type === 'subflow'">
      <rect x="3" y="3" width="12" height="12" rx="2" class="stroke-ink" />
      <rect x="6.5" y="6.5" width="5" height="5" rx="1" class="stroke-ink" />
    </template>
    <!-- Two rows with an arrow between them: values taken from one step and shaped for the next. -->
    <template v-else-if="type === TRANSFORM">
      <rect x="3" y="1.8" width="12" height="3" rx="1" class="stroke-ink" />
      <rect x="3" y="13.2" width="12" height="3" rx="1" class="stroke-ink" />
      <path d="M9 6.8v4M7 9L9 11l2 -2" class="stroke-ink [stroke-linecap:round] [stroke-linejoin:round]" />
    </template>
    <!-- An arrow that turns round a dot: the steps it leads to are repeated for each item. -->
    <template v-else-if="type === FOR_EACH">
      <path d="M15.2 9a6.2 6.2 0 1 1 -1.9 -4.5" class="stroke-ink [stroke-linecap:round] [stroke-linejoin:round]" />
      <path d="M13.8 1.5v3.4h-3.4" class="stroke-ink [stroke-linecap:round] [stroke-linejoin:round]" />
      <circle cx="9" cy="9" r="1" class="stroke-ink" />
    </template>
    <path v-else-if="type === 'trigger.chat'" d="M5 3.5l9 5.5l-9 5.5z" class="fill-ink stroke-none" />
    <!-- A manual trigger: the chat trigger's mark, outlined, so the two read as kin. -->
    <path v-else-if="type === 'trigger.manual'" d="M5.5 4l8 5l-8 5z" class="stroke-ink [stroke-linejoin:round]" />
    <!-- A clock for the times that start a run, and an arrow that meets a bar for a call that comes in from outside. -->
    <template v-else-if="type === 'trigger.schedule'">
      <circle cx="9" cy="9" r="6.2" class="stroke-ink" />
      <path d="M9 5.1V9l2.8 1.7" class="stroke-ink [stroke-linecap:round] [stroke-linejoin:round]" />
    </template>
    <path v-else-if="type === 'trigger.webhook'" d="M2.3 9h9M7.9 5.6l3.4 3.4l-3.4 3.4M14.6 3.4v11.2" class="stroke-ink [stroke-linecap:round] [stroke-linejoin:round]" />
    <!-- A stored record, drawn as a drum of three layers, a bolt for an event that is raised, and a run that ends (a ring) with the arrow it starts. -->
    <template v-else-if="type === 'trigger.record'">
      <ellipse cx="9" cy="4.8" rx="5.6" ry="2.3" class="stroke-ink" />
      <path d="M3.4 4.8v8.4c0 1.3 2.5 2.3 5.6 2.3s5.6 -1 5.6 -2.3V4.8M3.4 9c0 1.3 2.5 2.3 5.6 2.3s5.6 -1 5.6 -2.3" class="stroke-ink" />
    </template>
    <path v-else-if="type === 'trigger.event'" d="M10.4 2L4.5 10h4.2L7.6 16l5.9 -8.2H9.3z" class="stroke-ink [stroke-linejoin:round]" />
    <template v-else-if="type === 'trigger.flow'">
      <circle cx="4.9" cy="9" r="2.6" class="stroke-ink" />
      <path d="M7.5 9h7.6M11.8 5.6l3.4 3.4l-3.4 3.4" class="stroke-ink [stroke-linecap:round] [stroke-linejoin:round]" />
    </template>
    <!-- A closed envelope for a mail an application hands over. -->
    <template v-else-if="type === 'trigger.mail'">
      <rect x="2" y="3.9" width="14" height="10.2" rx="1.6" class="stroke-ink" />
      <path d="M2.6 5.2L9 10l6.4 -4.8" class="stroke-ink [stroke-linecap:round] [stroke-linejoin:round]" />
    </template>
    <!-- The output's mark, struck through for the step that ends a run as failed. -->
    <template v-else-if="type === 'output' || type === 'fail'">
      <rect x="2" y="5" width="14" height="8" rx="4" class="stroke-ink" />
      <path v-if="type === 'fail'" d="M4.4 15.2L13.6 2.8" class="stroke-ink [stroke-linecap:round]" />
    </template>
    <template v-else-if="type === 'approval'">
      <circle cx="9" cy="6" r="3" class="stroke-ink [stroke-linecap:round]" />
      <path d="M3.2 15.5c0.6 -3.2 3 -5 5.8 -5s5.2 1.8 5.8 5" class="stroke-ink [stroke-linecap:round]" />
    </template>
    <path
      v-else-if="type === 'delay'"
      d="M4.5 2.5h9M4.5 15.5h9M5.5 2.5c0 4 7 4.5 7 6.5s-7 2.5-7 6.5M12.5 2.5c0 4 -7 4.5 -7 6.5s7 2.5 7 6.5"
      class="stroke-ink [stroke-linecap:round] [stroke-linejoin:round]"
    />
    <path v-else d="M6.5 3.5L2 9l4.5 5.5M11.5 3.5L16 9l-4.5 5.5" class="stroke-ink" />
  </svg>
</template>
