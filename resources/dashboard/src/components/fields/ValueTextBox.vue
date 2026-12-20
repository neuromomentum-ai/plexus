<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { menuPlace } from '../../graph/menus'
import { valueEditor, type PieceLook, type TextRange, type ValueEditor } from '../../values/editor'
import type { Source } from '../../values/offered'
import ValueList from '../ValueList.vue'

/**
 * One editor of a text with values and the list a value is chosen from, which opens at the caret inside this box.
 * `text` is read once, when the editor is made; `look` and `sources` are asked again whenever `drawn` changes.
 */
const props = defineProps<{
  text: string
  labelledBy: string
  describedBy: string
  look: (path: string) => PieceLook
  sources: Source[]
  /** Changes whenever a piece's look may have changed. */
  drawn: string
  listId: string
  rows: number
  refused: boolean
  /** Fills the height it is given, as in the wide view. */
  tall?: boolean
}>()

const emit = defineEmits<{ change: [text: string]; history: [step: 'undo' | 'redo']; piece: []; choosing: [] }>()

const root = ref<HTMLElement | null>(null)
const host = ref<HTMLElement | null>(null)
const editor = shallowRef<ValueEditor | null>(null)

/** Whether the editor has had the focus: until then its caret stands at the start, where nobody put it. */
let entered = false

/** Where the list stands in this box, its width, and the range a chosen value replaces; null while it is closed. */
const asking = ref<{ range: TextRange; left: number; top: number; width: number } | null>(null)

/** The widest the list is drawn, as wide as its box at most; under 640 px it is the box's whole width. */
const LIST_WIDTH = 360
const LIST_HEIGHT = 440
const NARROW = 640

/** Where the list opens: under the range's start, kept inside the window, and given in this box's pixels. */
function place(range: TextRange): { left: number; top: number; width: number } {
  const box = root.value!.getBoundingClientRect()
  const at = editor.value!.view.coordsAtPos(range.from) ?? editor.value!.view.contentDOM.getBoundingClientRect()
  const width = window.innerWidth < NARROW ? box.width : Math.min(LIST_WIDTH, box.width)
  const room = { width: window.innerWidth, height: window.innerHeight }
  const found = menuPlace({ x: at.left, y: at.bottom + 4 }, { width, height: Math.min(LIST_HEIGHT, room.height - 16) }, room)
  const left = window.innerWidth < NARROW ? 0 : Math.max(0, Math.min(found.x - box.left, box.width - width))

  return { left, top: found.y - box.top, width }
}

onMounted(() => {
  editor.value = valueEditor({
    parent: host.value!,
    text: props.text,
    labelledBy: props.labelledBy,
    describedBy: props.describedBy,
    look: (path) => props.look(path),
    onChange: (text) => emit('change', text),
    onAsk: (range) => {
      asking.value = { range, ...place(range) }
    },
    onHistory: (step) => emit('history', step),
    onPiece: () => emit('piece'),
  })
  editor.value.view.contentDOM.addEventListener('focus', () => (entered = true), { once: true })
  // What the browser tests read: the stored text, of which the view draws only the lines in sight.
  Object.defineProperty(host.value!, 'storedText', { configurable: true, get: () => editor.value?.text() ?? '' })
})

onBeforeUnmount(() => {
  editor.value?.destroy()
  editor.value = null
})

watch(
  () => props.describedBy,
  (describedBy) => editor.value?.describe(describedBy),
)
watch(
  () => props.drawn,
  () => editor.value?.refresh(),
)

function choose(path: string): void {
  const range = asking.value!.range
  asking.value = null
  emit('choosing')
  editor.value?.put(path, range)
  editor.value?.focus()
}

/** The list closed with nothing chosen: braces typed stay words, and the focus comes back where Escape left it. */
function closed(): void {
  const list = document.getElementById(props.listId)
  asking.value = null
  editor.value?.keepWords()

  if (list?.contains(document.activeElement) === true) {
    editor.value?.focus()
  }
}

/** Opens the list for the selection, as the button that puts a value in does; in a field never entered, at its end. */
function ask(): void {
  const view = editor.value?.view

  if (view !== undefined && !entered) {
    view.dispatch({ selection: { anchor: view.state.doc.length } })
  }

  editor.value?.ask()
}

/** Sets the text from outside, which no change answers. */
function setText(text: string): void {
  editor.value?.setText(text)
}

/** Puts the caret at a place of the text and the focus in the editor. */
function caretAt(at: number): void {
  const view = editor.value?.view

  if (view !== undefined) {
    view.dispatch({ selection: { anchor: Math.min(at, view.state.doc.length) }, scrollIntoView: true })
    view.focus()
  }
}

defineExpose({ ask, setText, caretAt, focus: () => editor.value?.focus(), text: () => editor.value?.text() ?? '' })
</script>

<template>
  <div ref="root" class="relative min-w-0" :class="tall ? 'flex min-h-0 flex-1 flex-col' : ''">
    <div ref="host" class="value-text min-w-0" :class="[refused ? 'is-refused' : '', tall ? 'value-text-tall min-h-0 flex-1' : '']" :style="{ '--rows': rows }"></div>
    <div v-if="asking !== null" class="absolute z-20" :style="{ left: `${asking.left}px`, top: `${asking.top}px`, width: `${asking.width}px` }">
      <ValueList :id="listId" :sources="sources" :at="null" @choose="choose" @close="closed" />
    </div>
  </div>
</template>
