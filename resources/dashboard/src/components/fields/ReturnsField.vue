<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { controlIn } from '../../navigation'
import { NOTHING_SAID, pathsToStore, REFUSED_HOLDS, returnedRows, RETURNS, returnsIn, silentLines, versionWords, type ReturnedRow, type ReturnsRead } from '../../returns'
import { UNREAD } from '../../startFields'
import { noteCodeClass, bareSetOf } from '../../style'
import type { Field } from '../../types'
import LineParts from '../LineParts.vue'
import WarnLine from '../WarnLine.vue'
import { problemsOf } from './faults'
import { ariaDescribedBy } from './ids'
import StoredOnly from './StoredOnly.vue'
import { useStored } from './stored'
import { fieldHelpClass, labelClass, noteClass, rowButtonClass } from './style'
import { drawsStored, textsFrom } from './values'

/**
 * The fields of a flow's output that may go into a run, ticked among what `read` says the flow returns; where nothing
 * says it, the stored ones, each to be removed. `readOnly` lists the ticked ones alone.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  help: string | null
  /** What the chosen flow returns; null while it is read, and with no flow chosen. */
  read: ReturnsRead | null
  /** Whether a flow is chosen. */
  chosen: boolean
  /** The endings the trigger listens to. */
  on: readonly string[]
  problems: string[]
  readOnly?: boolean
}>()
/** `again` asks for one more read of what the flow returns. */
const emit = defineEmits<{ update: [value: unknown]; again: [] }>()

/** The most fields the server takes. */
const MOST = 20

const { stored: asStored, restart } = useStored(!drawsStored('returns', props.value), () => emit('update', undefined))
const stored = computed(() => textsFrom(props.value) ?? [])
const returns = computed(() => returnsIn(props.read))
const reading = computed(() => props.chosen && props.read === null)
const unread = computed(() => props.chosen && props.read === UNREAD)
/** The rows drawn; none while the flow is read, whose fields are not known yet, but in a list that is only read. */
const rows = computed(() => (reading.value && !props.readOnly ? [] : returnedRows(stored.value, returns.value, props.readOnly)))
const ticked = computed(() => new Set(stored.value).size)

/** What stands in the place of the version's line where nothing says what the flow returns, or none is chosen; else null. */
const instead = computed(() =>
  !props.chosen ? RETURNS.choose : props.read === NOTHING_SAID ? (stored.value.length > 0 ? RETURNS.stored : RETURNS.nothing) : null,
)
/** The line of a read that failed: a live region empty while the flow is read, so that each failure is told. */
const failedLine = computed(() => ({ text: unread.value ? RETURNS.unread : '', class: unread.value ? [noteClass, 'text-muted'] : 'sr-only' }))

/** The most is ticked, which a line says. */
const full = computed(() => returns.value !== null && ticked.value === MOST)
/** A box that is ticked is never shut, so a stored field can always be taken out. */
const shut = (row: ReturnedRow): boolean => !row.ticked && (row.refused || ticked.value >= MOST)
const noteId = (at: number, note: number): string => `${props.id}-${at}-note-${note}`
/** What a box is described by: its row's notes, and the line of the most ticked where that alone shuts it. */
const describes = (row: ReturnedRow, at: number): string | undefined =>
  ariaDescribedBy(...row.notes.map((_, n) => noteId(at, n)), full.value && !row.ticked && !row.refused ? `${props.id}-full` : null)

const frame = ref<HTMLElement | null>(null)

/** Writes the paths with one ticked or unticked; the focus of a row that goes with it moves to the row in its place, else to the frame. */
async function set(row: ReturnedRow, at: number, is: boolean): Promise<void> {
  emit('update', pathsToStore(stored.value, returns.value, row.path, is))
  await nextTick()

  if (!rows.value.some((one) => one.path === row.path)) {
    const drawn = [...(frame.value?.querySelectorAll<HTMLElement>('[data-returned]') ?? [])]
    ;(controlIn(drawn[at] ?? drawn.at(-1) ?? null) ?? frame.value)?.focus()
  }
}

/** The button goes while the flow is read, so the focus stays in the frame. */
function readAgain(): void {
  frame.value?.focus()
  emit('again')
}
</script>

<template>
  <StoredOnly v-if="asStored && !readOnly" :id="id" :label="field.label" :value="value" :problems="problemsOf(problems, field.key, true)" @restart="restart" />

  <div v-else-if="readOnly" ref="frame" tabindex="-1" class="flex min-w-0 flex-col gap-1.5">
    <ul role="list" :aria-label="field.label" class="m-0 flex min-w-0 list-none flex-col rounded-lg border border-line bg-ground px-3 py-1">
      <li v-for="row in rows" :key="row.path" data-returned class="py-1 text-[13px] leading-[18px]">
        <div class="flex min-w-0 flex-col">
          <span class="flex min-w-0 flex-wrap items-baseline gap-x-2">
            <span class="min-w-0 font-mono [overflow-wrap:anywhere]">{{ row.path }}</span>{{ ' ' }}<span v-if="row.type !== null" class="text-muted">{{ row.type }}</span>{{ ' ' }}
          </span>
          <WarnLine v-for="(note, n) in row.notes" :key="n" :warn="note.warn"><LineParts :parts="note.parts" :code="noteCodeClass" /></WarnLine>
        </div>
      </li>
    </ul>
    <p v-if="instead !== null" :class="[noteClass, 'text-muted']">{{ instead }}</p>
    <p role="status" :class="failedLine.class">{{ failedLine.text }}</p>
    <button v-if="unread" type="button" :class="[rowButtonClass, 'self-start']" @click="readAgain">{{ RETURNS.again }}</button>
  </div>

  <fieldset v-else :id="id" ref="frame" tabindex="-1" :aria-describedby="describedBy || undefined" :class="bareSetOf('gap-1.5')">
    <legend :class="[labelClass, 'mb-1 p-0']">{{ field.label }}</legend>
    <div v-if="rows.length > 0" class="@container flex min-w-0 flex-col rounded-lg border border-line bg-ground px-3 py-1">
      <div v-for="(row, at) in rows" :key="row.path" data-returned class="flex min-w-0 items-start gap-2 py-1" :style="row.depth > 0 ? { marginLeft: `${row.depth * 24}px` } : undefined">
        <input
          v-if="returns !== null"
          :id="`${id}-${at}`"
          type="checkbox"
          :checked="row.ticked"
          :disabled="shut(row)"
          :aria-label="row.path"
          :aria-describedby="describes(row, at)"
          class="mt-0.5 size-4 flex-none accent-ink enabled:cursor-pointer"
          @change="set(row, at, ($event.target as HTMLInputElement).checked)"
        />
        <div class="flex min-w-0 flex-1 flex-col">
          <component :is="returns === null ? 'span' : 'label'" :for="returns === null ? undefined : `${id}-${at}`" class="flex min-w-0 flex-wrap items-baseline gap-x-2" :class="returns === null || shut(row) ? '' : 'cursor-pointer'">
            <span class="min-w-0 font-mono text-[13px] [overflow-wrap:anywhere]" :class="shut(row) ? 'text-muted' : ''">{{ row.name }}</span
            >{{ ' ' }}<span v-if="row.type !== null" class="text-[13px] leading-[18px] text-muted @max-[20rem]:basis-full">{{ row.type }}</span>
          </component>
          <WarnLine v-for="(note, n) in row.notes" :id="noteId(at, n)" :key="n" :warn="note.warn"><LineParts :parts="note.parts" :code="noteCodeClass" /></WarnLine>
        </div>
        <button v-if="returns === null" type="button" :aria-label="`Remove ${row.path}`" :class="rowButtonClass" @click="set(row, at, false)">Remove</button>
      </div>
    </div>

    <template v-if="returns !== null">
      <p v-for="(parts, n) in silentLines(returns)" :key="n" :class="[noteClass, 'text-muted']"><LineParts :parts="parts" :code="noteCodeClass" /></p>
      <p :class="[noteClass, 'text-muted']">{{ versionWords(returns) }}</p>
    </template>
    <slot />
    <!-- With no flow chosen the sentence takes the help's place. -->
    <p v-if="instead !== null" :id="chosen ? undefined : `${id}-help`" :class="chosen ? [noteClass, 'text-muted'] : fieldHelpClass">{{ instead }}</p>
    <p role="status" :class="failedLine.class">{{ failedLine.text }}</p>
    <button v-if="unread" type="button" :class="[rowButtonClass, 'self-start']" @click="readAgain">{{ RETURNS.again }}</button>
    <template v-if="chosen">
      <p v-if="help !== null" :id="`${id}-help`" :class="fieldHelpClass">{{ help }}</p>
      <p :id="`${id}-full`" role="status" :class="full ? [noteClass, 'text-muted'] : 'sr-only'">{{ full ? RETURNS.full(MOST) : '' }}</p>
      <template v-if="!reading">
        <p v-if="on.includes('failed')" :class="[noteClass, 'text-muted']">{{ RETURNS.failed }}</p>
        <p v-if="on.includes('refused')" :class="[noteClass, 'text-muted']"><LineParts :parts="REFUSED_HOLDS" :code="noteCodeClass" /></p>
      </template>
    </template>
  </fieldset>
</template>
