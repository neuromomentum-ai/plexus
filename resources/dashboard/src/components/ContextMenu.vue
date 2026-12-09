<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { firstActive, menuPlace, menuStep, type CloseHow, type MenuItem } from '../graph/menus'

/**
 * A menu of the house (6.5): a `menu` of `menuitem`s, with a separator between groups, drawn over the page at `at` (in the
 * window's coordinates) and moved by `menuPlace` to stand inside the window. The focus goes to the first item that can
 * act, or to the first field of the `#before` slot; the arrows, Home, End and a letter move it, Enter, Space and a click
 * choose. Escape, Tab from an item, a press outside, and a wheel, PageUp, PageDown or a resize that moves what it stands by
 * close it. The `#before` slot stands in the menu's box, before the `menu` and outside its role, since a menu may not hold a
 * field: Tab from its field goes to the first item that can act, Shift+Tab from that item comes back to the field, and
 * Shift+Tab from the field closes the menu as Tab from an item does.
 * The keys are heard on the box and the menu themselves, and those they take go no further.
 */
/** `toggle`: the button that opened the menu, a press on which is not outside it: its own click closes the menu. */
const props = defineProps<{ name: string; items: MenuItem<string>[]; at: { x: number; y: number }; roomy?: boolean; toggle?: HTMLElement | null }>()
const emit = defineEmits<{ choose: [action: string]; close: [how: CloseHow] }>()

const ids = useId()
/** The box: measured, placed, and what a press outside is outside of. */
const box = ref<HTMLElement | null>(null)
const slot = ref<HTMLElement | null>(null)
/** The `menu` itself, which holds the items. */
const list = ref<HTMLElement | null>(null)
/** Where the menu stands: at the anchor until it is measured, then where menuPlace puts it. */
const place = ref({ x: props.at.x, y: props.at.y })

function placed(): void {
  const element = box.value

  if (element === null) {
    return
  }

  const root = document.documentElement
  place.value = menuPlace(props.at, { width: element.offsetWidth, height: element.offsetHeight }, { width: root.clientWidth, height: root.clientHeight })
}

/** The items as drawn, in the order of `items`. */
function entries(): HTMLElement[] {
  return [...(list.value?.querySelectorAll<HTMLElement>('[role="menuitem"]') ?? [])]
}

/** The index of the item that has the focus, or -1. */
function focusedIndex(): number {
  return entries().findIndex((entry) => entry === document.activeElement)
}

function focusItem(index: number): void {
  entries()[index]?.focus()
}

/** The field of what stands before the menu, or null. */
function field(): HTMLElement | null {
  return slot.value?.querySelector<HTMLElement>('input, textarea, select') ?? null
}

/** An item that can act is chosen; an inert one says nothing. */
function pick(index: number): void {
  const item = props.items[index]

  if (item !== undefined && item.reason === null) {
    emit('choose', item.action)
  }
}

function keydown(event: KeyboardEvent): void {
  if (event.isComposing) {
    return
  }

  const at = focusedIndex()

  if (at === -1) {
    return
  }

  if (event.key === 'Tab') {
    event.preventDefault()
    event.stopPropagation()
    const before = field()

    if (event.shiftKey && before !== null && at === firstActive(props.items)) {
      before.focus()
    } else {
      emit('close', 'tab')
    }

    return
  }

  if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    event.stopPropagation()
    pick(at)

    return
  }

  const letter = [...event.key].length === 1

  if (letter && (event.ctrlKey || event.metaKey || event.altKey)) {
    return
  }

  const to = menuStep(props.items, at, event.key)

  if (to === null) {
    return
  }

  event.preventDefault()
  event.stopPropagation()

  if (to !== at) {
    focusItem(to)
  }
}

/** Escape closes, from an item or from what stands before the menu; Tab from what stands before it goes to its first item. */
function boxKeydown(event: KeyboardEvent): void {
  if (event.isComposing) {
    return
  }

  if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    emit('close', 'escape')

    return
  }

  // The page scrolls as the key asks, and the menu, placed once, closes before it.
  if (event.key === 'PageUp' || event.key === 'PageDown') {
    event.stopPropagation()
    emit('close', 'moved')

    return
  }

  if (event.key === 'Tab' && event.target instanceof Node && slot.value?.contains(event.target) === true) {
    event.preventDefault()
    event.stopPropagation()

    if (event.shiftKey) {
      emit('close', 'tab')
    } else {
      focusItem(firstActive(props.items))
    }
  }
}

/**
 * A press inside the box on what takes no focus (its padding, a separator, a label, a reason) leaves the focus where it was,
 * so the menu still hears its keys; an item or a field takes it as ever.
 */
function keepFocus(event: MouseEvent): void {
  if (!(event.target instanceof Element && event.target.closest('[role="menuitem"], input, textarea, select') !== null)) {
    event.preventDefault()
  }
}

/** The browser's own menu is not drawn over ours, except on a field, where it offers Paste. */
function browserMenu(event: MouseEvent): void {
  if (!(event.target instanceof Element && event.target.closest('input, textarea, select') !== null)) {
    event.preventDefault()
  }
}

/** Whether the event happened outside the menu's box. */
function beyond(event: Event): boolean {
  return box.value !== null && !(event.target instanceof Node && box.value.contains(event.target))
}

/** A press anywhere outside the menu's box closes it, and goes on to do what it does there; a press on `toggle` is left to its click. */
function outside(event: PointerEvent): void {
  if (beyond(event) && !(event.target instanceof Node && props.toggle?.contains(event.target) === true)) {
    emit('close', 'outside')
  }
}

/**
 * The reader moves what the menu stands by: a wheel outside its box (which scrolls the page or a scroller, or zooms the
 * drawing) or a resize of the window. The menu is placed once, so it closes; a wheel over its own box (its list of types)
 * does not. PageUp and PageDown typed in it close it too (boxKeydown). What the reader does is heard, not the `scroll`
 * itself: the page scrolls on its own as a menu opens (a choice that makes the page shorter), which must not close it.
 */
function moved(event: Event): void {
  if (event.type === 'resize' || beyond(event)) {
    emit('close', 'moved')
  }
}

onMounted(async () => {
  document.addEventListener('pointerdown', outside, true)
  document.addEventListener('wheel', moved, { capture: true, passive: true })
  window.addEventListener('resize', moved)
  placed()
  await nextTick()

  const before = field()

  if (before !== null) {
    before.focus()
  } else {
    focusItem(firstActive(props.items))
  }
})

onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', outside, true)
  document.removeEventListener('wheel', moved, { capture: true })
  window.removeEventListener('resize', moved)
})

// The menu is drawn anew for another anchor (the page keys it by `at`); items gained or lost while it is open re-place it.
watch(
  () => props.items.length,
  () => void nextTick(placed),
)
</script>

<template>
  <Teleport to="body">
    <!-- The menu's box: what is measured, placed and pressed outside of. It holds what stands before the menu (a field,
         which a menu may not hold) and then the menu itself. As wide as its words (w-max), wherever it stands: measured
         at the anchor, it is not narrowed by the window's edge. No taller than the window with 8 px to spare: what stands
         before the menu gives way first (a list in it scrolls), and the menu's items keep their height; in a window too
         short even for those, the box scrolls. -->
    <div
      ref="box"
      class="fixed z-50 box-border flex max-h-[calc(100dvh-16px)] w-max min-w-[200px] max-w-[min(320px,calc(100vw-16px))] flex-col overflow-y-auto rounded-lg border border-solid border-line bg-surface p-1 text-ink shadow-card"
      :style="{ left: `${place.x}px`, top: `${place.y}px` }"
      @keydown="boxKeydown"
      @mousedown="keepFocus"
      @contextmenu="browserMenu"
    >
      <div v-if="$slots.before" ref="slot" class="flex min-h-0 flex-col">
        <slot name="before" />
      </div>
      <div ref="list" role="menu" :aria-label="name" aria-orientation="vertical" class="flex flex-none flex-col" @keydown="keydown">
        <template v-for="(item, index) in items" :key="item.action">
          <div v-if="index > 0 && item.group !== items[index - 1]!.group" role="separator" class="mx-1.5 my-1 h-px flex-none bg-line" />
          <div
            role="menuitem"
            tabindex="-1"
            :aria-disabled="item.reason === null ? undefined : 'true'"
            :aria-describedby="item.reason === null ? undefined : `${ids}-${index}-reason`"
            :aria-keyshortcuts="item.said ?? undefined"
            class="flex flex-none cursor-pointer items-center gap-3 rounded-md px-2.5 hover:bg-badge focus:outline-2 focus:-outline-offset-2 focus:outline-ink"
            :class="[
              roomy ? 'min-h-11' : item.reason === null ? 'h-8' : 'min-h-8 py-1',
              item.reason !== null ? 'cursor-not-allowed text-muted' : item.danger ? 'text-fail-ink' : '',
            ]"
            @click="pick(index)"
          >
            <!-- The item is named by its words alone: the key is said by aria-keyshortcuts, the reason is its description. -->
            <span class="flex min-w-0 flex-col">
              <span data-words class="[overflow-wrap:anywhere]">{{ item.words }}</span>
              <span v-if="item.reason !== null" :id="`${ids}-${index}-reason`" aria-hidden="true" class="text-xs leading-4 text-muted [overflow-wrap:anywhere]">{{ item.reason }}</span>
            </span>
            <kbd
              v-if="item.key !== null && !roomy"
              aria-hidden="true"
              class="ml-auto flex-none font-mono text-xs"
              :class="item.reason !== null ? 'text-line-strong' : item.danger ? 'text-fail-ink' : 'text-muted'"
            >{{ item.key }}</kbd>
          </div>
        </template>
      </div>
    </div>
  </Teleport>
</template>
