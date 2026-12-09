<script setup lang="ts">
import { computed, ref } from 'vue'
import { count } from '../format'
import { alongRoute } from '../graph/order'
import { compare, drawable, modelOf, typeWords } from '../graph/shape'
import type { RouteLocationRaw } from 'vue-router'
import type { CanvasLine } from '../trigger'
import type { GraphEdge, GraphNode } from '../types'
import StartedLine from './StartedLine.vue'

/**
 * `started`: how the flow is started, by node id, said under the entry of each node it names, with the way `to` to the flow's page.
 * `menus`: each row has a ⋯ that asks for its node's menu (`menu`, with the button, to which the focus is given back); `expanded`
 * is the id of the node whose menu is open, which that ⋯ says.
 * `chosen`: the nodes chosen (the page's one choice), each row of them marked.
 */
const props = defineProps<{
  graph: { nodes: GraphNode[]; edges: GraphEdge[] }
  chosen: readonly string[]
  started?: Map<string, CanvasLine>
  startedTo?: RouteLocationRaw
  startedMay?: boolean
  menus?: boolean
  expanded?: string | null
}>()
/** `select`: a node chosen; `add` (a row's Shift-, Ctrl- or Meta-click) adds it to the choice or takes it out, else it is chosen alone. */
const emit = defineEmits<{ select: [id: string, add: boolean]; menu: [id: string, opener: HTMLElement] }>()

/** The drawing in words: the same nodes, ports and connections, for a reader who cannot use the drawing. */
const drawn = computed(() => drawable(props.graph))

/** Along the route: the trigger first, then each node as the connections reach it; what none reaches last. */
const ordered = computed(() => alongRoute(drawn.value))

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
            {{ typeWords(node.type) }}<template v-if="!node.known">, not registered here</template><template v-if="node.calls_model === true">, calls a model<template v-if="modelOf(node) !== null">, {{ modelOf(node) }}</template></template>
          </span>
          <span v-if="(node.problems ?? []).length > 0" class="font-medium text-fail-ink">
            <svg aria-hidden="true" width="12" height="12" viewBox="0 0 14 14" class="mr-1 inline-block align-[-1px] fill-none stroke-fail-ink stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
              <path d="M7 1.5L13 12.5H1Z" />
              <path d="M7 5.5v3.2M7 10.6v.1" />
            </svg>{{ count((node.problems ?? []).length, 'problem', 'problems') }}
          </span>
        </button>
        <button
          v-if="menus"
          type="button"
          :aria-label="`Actions for ${node.id}`"
          aria-haspopup="menu"
          :aria-expanded="expanded === node.id ? 'true' : 'false'"
          class="flex h-11 w-11 flex-none cursor-pointer items-center justify-center rounded-lg border-0 bg-transparent text-ink hover:bg-badge"
          @click="emit('menu', node.id, $event.currentTarget as HTMLElement)"
        >
          <span aria-hidden="true" class="text-lg leading-none">⋯</span>
        </button>
      </div>
      <div v-if="started?.has(node.id) && startedTo !== undefined" class="pl-[18px]">
        <StartedLine :line="started.get(node.id)!" :to="startedTo" :may="startedMay" />
      </div>
      <ul v-if="(lines.get(node.id) ?? []).length > 0" role="list" class="m-0 flex list-none flex-col gap-0.5 py-0 pl-[18px] pr-0 text-[13px]">
        <li v-for="(line, i) in lines.get(node.id)" :key="i">
          <span class="break-all font-mono">{{ line.port }}</span>
          <template v-if="line.to !== null">
            leads to
            <button
              type="button"
              class="cursor-pointer break-all rounded border-0 bg-transparent p-0 font-mono text-ink underline underline-offset-2 hover:text-accent"
              @click="line.to !== null && emit('select', line.to, false)"
            >
              {{ line.to }}
            </button>
          </template>
          <template v-else> leads nowhere</template>
        </li>
      </ul>
    </li>
  </ol>
</template>
