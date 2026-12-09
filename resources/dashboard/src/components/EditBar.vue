<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch, type CSSProperties } from 'vue'
import { barName, type KeyWords } from '../graph/editWords'

type Way = 'undo' | 'redo' | 'delete' | 'duplicate' | 'copy' | 'paste'
type Tip = { what: string; reach: string | null }

const props = defineProps<{
  /** One who may edit or arrange: Undo and Redo are drawn. */
  history: boolean
  /** One who may edit: Delete is drawn, after a separator. */
  deletes: boolean
  /** One who may edit: Duplicate is drawn right of Delete, in its group. */
  duplicates: boolean
  /** One who may edit or arrange: Copy is drawn in a group of its own, after a separator (6.1). */
  copies: boolean
  /** One who may edit: Paste is drawn right of Copy, in its group (6.1). */
  pastes: boolean
  undoTip: Tip
  redoTip: Tip
  deleteTip: string
  duplicateTip: string
  copyTip: string
  /** What Paste would paste (`pasteName`), or why it cannot. */
  pasteTip: string
  canUndo: boolean
  canRedo: boolean
  canDelete: boolean
  canDuplicate: boolean
  /** Whether something is copied, for Paste to paste. */
  canPaste: boolean
  /**
   * How many nodes Delete, Duplicate and Copy act on: with several, the number is drawn after the word (E4: `Delete 3`) and
   * the button is named `Delete 3 nodes`; with one or none, the button is `Delete` as it was. With none, Copy is inert.
   */
  count: number
  said: string
  /** How many sentences the canvas has said: it changes when the same words are said again, which the status line then tells again. */
  times: number
  keys: KeyWords
}>()
const emit = defineEmits<{ undo: []; redo: []; delete: []; duplicate: []; copy: []; paste: [] }>()

const ids = useId()
const toolbar = ref<HTMLElement | null>(null)
/**
 * The tooltip shown: by the pointer, or by the focus; the pointer's wins, and only one stands. Escape puts both away. A
 * press of a button that acts puts its own away (`pressed`), so that it does not cover what the press has just said; where
 * the pointer rests on that button, the focused button's tooltip is shown instead, unless it is that same one. It stays away
 * while the pointer rests on that button and the focus stays on it, and comes back when the pointer enters it again or the
 * focus comes back to it (`enter`, `focusOn`), or a press finds it cannot act now. A press of a button that cannot act puts
 * nothing away and shows its tooltip, the reason, though a press had put it away.
 */
const hovered = ref<Way | null>(null)
const focused = ref<Way | null>(null)
const pressed = ref<Way | null>(null)
const shown = computed(() => {
  if (hovered.value !== null && hovered.value !== pressed.value) {
    return hovered.value
  }

  return focused.value !== pressed.value ? focused.value : null
})

function enter(way: Way): void {
  hovered.value = way

  if (pressed.value === way) {
    pressed.value = null
  }
}

function focusOn(way: Way): void {
  focused.value = way

  if (pressed.value === way) {
    pressed.value = null
  }
}

/** Escape puts the tooltip away wherever the focus is (WCAG 1.4.13), and moves nothing. */
function away(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    hovered.value = null
    focused.value = null
  }
}

watch(shown, (now, before) => {
  if (now !== null && before === null) {
    document.addEventListener('keydown', away)
  } else if (now === null) {
    document.removeEventListener('keydown', away)
  }
})
onBeforeUnmount(() => document.removeEventListener('keydown', away))

/** The margin a tooltip keeps from the window's sides. */
const EDGE = 16

/** The bar's own box: from 1024 px the graph's column, which clips what overflows it, ends at its right edge. */
const bar = ref<HTMLElement | null>(null)

/**
 * Each tooltip hangs under its own button, so the bar may wrap onto a second row and the pointer still goes straight down
 * from the button onto its tooltip (WCAG 1.4.13). It is shown whole inside the bar's own box: it starts at the button's
 * left edge and is moved left, in whole pixels, just as far as it must to end inside the bar's right edge and 16 px inside
 * the window; never so far that it starts left of the bar or less than 16 px inside the window. A tooltip is 248 px wide
 * at most, and the bar is never narrower, so both hold.
 */
const shift = ref(0)

function placeTip(): void {
  const tip = shown.value === null ? null : document.getElementById(`${ids}-${shown.value}`)
  const holder = tip?.parentElement ?? null

  if (tip === null || holder === null || bar.value === null) {
    return
  }

  const left = holder.getBoundingClientRect().left
  const room = document.documentElement.clientWidth
  const within = bar.value.getBoundingClientRect()
  const start = Math.max(EDGE, within.left)
  const end = Math.min(room - EDGE, within.right)

  shift.value = Math.round(Math.max(start - left, Math.min(0, end - left - tip.offsetWidth)))
}

watch(
  () => [shown.value, props.undoTip, props.redoTip, props.deleteTip, props.duplicateTip, props.copyTip, props.pasteTip, props.canDelete, props.canDuplicate, props.canPaste, props.count],
  placeTip,
  { flush: 'post' },
)

/**
 * The name of Delete, Duplicate and Copy with several: `Delete 3 nodes`, which starts with the words the button shows
 * (`Delete 3`), the count being drawn and hidden from assistive technology; with one or none, the button is named by its word
 * alone.
 */
const nameOf = (word: 'Delete' | 'Duplicate' | 'Copy'): string | undefined => (props.count > 1 ? barName(word, props.count) : undefined)

const tipStyle = computed<CSSProperties>(() => ({ left: `${shift.value}px` }))

const tips = computed(() => ({ undo: props.undoTip, redo: props.redoTip }))
const enabled = computed(() => ({
  undo: props.canUndo,
  redo: props.canRedo,
  delete: props.canDelete,
  duplicate: props.canDuplicate,
  copy: props.count > 0,
  paste: props.canPaste,
}))
const drawn = computed(() => ({ undo: props.keys.undo, redo: props.keys.redo }))
const shortcuts = computed(() => ({ undo: props.keys.said.undo, redo: props.keys.said.redo }))
const words = { undo: 'Undo', redo: 'Redo' } as const

type NodeWay = Exclude<Way, 'undo' | 'redo'>

/** A node button's icon: its view box, its stroke's width, and its shapes (a rounded square, where it has one, then a path). */
interface Icon {
  box: string
  stroke: string
  rect: { x: string; y: string; width: string; height: string; rx: string } | null
  path: string
}

/**
 * The buttons that act on the chosen nodes, in their order on the bar: each with its word, its icon, its tooltip, whether it
 * can act now and its key, drawn and said. `group` is the group it stands in: a separator stands before a group, and before
 * the first when Undo and Redo are drawn. `counted` draws the number chosen after the word, and names the button by it
 * (`nameOf`); Paste brings what is copied, not what is chosen, and is not counted. Only the buttons the reader is offered are in it.
 */
const nodeButtons = computed(() => {
  const all: {
    way: NodeWay
    word: string
    name: string | undefined
    counted: boolean
    offered: boolean
    group: number
    icon: Icon
    tip: string
    can: boolean
    key: string
    said: string
  }[] = [
    {
      way: 'delete',
      word: 'Delete',
      name: nameOf('Delete'),
      counted: true,
      offered: props.deletes,
      group: 1,
      icon: { box: '0 0 14 14', stroke: 'stroke-[1.6]', rect: null, path: 'M2.5 4h9M5.5 4V2.5h3V4M4 4l.5 7.5h5L10 4' },
      tip: props.deleteTip,
      can: enabled.value.delete,
      key: props.keys.delete,
      said: props.keys.said.delete,
    },
    {
      way: 'duplicate',
      word: 'Duplicate',
      name: nameOf('Duplicate'),
      counted: true,
      offered: props.duplicates,
      group: 1,
      icon: { box: '0 0 18 18', stroke: 'stroke-2', rect: { x: '2.5', y: '2.5', width: '9', height: '9', rx: '1.5' }, path: 'M14.5 9.5v6M11.5 12.5h6' },
      tip: props.duplicateTip,
      can: enabled.value.duplicate,
      key: props.keys.duplicate,
      said: props.keys.said.duplicate,
    },
    {
      way: 'copy',
      word: 'Copy',
      name: nameOf('Copy'),
      counted: true,
      offered: props.copies,
      group: 2,
      icon: { box: '0 0 14 14', stroke: 'stroke-[1.6]', rect: { x: '4.5', y: '4.5', width: '7', height: '7', rx: '1.2' }, path: 'M9.5 2.5H3.7a1.2 1.2 0 00-1.2 1.2v5.8' },
      tip: props.copyTip,
      can: enabled.value.copy,
      key: props.keys.copy,
      said: props.keys.said.copy,
    },
    {
      way: 'paste',
      word: 'Paste',
      name: undefined,
      counted: false,
      offered: props.pastes,
      group: 2,
      // A board with its clip at the top.
      icon: { box: '0 0 14 14', stroke: 'stroke-[1.6]', rect: { x: '2.5', y: '3', width: '9', height: '9.5', rx: '1.2' }, path: 'M5 3V1.8h4V3M5 6.5h4M5 9h2.5' },
      tip: props.pasteTip,
      can: enabled.value.paste,
      key: props.keys.paste,
      said: props.keys.said.paste,
    },
  ]

  return all.filter((entry) => entry.offered)
})

/**
 * A press: a button that can act runs its command and puts its tooltip away; one that cannot does nothing, and its tooltip,
 * the reason, is shown, a tooltip a press had put away included.
 */
function press(way: Way): void {
  if (enabled.value[way]) {
    pressed.value = way

    if (way === 'undo') {
      emit('undo')
    } else if (way === 'redo') {
      emit('redo')
    } else if (way === 'delete') {
      emit('delete')
    } else if (way === 'duplicate') {
      emit('duplicate')
    } else if (way === 'copy') {
      emit('copy')
    } else if (way === 'paste') {
      emit('paste')
    } else {
      // A way with no branch of its own fails the types here, rather than falling through to another.
      const none: never = way
      void none
    }
  } else if (pressed.value === way) {
    // It cannot act now (an Undo that undid the last edit): the reason is what this press asks for.
    pressed.value = null
  }
}

function keydown(event: KeyboardEvent): void {
  const buttons = [...(toolbar.value?.querySelectorAll('button') ?? [])]
  const here = buttons.findIndex((button) => button === document.activeElement)
  const to = { ArrowRight: here + 1, ArrowLeft: here - 1, Home: 0, End: buttons.length - 1 }[event.key]

  if (here < 0 || to === undefined) {
    return
  }

  event.preventDefault()
  buttons[(to + buttons.length) % buttons.length]?.focus()
}

/** A tooltip: under its button, as wide as its words up to 248 px and never wider than the window leaves; a bridge over the gap above it. */
const tooltip =
  "absolute top-full z-20 mt-1.5 w-max max-w-[min(248px,calc(100vw-32px))] flex-col [overflow-wrap:anywhere] before:absolute before:inset-x-0 before:-top-1.5 before:h-1.5 before:content-[''] gap-1 rounded-lg bg-ink px-3 py-2 text-[13px] leading-[18px] text-surface shadow-card"

/**
 * Where the status line goes up onto the buttons' row: from 64rem where Delete, Duplicate or Paste stands (one who may edit),
 * from 48rem where the toolbar holds Undo, Redo and Copy alone (one who may arrange). Each class is written whole for Tailwind.
 */
const wide = computed(() => props.deletes || props.duplicates || props.pastes)
const toolbarClass = computed(() => (wide.value ? '@5xl:flex-none' : '@3xl:flex-none'))
const lineClass = computed(() =>
  wide.value ? 'min-h-[1lh] @5xl:flex-1 @5xl:basis-0 @5xl:text-right @5xl:leading-4' : 'min-h-[1lh] @3xl:flex-1 @3xl:basis-0 @3xl:text-right @3xl:leading-4',
)

const button =
  'inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink aria-disabled:cursor-not-allowed aria-disabled:bg-badge aria-disabled:text-muted'
</script>

<template>
  <!-- The edit bar (E3): Undo and Redo for one who may edit or arrange, Delete and Duplicate for one who may edit, Copy for
       one who may edit or arrange and Paste beside it for one who may edit, then what the last edit said. One who may only view has the status line alone. The
       buttons are never `disabled`: one that cannot act says so and does nothing.
       The status line is one line high at least. A sentence longer than its row wraps, and the bar grows by a line for each
       line more: a paste that also says stale readings or a trigger left out can be that long at 1280 px. A sentence names
       three ids at most, so that an ordinary edit's sentence fits its row from 768 px. The bar is a size container: narrower than its threshold
       the status line has a row of its own under the buttons, one line high when it is empty; from it the line stands at
       the right of their row, takes the room left and wraps inside it, two lines being no taller than a button. The
       threshold follows the buttons: 64rem where Delete, Duplicate or Paste stands, 48rem where Undo, Redo and Copy stand
       alone (`wide`). With no buttons it is placed as it always was. -->
  <div ref="bar" class="@container flex flex-none flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-4 py-2">
    <div v-if="history || deletes || duplicates || copies" ref="toolbar" role="toolbar" aria-label="Edit the drawing" class="flex flex-wrap items-center gap-2 max-sm:basis-full" :class="toolbarClass" @keydown="keydown">
      <template v-if="history">
        <div v-for="way in (['undo', 'redo'] as const)" :key="way" class="relative" @pointerenter="enter(way)" @pointerleave="hovered = hovered === way ? null : hovered">
          <button
            type="button"
            :aria-disabled="enabled[way] ? undefined : 'true'"
            :aria-keyshortcuts="shortcuts[way]"
            :aria-describedby="`${ids}-${way}`"
            :class="button"
            @click="press(way)"
            @focus="focusOn(way)"
            @blur="focused = focused === way ? null : focused"
          >
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none fill-none stroke-current stroke-[1.6] [stroke-linecap:round] [stroke-linejoin:round]">
              <path v-if="way === 'undo'" d="M3 5.5h5.5a3 3 0 010 6H5M3 5.5L5.5 3M3 5.5L5.5 8" />
              <path v-else d="M11 5.5H5.5a3 3 0 000 6H9M11 5.5L8.5 3M11 5.5L8.5 8" />
            </svg>
            {{ words[way] }}
          </button>
          <div
            :id="`${ids}-${way}`"
            role="tooltip"
            :class="[tooltip, shown === way ? 'flex' : 'hidden']"
            :style="tipStyle"
          >
            <span class="font-medium">{{ tips[way].what }}</span>
            <kbd v-if="tips[way].reach !== null" class="self-start rounded border border-solid border-surface/40 px-1.5 font-mono text-xs">{{ drawn[way] }}</kbd>
            <span v-if="tips[way].reach !== null">{{ tips[way].reach }}</span>
          </div>
        </div>
      </template>
      <template v-for="(entry, index) in nodeButtons" :key="entry.way">
        <span v-if="index === 0 ? history : entry.group !== nodeButtons[index - 1]!.group" aria-hidden="true" class="h-5 w-px bg-line-strong" />
        <div class="relative" @pointerenter="enter(entry.way)" @pointerleave="hovered = hovered === entry.way ? null : hovered">
          <button
            type="button"
            :aria-disabled="entry.can ? undefined : 'true'"
            :aria-label="entry.name"
            :aria-keyshortcuts="entry.said"
            :aria-describedby="`${ids}-${entry.way}`"
            :class="button"
            @click="press(entry.way)"
            @focus="focusOn(entry.way)"
            @blur="focused = focused === entry.way ? null : focused"
          >
            <svg
              aria-hidden="true"
              width="14"
              height="14"
              :viewBox="entry.icon.box"
              class="flex-none fill-none stroke-current [stroke-linecap:round] [stroke-linejoin:round]"
              :class="entry.icon.stroke"
            >
              <rect v-if="entry.icon.rect !== null" v-bind="entry.icon.rect" />
              <path :d="entry.icon.path" />
            </svg>
            {{ entry.word }}
            <span v-if="entry.counted && count > 1" aria-hidden="true" class="tabular-nums">{{ count }}</span>
          </button>
          <div
            :id="`${ids}-${entry.way}`"
            role="tooltip"
            :class="[tooltip, shown === entry.way ? 'flex' : 'hidden']"
            :style="tipStyle"
          >
            <span class="font-medium">{{ entry.tip }}</span>
            <kbd v-if="entry.can" class="self-start rounded border border-solid border-surface/40 px-1.5 font-mono text-xs">{{ entry.key }}</kbd>
          </div>
        </div>
      </template>
    </div>
    <p
      role="status"
      aria-label="Edits"
      class="m-0 min-w-0 basis-full break-words text-[13px] text-muted"
      :class="history || deletes || duplicates || copies ? lineClass : 'sm:ml-auto sm:basis-auto'"
    ><span :key="times">{{ said }}</span></p>
  </div>
</template>
