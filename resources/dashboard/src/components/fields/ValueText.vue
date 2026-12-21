<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import type { Graph } from '../../graph/edit'
import type { Field, TypedName } from '../../types'
import type { PieceLook } from '../../values/editor'
import { sourcesFor } from '../../values/offered'
import { drawable, inWords, pathWords, piecesOf, sourceOf } from '../../values/path'
import { askedFrom, changedAt, takenBack, type Place } from '../../values/refocus'
import Note from './Note.vue'
import { errorClass, labelClass, noteClass, wideButtonClass } from './style'
import { textFrom, textNote, textShown } from './values'
import ValueTextBox from './ValueTextBox.vue'
import { wideHeading } from './wide'
import WideEditor from './WideEditor.vue'

/**
 * A text with values: words typed, and each value of the run put in as one piece. `kept` is what the newest kept
 * start of the trigger's event names, `rows` the least height in lines. It is drawn from `value`
 * when it is made, or from the field's default where nothing is stored, and every change is sent in `update`.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  help: string | null
  changed: string | null
  graph: Graph
  problems: string[]
  kept?: TypedName[]
  rows?: number
  /** The label is a name, drawn in the code font. */
  code?: boolean
  /** The type of the value in words, said beside the label. */
  type?: string
  /** A fault of the field as a whole, said under it, and its box drawn refused. */
  fault?: string
  /** A row among others: the help is the one given alone, without how a value is put in. */
  inRow?: boolean
  /** The stored version holds no value of the key, so the default typed again writes none. */
  unstored?: boolean
}>()

const emit = defineEmits<{ update: [value: unknown]; history: [step: 'undo' | 'redo']; seal: [] }>()

const HELP = 'Type the words; put a value of the run in with the button, or by typing {{.'

/** No key for this long ends a stretch of typing, which one Undo takes back. */
const PAUSE = 1000

const labelId = `${props.id}-label`
const helpId = `${props.id}-help`
const underId = `${props.id}-under`

/** The text when the field is drawn: the stored one, or the default where nothing is stored. */
const first = props.value === undefined && props.field.default !== undefined ? props.field.default : textShown(props.value)
/** Nothing is stored, now or in the stored version: the default again writes no key, as emptied does. */
const fromDefault = props.field.default !== undefined && (props.value === undefined || props.unstored === true)
const text = ref(first)

const note = computed(() => textNote(props.value))
const noteId = `${props.id}-note`

const node = computed(() => props.graph.nodes.find((one) => one.id === props.nodeId) ?? null)
const sources = computed(() => sourcesFor(props.graph, props.nodeId, props.kept ?? []))
const offered = computed(() => new Set(sources.value.flatMap((source) => source.rows.map((row) => row.path))))

function look(path: string): PieceLook {
  const state = node.value?.states?.[path] ?? (offered.value.has(path) ? 'known' : null)

  return { words: pathWords(path), state }
}

/** Changes whenever a piece's look may: the server's states, or what the list offers. */
const drawn = computed(() => JSON.stringify([node.value?.states ?? {}, [...offered.value].sort()]))

const paths = computed(() => new Set(piecesOf(text.value).map((piece) => piece.path)))

/** The field's own fault, then the node's problems that name a path it holds, said with its label and the path in words. */
const faults = computed(() => [
  ...(props.fault === undefined ? [] : [props.fault]),
  ...props.problems.filter((problem) => paths.value.has(/^reads (\S+), and /.exec(problem)?.[1] ?? '')).map((problem) => `${props.field.label} ${inWords(problem)}`),
])

/** Once for each node a piece reads that not every run passes before this one. */
const notes = computed(() => {
  const mayNotRun = new Set(sources.value.filter((source) => source.mayNotRun).map((source) => source.key))
  const read = piecesOf(text.value)
    .filter((piece) => drawable(piece, text.value))
    .map((piece) => sourceOf(piece.path))
    .flatMap((source) => (source.kind === 'node' && source.id !== null && mayNotRun.has(source.id) ? [source.id] : []))

  return [...new Set(read)].map((id) => `Not every run passes ${id} before this node; where it has not run, this is empty.`)
})

const described = computed(() => [...new Set([...props.describedBy.split(' '), props.inRow === true && props.help === null ? '' : helpId, underId, note.value === null ? '' : noteId])].filter((id) => id !== '').join(' '))

const fieldBox = ref<InstanceType<typeof ValueTextBox> | null>(null)
const wideBox = ref<InstanceType<typeof ValueTextBox> | null>(null)
const wideView = ref<InstanceType<typeof WideEditor> | null>(null)

let pause: ReturnType<typeof setTimeout> | undefined

function sealLater(): void {
  clearTimeout(pause)
  pause = setTimeout(() => emit('seal'), PAUSE)
}

/** A change made in one of the two editors: the other follows, and a piece put in or taken out is a step of its own. */
function edited(from: 'field' | 'wide', now: string): void {
  const pieces = (of: string): number => piecesOf(of).filter((piece) => drawable(piece, of)).length
  const other = from === 'field' ? wideBox.value : fieldBox.value
  const own = pieces(now) !== pieces(text.value)

  other?.setText(now)
  text.value = now

  if (own) {
    clearTimeout(pause)
    emit('seal')
  }

  emit('update', fromDefault && now === props.field.default ? undefined : textFrom(now))

  if (own) {
    emit('seal')
  } else {
    sealLater()
  }
}

/** Undo or Redo asked from the field or its wide view: the form is drawn again, and that editor takes the focus. */
function history(place: Place, step: 'undo' | 'redo'): void {
  clearTimeout(pause)
  askedFrom(props.nodeId, props.field.key, text.value, place)
  emit('history', step)
}

onMounted(async () => {
  const before = takenBack(props.nodeId, props.field.key)

  if (before === null) {
    return
  }

  const at = changedAt(before.text, text.value)
  // The field first: the wide view gives the focus back to what had it when it opened.
  fieldBox.value?.caretAt(at)

  if (before.place === 'wide') {
    await wideView.value?.open()
    wideBox.value?.caretAt(at)
  }
})

onBeforeUnmount(() => clearTimeout(pause))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div class="min-w-0"
        ><span :id="labelId" :class="[labelClass, code ? 'font-mono [overflow-wrap:anywhere]' : '']" @click="fieldBox?.focus()">{{ field.label }}</span
        ><template v-if="type !== undefined">{{ ' ' }}<span class="text-[13px] leading-[18px] text-muted">{{ type }}</span></template>
      </div>
      <button type="button" :class="wideButtonClass" @click="wideView?.open()">Open{{ ' ' }}<span class="sr-only">{{ field.label }}{{ ' ' }}</span>wide</button>
    </div>
    <ValueTextBox
      ref="fieldBox"
      :text="first"
      :labelled-by="labelId"
      :described-by="described"
      :look="look"
      :sources="sources"
      :drawn="drawn"
      :list-id="`${id}-values`"
      :rows="rows ?? 4"
      :refused="faults.length > 0"
      @change="edited('field', $event)"
      @history="history('field', $event)"
      @piece="emit('seal')"
      @choosing="emit('seal')"
    />
    <button type="button" :class="[wideButtonClass, 'self-start']" @click="fieldBox?.ask()">Insert a value</button>
    <Note v-if="note !== null" :id="noteId" :text="note" />
    <p v-if="!inRow || help !== null" :id="helpId" :class="[noteClass, 'text-muted']">
      <template v-if="help !== null">{{ help }}<template v-if="!inRow">{{ ' ' }}</template></template><template v-if="!inRow">{{ HELP }}</template>
    </p>
    <!-- Always there, so the editor is described by it whether or not it holds a line. -->
    <div :id="underId" class="flex min-w-0 flex-col gap-1">
      <p v-for="fault in faults" :key="fault" role="alert" :class="errorClass">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ fault }}</span>
      </p>
      <p v-for="line in notes" :key="line" :class="[noteClass, 'text-muted']">{{ line }}</p>
    </div>
    <WideEditor ref="wideView" :heading="wideHeading(nodeId, field.label)" :help="help === null ? HELP : `${help} ${HELP}`" :changed="changed" :error="null" :text="text">
      <template #default="{ labelledBy, describedBy }">
        <div class="flex min-h-0 flex-1 flex-col gap-2">
          <ValueTextBox
            ref="wideBox"
            :text="text"
            :labelled-by="labelledBy"
            :described-by="describedBy ?? ''"
            :look="look"
            :sources="sources"
            :drawn="drawn"
            :list-id="`${id}-values-wide`"
            :rows="rows ?? 4"
            :refused="faults.length > 0"
            tall
            @change="edited('wide', $event)"
            @history="history('wide', $event)"
            @piece="emit('seal')"
            @choosing="emit('seal')"
          />
          <button type="button" :class="[wideButtonClass, 'self-start']" @click="wideBox?.ask()">Insert a value</button>
        </div>
      </template>
    </WideEditor>
  </div>
</template>
