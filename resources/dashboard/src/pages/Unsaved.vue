<script setup lang="ts">
import { nextTick, ref, useId } from 'vue'
import { noteClass } from '../components/fields/style'
import { discarded } from '../drafts/kept'
import { useListed } from '../drafts/listing'
import { KEPT } from '../drafts/offer'
import { until, type Entry } from '../drafts/store'
import { localDay, when } from '../format'
import { focusHeading } from '../navigation'
import { headingClass, panelClass, secondaryButton28Class, wrapClass } from '../style'

/** The edits kept in this browser, at `/unsaved`: each with what it is of, when it was written and until when it is kept. */
const entries = useListed()
const list = ref<HTMLElement | null>(null)
const headingId = useId()

/** A row that goes, also by another tab's doing: the focus moves to the Discard of the row that takes its place, or of the last, or to the heading. */
async function discard(entry: Entry, at: number): Promise<void> {
  discarded(entry.place, entry.id, entry.written)
  await nextTick()

  if (entries.value.some(({ place, id }) => place === entry.place && id === entry.id)) {
    return
  }

  const beside = list.value?.querySelectorAll('button')[Math.min(at, entries.value.length - 1)]

  if (beside === undefined) {
    void focusHeading()
  } else {
    beside.focus()
  }
}
</script>

<template>
  <!-- One card: the heading and the note above the rows. -->
  <div :class="panelClass" class="w-full max-w-[1120px] py-1">
    <div class="flex min-w-0 flex-col gap-1 px-4 pb-1.5 pt-2.5">
      <h1 :id="headingId" :class="headingClass">{{ KEPT.listHeading }}</h1>
      <p :class="[noteClass, 'text-muted']">{{ KEPT.listNote }}</p>
    </div>

    <p v-if="entries.length === 0" class="m-0 px-4 py-2.5 text-muted">{{ KEPT.none }}</p>
    <ul v-else ref="list" role="list" :aria-labelledby="headingId" class="m-0 list-none p-0">
      <!-- A row stacks where its three parts do not fit side by side. -->
      <li
        v-for="(entry, at) in entries"
        :key="`${entry.place}:${entry.id}`"
        class="grid items-center gap-x-3.5 gap-y-2 px-4 py-2.5 md:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_auto] [&+li]:border-t [&+li]:border-line"
      >
        <div class="flex min-w-0 flex-col">
          <span data-said class="font-medium" :class="wrapClass">{{ entry.name }}</span>
          <span data-said class="text-[13px] leading-[18px] text-muted" :class="wrapClass">{{ KEPT.kind(entry.place, entry.of) }}</span>
        </div>
        <div class="flex min-w-0 flex-col text-[13px] leading-[18px]">
          <span data-said>{{ when(entry.written, new Date()) }}</span>
          <span data-said class="text-muted">{{ KEPT.keptUntil(localDay(until(entry))) }}</span>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <RouterLink :to="entry.to" :class="secondaryButton28Class" class="inline-flex items-center no-underline">
            {{ KEPT.buttons.open }}<span class="sr-only"> {{ entry.name }}</span>
          </RouterLink>
          <button type="button" :class="secondaryButton28Class" @click="discard(entry, at)">
            {{ KEPT.buttons.discard }}<span class="sr-only"> {{ entry.name }}</span>
          </button>
        </div>
      </li>
    </ul>
  </div>
</template>
