<script setup lang="ts">
import { ariaDescribedBy } from './ids'
import { computed, nextTick, ref } from 'vue'
import { pathWords } from '../../format'
import { labelClass, noteClass, wideButtonClass } from './style'
import type { StoredEntry } from './values'
import { wrapClass } from '../../style'

/**
 * What is stored that no field draws, read only: each entry a card of its path and its value as JSON on one line, why
 * it is not sent where one is said, and a button that removes it (none when `readOnly`). `more` are further groups, each
 * under its own help.
 */
const props = defineProps<{ id: string; label: string; help: string | null; entries: StoredEntry[]; more?: { help: string; entries: StoredEntry[] }[]; readOnly?: boolean }>()
const emit = defineEmits<{ remove: [path: string[], entry: StoredEntry] }>()

const groups = computed(() => [{ help: props.help, entries: props.entries }, ...(props.more ?? [])].filter((group) => group.entries.length > 0))
const headingId = `${props.id}-heading`
const entryId = (group: number, at: number): string => `${props.id}--group-${group}-entry-${at}`
/** The reason and the help an entry's Remove is described by. */
const describedBy = (group: number, at: number, entry: StoredEntry, help: string | null): string =>
  ariaDescribedBy(entry.why === undefined ? '' : `${entryId(group, at)}-why`, help === null ? '' : `${props.id}--group-${group}-help`) ?? ''

const held = ref<HTMLElement | null>(null)

/** The entry removed, and focus moved on to the button that takes its place, else the one before. */
function remove(entry: StoredEntry, event: MouseEvent): void {
  const before = [...(held.value?.querySelectorAll('button') ?? [])].indexOf(event.currentTarget as HTMLButtonElement)

  emit('remove', entry.path, entry)
  void nextTick(() => {
    const left = [...(held.value?.querySelectorAll('button') ?? [])]

    left[Math.min(before, left.length - 1)]?.focus()
  })
}
</script>

<template>
  <div v-if="groups.length > 0" ref="held" role="group" :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-2">
    <span :id="headingId" :class="labelClass">{{ label }}</span>
    <div class="flex min-w-0 flex-col gap-3">
      <div v-for="(group, g) in groups" :key="g" class="flex min-w-0 flex-col gap-2">
        <p v-if="group.help !== null" :id="`${id}--group-${g}-help`" :class="[noteClass, 'text-muted']">{{ group.help }}</p>
        <ul role="list" class="m-0 flex list-none flex-col gap-2 p-0">
          <li v-for="(entry, at) in group.entries" :key="at" class="flex min-w-0 flex-col gap-1.5 rounded-lg border border-solid border-line bg-ground px-2.5 py-2">
            <span v-if="entry.typed?.text !== null" class="flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-0.5">
              <code v-if="entry.typed === undefined" class="font-mono text-[13px] leading-5 text-ink" :class="wrapClass">{{ pathWords(entry.path) }}</code>
              <!-- Text, never markup: the value as JSON on one line, or a text as typed, wrapping where it is long. -->
              <code class="whitespace-pre-wrap font-mono text-[12px] leading-5 text-muted" :class="wrapClass">{{ entry.typed?.text ?? JSON.stringify(entry.value) }}</code>
            </span>
            <p v-if="entry.why !== undefined" :id="`${entryId(g, at)}-why`" :class="[wrapClass, noteClass, 'text-muted']">{{ entry.why }}</p>
            <div v-if="!readOnly">
              <button type="button" :class="wideButtonClass" :aria-describedby="describedBy(g, at, entry, group.help) || undefined" :aria-label="entry.typed?.remove" @click="remove(entry, $event)">{{ entry.typed === undefined ? `Remove ${pathWords(entry.path)}` : 'Remove' }}</button>
            </div>
          </li>
        </ul>
      </div>
    </div>
  </div>
</template>
