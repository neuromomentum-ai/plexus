<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { found, groups, NOTHING_FOUND, SEARCH_FIELD, TYPE_DRAG } from '../graph/palette'
import type { Registry } from '../types'
import TypeEntry from './TypeEntry.vue'

/**
 * The list of node types a node is added from, as the mockup's left column has it: a search field, then each group of
 * types under its heading, each type a button. `registry` is null while it is read: the list is then empty and says
 * nothing. Pressing a type asks the page to add a node of it (`add`).
 */
const props = defineProps<{ registry: Registry | null }>()
const emit = defineEmits<{ add: [type: string] }>()

const words = ref('')
const all = computed(() => (props.registry === null ? [] : groups(props.registry)))
const shown = computed(() => found(all.value, words.value))
/** Said in a status region that is always there, so a screen reader hears it when the search finds nothing. */
const said = computed(() => (props.registry !== null && shown.value.length === 0 ? NOTHING_FOUND : ''))

const ids = useId()

/** A type dragged out carries its name under TYPE_DRAG. */
function dragged(event: DragEvent, type: string): void {
  if (event.dataTransfer !== null) {
    event.dataTransfer.setData(TYPE_DRAG, type)
    event.dataTransfer.effectAllowed = 'copy'
  }
}
</script>

<template>
  <!-- A named region, not a list of links: it holds buttons that change the graph. -->
  <section aria-label="Node types">
    <div class="flex flex-col gap-1">
      <label :for="`${ids}-search`" class="text-[13px] font-semibold leading-[18px]">Add a node</label>
      <input
        :id="`${ids}-search`"
        v-model="words"
        type="search"
        placeholder="Search node types"
        autocomplete="off"
        spellcheck="false"
        :class="SEARCH_FIELD"
      />
    </div>
    <p role="status" :class="said === '' ? 'sr-only' : 'm-0 text-[13px] leading-[18px] text-muted'">{{ said }}</p>

    <div v-for="(group, g) in shown" :key="group.name" class="flex flex-col gap-0.5">
      <h2 class="m-0 mb-1 text-[13px] font-semibold leading-[18px] text-muted">{{ group.name }}</h2>
      <button
        v-for="(type, t) in group.types"
        :key="type.type"
        type="button"
        draggable="true"
        :aria-describedby="type.line === null ? undefined : `${ids}-line-${g}-${t}`"
        class="flex min-h-8 w-full min-w-0 cursor-pointer items-center gap-2.5 rounded-lg border-0 bg-transparent px-2 py-[7px] text-left text-ink hover:bg-badge"
        @click="emit('add', type.type)"
        @dragstart="dragged($event, type.type)"
      >
        <TypeEntry :type="type" :line-id="`${ids}-line-${g}-${t}`" />
      </button>
    </div>
  </section>
</template>
