<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { withCalls } from '../graph/calls'
import { place } from '../graph/place'
import { useResource } from '../resource'
import type { VersionDetail } from '../types'
import GraphCanvas from './GraphCanvas.vue'
import ReadingMark from './ReadingMark.vue'

const props = defineProps<{
  versionId: number
  lit: { nodes: Set<string>; edges: Set<string> } | null
  /** The nodes the page has chosen (on a run's page, the step's node), each ringed; the map itself chooses nothing. */
  chosen: readonly string[]
  /** The node at work in a run being played, or the one a run waits at (`waiting`), and the words of its chip. */
  running?: { node: string; words: string; waiting?: true } | null
  /** The connection the run took into the node at work. */
  flowing?: string | null
  /** What the run says of a node: how many times it visited it when more than once, or how far a loop came. */
  visits?: Map<string, number | string>
  /** The nodes that failed, each with the triangle above it. */
  failed?: Set<string>
  /** On a phone the box is as low as its drawing needs, in place of its one height. */
  low?: boolean
}>()
const emit = defineEmits<{
  select: [id: string]
  /**
   * The graph of that version as the API gave it, or null when it cannot be read: the page that owns the map may count
   * on it.
   */
  read: [versionId: number, graph: VersionDetail['graph'] | null]
}>()

const { data, state } = useResource<{ version: VersionDetail }>(() => `versions/${props.versionId}`)

const version = computed(() => (state.value === 'ready' ? (data.value?.version ?? null) : null))
/** The version's graph with each sub-flow node's call, which its card says. */
const graph = computed(() => (version.value === null ? null : withCalls(version.value.graph, (node) => version.value?.calls?.find((call) => call.node === node.id))))

// What is not placed is placed here and never saved: a map only reads, whoever is reading.
const positions = computed(() => (version.value === null ? {} : place(version.value.graph.nodes, version.value.graph.edges, version.value.positions)))

const drawing = ref<InstanceType<typeof GraphCanvas> | null>(null)

watch(
  [state, version],
  () => {
    if (state.value !== 'loading') {
      emit('read', props.versionId, version.value?.graph ?? null)
    }
  },
  { immediate: true },
)
</script>

<template>
  <p v-if="state === 'loading'" class="m-0 text-muted"><ReadingMark>Reading the graph…</ReadingMark></p>
  <p v-else-if="version === null" class="m-0 text-muted">The graph of this version cannot be shown.</p>
  <!-- A picture of what the page says in words: hidden from a screen reader, with no tab stop; Vue Flow draws nothing
       in a box of no height. -->
  <div
    v-else
    aria-hidden="true"
    class="relative h-[clamp(220px,30vh,380px)] w-full overflow-hidden rounded-lg border border-line bg-surface"
    :class="low ? 'max-sm:h-auto max-sm:max-h-[380px] max-sm:min-h-20' : ''"
    :style="{ aspectRatio: low ? drawing?.shape : undefined }"
  >
    <!-- Held by its edges: to WebKit a height of 100% here is the height before the least and the most are applied. -->
    <div class="absolute inset-0">
      <GraphCanvas
        ref="drawing"
        :graph="graph!"
        :positions="positions"
        mode="map"
        :movable="false"
        :connectable="false"
        :chosen="chosen"
        :lit="lit"
        :running="running"
        :flowing="flowing"
        :visits="visits"
        :failed="failed"
        :open-key="null"
        @select="(id) => emit('select', id)"
      />
    </div>
  </div>
</template>
