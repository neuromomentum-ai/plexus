<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { SEARCH_FIELD } from '../graph/palette'
import type { Offered, Source } from '../values/offered'
import { typeName } from './fields/inputFields'
import { borderOf, controlClass, noteClass } from './fields/style'

/**
 * The list a value is chosen from: a box that finds, then a group of rows for each source. `at` places it in its
 * positioned parent; null draws it in the flow. Each source's rows are a `listbox` the box controls, so the box of a
 * key stands under its source's rows and outside every `listbox`.
 */
const props = defineProps<{ id: string; sources: Source[]; at: { left: number; top: number } | null }>()
const emit = defineEmits<{ choose: [path: string]; close: [] }>()

const NOTHING_FOUND = 'No value is named so.'

/** A key holds none of the six spaces the server reads as spaces, and no brace. */
const NO_KEY = /[ \t\n\v\f\r{}]/

const words = ref('')

/** The sources the search leaves, each with its place in `sources` and each row with its index across every group. */
const shown = computed(() => {
  const wanted = words.value.toLowerCase().split(/\s+/).filter((word) => word !== '')
  const holds = (text: string): boolean => wanted.every((word) => text.toLowerCase().includes(word))
  let index = 0

  return props.sources.flatMap((source, place) => {
    const rows = source.rows.filter((row) => holds(`${row.words}\n${source.heading}`)).map((row) => ({ row, index: index++ }))

    return rows.length > 0 || source.byHand !== null ? [{ source, rows, place }] : []
  })
})
const found = computed((): Offered[] => shown.value.flatMap((part) => part.rows.map((one) => one.row)))
/** Nothing found: the search leaves no row, or no source has a row or a key to offer. */
const none = computed(() => found.value.length === 0 && (words.value.trim() !== '' || shown.value.length === 0))

/** The index of the row the arrows stand at, across every group; -1 for none. */
const active = ref(-1)
watch(found, () => {
  active.value = -1
})

/** Whether the list has chosen or closed: it says nothing more, though the focus leaves it after. */
let ended = false

function choose(path: string): void {
  if (!ended) {
    ended = true
    emit('choose', path)
  }
}

function close(): void {
  if (!ended) {
    ended = true
    emit('close')
  }
}

/** Whether a press inside the list is held: an engine that focuses no pressed button blurs the box to nothing then. */
let pressing = false

/** The focus gone out of the list by Tab or a press outside closes it; a press inside or the window's blur does not. */
function left(event: FocusEvent): void {
  const to = event.relatedTarget

  if (to instanceof Node ? !root.value?.contains(to) : document.hasFocus() && !pressing) {
    close()
  }
}

const released = (): void => {
  pressing = false
}

/** A press on the list's own words keeps the focus where it is; its boxes and buttons take it as they do anywhere. */
function pressed(event: MouseEvent): void {
  pressing = true
  window.addEventListener('mouseup', released, { once: true, capture: true })

  if (!(event.target instanceof Element && event.target.closest('input, button, label') !== null)) {
    event.preventDefault()
  }
}

const optionId = (index: number): string => `${props.id}-value-${index}`
const listId = (place: number): string => `${props.id}-list-${place}`
const headingId = (place: number): string => `${props.id}-source-${place}`
const keyId = (place: number): string => `${props.id}-key-${place}`

const lists = computed(() => shown.value.filter((part) => part.rows.length > 0).map((part) => listId(part.place)).join(' '))

/** The key typed under each source that asks for one, by the source's heading, which no two sources share. */
const keys = reactive<Record<string, string>>({})
const usable = (source: Source): boolean => (keys[source.heading] ?? '') !== '' && !NO_KEY.test(keys[source.heading] ?? '')

function useKey(source: Source): void {
  if (source.byHand !== null && usable(source)) {
    choose(`${source.byHand.prefix}${keys[source.heading]}`)
  }
}

/** Enter in a box of a key uses the key, unless it ends what an input method composes. */
function keyEnter(event: KeyboardEvent, source: Source): void {
  if (!event.isComposing) {
    event.preventDefault()
    useKey(source)
  }
}

const root = ref<HTMLElement | null>(null)
const search = ref<HTMLInputElement | null>(null)

/** The arrows walk the rows of every group, wrapping; Enter chooses the active row. */
function walk(event: KeyboardEvent): void {
  if (event.isComposing) {
    return
  }

  const count = found.value.length

  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()

    if (count > 0) {
      active.value = event.key === 'ArrowDown' ? (active.value + 1) % count : (active.value <= 0 ? count : active.value) - 1
      void nextTick(() => document.getElementById(optionId(active.value))?.scrollIntoView?.({ block: 'nearest' }))
    }

    return
  }

  if (event.key === 'Enter') {
    event.preventDefault()
    const row = found.value[active.value]

    if (row !== undefined) {
      choose(row.path)
    }
  }
}

function escape(event: KeyboardEvent): void {
  if (event.key === 'Escape' && !event.isComposing) {
    event.preventDefault()
    event.stopPropagation()
    close()
  }
}

/** What had the focus when the list opened, given it back when the list goes with the focus inside it. */
const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null

onMounted(() => search.value?.focus())

onBeforeUnmount(() => {
  window.removeEventListener('mouseup', released, { capture: true })
  const inside = root.value?.contains(document.activeElement) === true

  if (inside && opener !== null && opener.isConnected) {
    opener.focus()
  }
})

const placed = computed(() => (props.at === null ? {} : { left: `${props.at.left}px`, top: `${props.at.top}px` }))
const button = 'h-8 flex-none rounded-md border border-solid border-line-strong px-2.5 text-[13px] font-medium leading-4'
</script>

<template>
  <div
    :id="id"
    ref="root"
    role="dialog"
    :aria-labelledby="`${id}-heading`"
    :style="placed"
    class="z-20 box-border flex max-h-[min(440px,calc(100dvh-16px))] min-w-0 flex-col rounded-lg border border-solid border-line bg-surface shadow-card max-sm:left-0! max-sm:w-full max-sm:max-w-full"
    :class="at === null ? 'relative w-full' : 'absolute w-[360px] max-w-[calc(100vw-16px)]'"
    @keydown="escape"
    @focusout="left"
    @mousedown="pressed"
  >
    <div class="flex flex-none flex-col gap-1.5 px-2 pb-1.5 pt-2">
      <p :id="`${id}-heading`" class="sr-only">Choose a value</p>
      <input
        ref="search"
        v-model="words"
        type="search"
        role="combobox"
        aria-label="Find a value"
        placeholder="Find a value"
        autocomplete="off"
        spellcheck="false"
        :aria-expanded="lists === '' ? 'false' : 'true'"
        aria-autocomplete="list"
        :aria-controls="lists === '' ? undefined : lists"
        :aria-activedescendant="active < 0 ? undefined : optionId(active)"
        :class="SEARCH_FIELD"
        @keydown="walk"
      />
    </div>
    <p role="status" :class="none ? 'm-0 flex-none px-2.5 pb-1.5 text-[13px] leading-[18px] text-muted' : 'sr-only'">{{ none ? NOTHING_FOUND : '' }}</p>
    <!-- The groups scroll inside the list, which never grows past the window. Rows take no focus: the box keeps it. -->
    <div class="flex min-h-0 flex-col gap-1 overflow-y-auto px-1 pb-2">
      <div v-for="part in shown" :key="part.source.heading" role="group" :aria-labelledby="part.rows.length > 0 ? undefined : headingId(part.place)" class="flex min-w-0 flex-col">
        <p :id="headingId(part.place)" class="m-0 px-2 pb-1 pt-2 text-[12px] font-semibold leading-4 text-ink">{{ part.source.heading }}</p>
        <div v-if="part.rows.length > 0" :id="listId(part.place)" role="listbox" :aria-labelledby="headingId(part.place)" class="flex min-w-0 flex-col">
          <div
            v-for="one in part.rows"
            :id="optionId(one.index)"
            :key="one.row.path"
            role="option"
            :aria-selected="one.index === active ? 'true' : 'false'"
            class="flex min-h-8 min-w-0 cursor-pointer flex-wrap items-baseline gap-x-2 rounded-md px-2 py-1.5 text-[13px] leading-[18px] hover:bg-badge"
            :class="one.index === active ? 'bg-badge outline-2 -outline-offset-2 outline-ink' : ''"
            @mousedown.prevent
            @click="choose(one.row.path)"
          >
            <span class="min-w-0 font-mono text-ink [overflow-wrap:anywhere]">{{ one.row.words }}</span><span class="sr-only">, </span>
            <span class="text-muted">{{ typeName(one.row.type, one.row.list) }}</span>
          </div>
        </div>
        <div v-if="part.source.byHand !== null" class="flex min-w-0 flex-col gap-1.5 px-2 pb-1 pt-1">
          <p :class="[noteClass, 'text-muted']">{{ part.source.byHand.sentence }}</p>
          <label :for="keyId(part.place)" class="text-[13px] font-medium leading-[18px] text-ink">Key</label>
          <div class="flex min-w-0 items-center gap-2">
            <input
              :id="keyId(part.place)"
              v-model="keys[part.source.heading]"
              type="text"
              autocomplete="off"
              autocapitalize="off"
              spellcheck="false"
              :class="[controlClass, borderOf(false), 'flex-1 font-mono text-[13px]']"
              @keydown.enter="keyEnter($event, part.source)"
            />
            <button
              type="button"
              :disabled="!usable(part.source)"
              :class="[button, usable(part.source) ? 'cursor-pointer bg-surface text-ink' : 'cursor-not-allowed bg-badge text-muted']"
              @click="useKey(part.source)"
            >
              Use this key
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
