<script setup lang="ts">
import { computed } from 'vue'
import type { Sign } from '../schedules/page'

const props = defineProps<{ sign: Sign }>()

const COMMAND = 'plexus:schedule'
const LINE = `Schedule::command('${COMMAND}')->everyMinute();`
// A line to be typed is shown as it is typed: no arrow in place of its two signs.
const codeClass = 'font-mono text-[13px] [font-variant-ligatures:none]'
const firstClass = 'inline-flex min-w-0 items-start gap-2 font-semibold'

const box = computed(() =>
  props.sign.kind === 'ran'
    ? 'border-solid border-line bg-surface'
    : props.sign.kind === 'unknown'
      ? 'border-dashed border-line-strong bg-surface text-muted'
      : 'border-solid border-warn-ink bg-warn-tint text-warn-ink',
)
const second = computed(() => (props.sign.kind === 'ran' ? 'text-muted' : 'basis-full'))
</script>

<template>
  <!-- Told in words: the mark and the colour repeat them. -->
  <div class="flex flex-wrap items-start gap-x-3 gap-y-1.5 rounded-xl border px-4 py-3" :class="box">
    <span v-if="sign.kind === 'ran'" :class="firstClass">
      <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-[3px] flex-none"><circle cx="7" cy="7" r="6" class="fill-pass" /></svg>
      <span>The scheduler ran {{ sign.ago }} ago.</span>
    </span>
    <!--
      One element for every sign, empty while the scheduler is healthy, so a screen reader hears the change to a warning.
      An age that moves is kept out of what is heard.
    -->
    <span role="status" :class="sign.kind === 'ran' ? 'sr-only' : [firstClass, sign.kind === 'unknown' ? 'text-ink' : '']">
      <template v-if="sign.kind !== 'ran'">
        <svg v-if="sign.kind !== 'unknown'" aria-hidden="true" width="14" height="14" viewBox="0 0 16 16" class="mt-[3px] flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" /></svg>
        <span v-if="sign.kind === 'late'">The scheduler last ran <span aria-live="off">{{ sign.ago }} ago</span>, on {{ sign.at }}.</span>
        <span v-else-if="sign.kind === 'never'">The scheduler has not run on this host yet.</span>
        <span v-else-if="sign.kind === 'queue'">{{ sign.sentence }}</span>
        <span v-else>This page cannot say when the scheduler last ran.</span>
      </template>
    </span>
    <span class="min-w-0 [overflow-wrap:anywhere]" :class="second">
      <template v-if="sign.kind === 'ran'">It runs every minute: it starts the times below and wakes the runs that wait.</template>
      <template v-else-if="sign.kind === 'late'">Until it runs again no time below starts a run and no waiting run goes on. Check that the application's scheduler is running and that it holds <code :class="codeClass">{{ COMMAND }}</code>.</template>
      <template v-else-if="sign.kind === 'never'">Add <code :class="codeClass">{{ LINE }}</code> to <code :class="codeClass">routes/console.php</code> and keep the application's scheduler running.</template>
      <template v-else-if="sign.kind === 'queue'">The scheduler ran {{ sign.ago }} ago and started nothing. Set a queue connection that a worker plays.</template>
      <template v-else>The table that records it is not in this database yet. Run <code :class="codeClass">php artisan migrate</code>.</template>
    </span>
  </div>
</template>
