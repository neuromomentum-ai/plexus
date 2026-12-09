<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import type { KeyWords } from '../graph/editWords'
import { canvasMenu, menuName, type CanvasAction, type CloseHow, type Reader } from '../graph/menus'
import { found, groups, NOTHING_FOUND, SEARCH_FIELD } from '../graph/palette'
import type { Registry } from '../types'
import ContextMenu from './ContextMenu.vue'
import TypeEntry from './TypeEntry.vue'

/**
 * The canvas's menu (6.5, E2), at `at` in the window: for one who may edit, the search "Add a node here" before the menu,
 * a `combobox` controlling a `listbox` of the types it finds (kept apart from the `menu`, which may not hold a field);
 * then the menu Canvas, with Paste for one who may edit, Fit to view, and Tidy up for one who may arrange. The focus starts
 * in the field, else on Fit to view. In the field the arrows walk the types by `aria-activedescendant`, wrapping, Enter adds the active one, and Tab
 * reaches the menu (ContextMenu.vue); a click on a type adds it too. `registry` is null while it is read: no type is
 * found, and nothing is said.
 */
const props = defineProps<{
  at: { x: number; y: number }
  reader: Reader
  mayArrange: boolean
  registry: Registry | null
  /** Paste, first in the menu for one who may edit: what it would paste, or `Paste` with why it cannot (canvasMenu); null for none. */
  paste: { words: string; reason: string | null } | null
  keys: KeyWords
}>()
const emit = defineEmits<{ add: [type: string]; choose: [action: CanvasAction]; close: [how: CloseHow] }>()

const ids = useId()
const items = computed(() => canvasMenu(props.reader, props.mayArrange, props.paste, props.keys))

const words = ref('')
/** The types found, in the palette's order, one list across its groups. */
const types = computed(() => (props.registry === null ? [] : found(groups(props.registry), words.value).flatMap((group) => group.types)))
/** The index of the type shown as active: the first, whenever the search changes. */
const active = ref(0)
watch(types, () => {
  active.value = 0
})
const activeType = computed(() => types.value[active.value] ?? null)
/**
 * Whether the field has the focus: only then is the active type ringed, as Enter adds it. With the focus on an item, that item
 * alone is ringed. A type under the pointer is only tinted, so the eye never takes it for the one Enter reaches.
 */
const searching = ref(false)
/** Said in a status region that is always there, so a screen reader hears it when the search finds nothing (as NodePalette.vue). */
const said = computed(() => (props.registry !== null && types.value.length === 0 ? NOTHING_FOUND : ''))

const optionId = (index: number) => `${ids}-type-${index}`
const list = ref<HTMLElement | null>(null)

/** The arrows walk the types, wrapping, and the active one is scrolled into the list's view; Enter adds it. */
function walk(event: KeyboardEvent): void {
  if (event.isComposing) {
    return
  }

  const count = types.value.length

  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()

    if (count > 0) {
      active.value = (active.value + (event.key === 'ArrowDown' ? 1 : count - 1)) % count
      void nextTick(() => list.value?.querySelector(`#${CSS.escape(optionId(active.value))}`)?.scrollIntoView({ block: 'nearest' }))
    }

    return
  }

  if (event.key === 'Enter') {
    event.preventDefault()

    if (activeType.value !== null) {
      emit('add', activeType.value.type)
    }
  }
}
</script>

<template>
  <ContextMenu :name="menuName('canvas')" :items="items" :at="at" @choose="emit('choose', $event as CanvasAction)" @close="emit('close', $event)">
    <template v-if="reader === 'edit'" #before>
      <div class="flex flex-none flex-col gap-1.5 px-2 pb-1.5 pt-2">
        <label :for="`${ids}-search`" class="text-[13px] font-semibold leading-[18px]">Add a node here</label>
        <input
          :id="`${ids}-search`"
          v-model="words"
          type="search"
          role="combobox"
          placeholder="Search node types"
          autocomplete="off"
          spellcheck="false"
          aria-expanded="true"
          aria-autocomplete="list"
          :aria-controls="`${ids}-types`"
          :aria-activedescendant="activeType === null ? undefined : optionId(active)"
          :class="SEARCH_FIELD"
          @keydown="walk"
          @focus="searching = true"
          @blur="searching = false"
        />
      </div>
      <p role="status" :class="said === '' ? 'sr-only' : 'm-0 flex-none px-2.5 pb-1.5 text-[13px] leading-[18px] text-muted'">{{ said }}</p>
      <!-- Eight types are drawn at most (8 x 50 px), then the list scrolls; in a short window it gives way first (a scroller in a
           flex column may shrink to nothing), so the field and the menu's items stay in it. Its options take no focus: the field
           keeps it. -->
      <div :id="`${ids}-types`" ref="list" role="listbox" aria-label="Node types found" class="flex max-h-[400px] flex-col overflow-y-auto">
        <div
          v-for="(type, index) in types"
          :id="optionId(index)"
          :key="type.type"
          role="option"
          :aria-selected="index === active ? 'true' : 'false'"
          :aria-describedby="type.line === null ? undefined : `${optionId(index)}-line`"
          class="flex min-h-[50px] flex-none cursor-pointer items-center gap-2.5 rounded-md px-2.5 py-1.5 hover:bg-badge"
          :class="index === active && searching ? 'outline-2 -outline-offset-2 outline-ink' : ''"
          @mousedown.prevent
          @click="emit('add', type.type)"
        >
          <TypeEntry :type="type" :line-id="`${optionId(index)}-line`" />
        </div>
      </div>
      <div role="separator" class="mx-1.5 my-1 h-px flex-none bg-line" />
    </template>
  </ContextMenu>
</template>
