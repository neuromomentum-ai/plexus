<script setup lang="ts">
import { computed, ref } from 'vue'
import { count } from '../format'
import { wordsOf } from '../lineParts'
import { callLine, type CallLine } from '../graph/calls'
import { MARK_CLASS, markOf, rowWords, type RunMarks } from '../graph/marks'
import { alongRoute } from '../graph/order'
import { modelOf } from '../graph/said'
import { drawable, typeWords } from '../graph/shape'
import type { RouteLocationRaw } from 'vue-router'
import type { CanvasLine } from '../trigger'
import type { GraphEdge, GraphNode } from '../types'
import PortLeads from './PortLeads.vue'
import RowMenuButton from './RowMenuButton.vue'
import StartedLine from './StartedLine.vue'
import { compare, sentence } from '../plain'
import TriangleMark from './TriangleMark.vue'

/**
 * `started`: how the flow is started, by node id, said under the entry of each node it names. `menus`: each row has a ⋯
 * that asks for its node's menu; `expanded` is the id of the node whose menu is open. `chosen`: the rows to mark.
 */
const props = defineProps<{
  graph: { nodes: GraphNode[]; edges: GraphEdge[] }
  chosen: readonly string[]
  started?: Map<string, CanvasLine>
  startedTo?: RouteLocationRaw
  startedMay?: boolean
  menus?: boolean
  expanded?: string | null
  /** The run shown on the drawing's place: each row says its word. */
  marks?: RunMarks
}>()
/** `select`: a node chosen; `add` (a row's Shift-, Ctrl- or Meta-click) adds it to the choice or takes it out, else it is chosen alone. */
const emit = defineEmits<{ select: [id: string, add: boolean]; menu: [id: string, opener: HTMLElement] }>()

/** The drawing in words: the same nodes, ports and connections, for a reader who cannot use the drawing. */
const drawn = computed(() => drawable(props.graph))

/** Along the route: the trigger first, then each node as the connections reach it; what none reaches last. */
const ordered = computed(() => alongRoute(drawn.value))

/** What a row says of the flow its node calls; null with no flow set, and for a node that calls none. */
const calledBy = (node: GraphNode): CallLine | null => (node.known && sentence(node.config.flow) !== null ? callLine(node) : null)

/** A row's word of the run shown, with its colours: filled at work and waiting, outlined else. */
function runWord(id: string): { words: string; look: string[] } | null {
  const mark = props.marks === undefined ? null : markOf(id, props.marks)
  const words = mark === null ? null : rowWords(mark)

  if (mark === null || words === null) {
    return null
  }

  if (mark.waits) {
    return { words, look: ['border-warn-ink', MARK_CLASS.waitChip] }
  }

  if (mark.atWork) {
    return { words, look: [MARK_CLASS.played, MARK_CLASS.chip] }
  }

  return { words, look: mark.failed ? ['border-fail-ink text-fail-ink'] : [mark.earlier ? MARK_CLASS.earlier : MARK_CLASS.played, 'text-accent'] }
}

const said = computed(() => new Map(ordered.value.map((node) => [node.id, runWord(node.id)])))

const list = ref<HTMLElement | null>(null)

/** The nodes' ids as the rows stand. */
const order = (): string[] => ordered.value.map((node) => node.id)

/** The focus on a node's row, or on the list itself with no such row: the rows lie in the graph's column, where the keys act. */
function focusRow(id: string | null): void {
  const row = id === null ? null : [...(list.value?.querySelectorAll<HTMLElement>('[data-row]') ?? [])].find((button) => button.dataset.row === id)

  ;(row ?? list.value)?.focus()
}

defineExpose({ order, focusRow })

/** One line a connection, so a port with two reads as two lines; a port with none, one line that says so. */
const lines = computed(() => {
  const found = new Map<string, { port: string; to: string | null }[]>()

  for (const node of drawn.value.nodes) {
    found.set(
      node.id,
      node.ports.flatMap((port): { port: string; to: string | null }[] => {
        const targets = drawn.value.edges
          .filter((edge) => edge.from === node.id && edge.port === port)
          .map((edge) => edge.to)
          .sort(compare)

        return targets.length === 0 ? [{ port, to: null }] : targets.map((to) => ({ port, to }))
      }),
    )
  }

  return found
})
</script>

<template>
  <!-- role="list": Safari drops a list's meaning when its markers are styled away. -->
  <ol ref="list" role="list" tabindex="-1" class="m-0 flex list-none flex-col gap-2 p-0 focus:outline-none">
    <li v-for="node in ordered" :key="node.id" class="flex flex-col gap-1.5 rounded-lg border border-line bg-surface px-3 py-2.5">
      <!-- The row's button and, at the right of the same line, its ⋯. The ⋯ is 44 px square, taller than the line: the negative
           margins let it reach into the row's padding (up, down and right), so the row keeps its height and the line its place. -->
      <div class="flex items-start justify-between gap-2" :class="menus ? '-my-1.5 -mr-2' : ''">
        <!-- A chosen row's button is pressed: several may be, as a toggle button's state says, where `aria-current` names one
             element of a set (ARIA 1.2) and a button may not carry `aria-selected`. -->
        <button
          type="button"
          :data-row="node.id"
          :aria-pressed="chosen.includes(node.id) ? 'true' : 'false'"
          class="flex cursor-pointer flex-wrap items-baseline gap-x-2 self-start rounded-md border-0 bg-transparent px-1.5 py-0.5 text-left text-ink"
          :class="chosen.includes(node.id) ? 'bg-selected shadow-[inset_0_0_0_2px_var(--color-accent)]' : ''"
          @click="emit('select', node.id, $event.shiftKey || $event.ctrlKey || $event.metaKey)"
        >
          <span class="break-all font-mono text-[13px] font-medium">{{ node.id }}</span>
          <span class="text-muted">
            {{ typeWords(node.type) }}<template v-if="calledBy(node) !== null">, calls <span v-for="(part, p) in calledBy(node)!.parts" :key="p" :class="p > 0 ? 'text-warn-ink' : undefined">{{ wordsOf([part]) }}</span></template><template v-if="!node.known">, not registered here</template><template v-if="node.calls_model === true">, calls a model<template v-if="modelOf(node) !== null">, {{ modelOf(node) }}</template></template>
          </span>
          <span v-if="said.get(node.id)" data-run-word class="rounded-full border border-solid px-2 text-xs leading-[18px]" :class="said.get(node.id)!.look">{{ said.get(node.id)!.words }}</span>
          <span v-if="(node.problems ?? []).length > 0" class="font-medium text-fail-ink">
            <TriangleMark :size="12" :drawing="14" split class="mr-1 inline-block align-[-1px] fill-none stroke-fail-ink stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]" />{{ count((node.problems ?? []).length, 'problem') }}
          </span>
        </button>
        <RowMenuButton v-if="menus" :name="`Actions for ${node.id}`" :open="expanded === node.id" roomy @press="emit('menu', node.id, $event)" />
      </div>
      <div v-if="started?.has(node.id) && startedTo !== undefined" class="pl-[18px]">
        <StartedLine :line="started.get(node.id)!" :to="startedTo" :may="startedMay" />
      </div>
      <ul v-if="(lines.get(node.id) ?? []).length > 0" role="list" class="m-0 flex list-none flex-col gap-0.5 py-0 pl-[18px] pr-0 text-[13px]">
        <PortLeads v-for="(line, i) in lines.get(node.id)" :key="i" :port="line.port" :to="line.to" @select="emit('select', $event, false)" />
      </ul>
    </li>
  </ol>
</template>
