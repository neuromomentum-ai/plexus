<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { settingRows } from '../canvas'
import { CONNECTING } from '../graph/editWords'
import { alongRoute } from '../graph/order'
import { CODED, CODED_HELP, goToWords, noNodeWords, originLine, portRows, portTargets, READS_UNCHECKED } from '../graph/panelWords'
import { readings } from '../graph/reads'
import { compare, drawable, typeWords } from '../graph/shape'
import { basePageOf } from '../knowledge/library'
import { READ_THE_BASE, storedKnowledgeLines } from '../knowledge/words'
import { READ_THE_SKILL, storedSkillLines } from '../skills/words'
import { skillPageOf } from '../skills/write'
import type { CanvasLine } from '../trigger'
import type { GraphEdge, GraphNode, HeldBase, HeldSkill } from '../types'
import JsonBlock from './JsonBlock.vue'
import NodeId from './NodeId.vue'
import PortChoice from './PortChoice.vue'
import StartedLine from './StartedLine.vue'

/**
 * `scrolls`: the panel scrolls on its own (on a wide screen), so it is a tab stop a keyboard can scroll it by.
 * `editing`: the settings are the default slot's (a form) and not the settings as stored; the rest of the panel is the same.
 * `notice`: a line said beside the settings as stored, as why they are not a form.
 * Only when `editing`: the node's id is a field (`rename` answers the sentence when an id is refused), each port a choice
 * of where it leads, and under the heading is what the node is to the stored version (`was`, the id it has there, null
 * for an added node; `storedHas`, whether the stored version has a node of this id; `versionNumber`). `said` is what a rename said, in a status region that is always there.
 * `epoch` changes when the page gives its edits up, so the id field is made anew.
 * Whoever reads it sees what the node reads from the run (`node.reads`), under its ports: `go` chooses the node a reading names.
 * Read-only, under a stored `skills` stands what the version holds of each skill named (`heldSkills`, `versionNumber`), and
 * under a stored `knowledge` what it holds of each base of the library named (`heldKnowledge`).
 * `started`: for a schedule or webhook trigger, how the flow is started as the flow says it now (the same line as beside the
 * node's card), with the way to the flow's page; it has nothing to fill in. Null or absent for any other node.
 */
const props = defineProps<{
  graph: { nodes: GraphNode[]; edges: GraphEdge[] }
  node: GraphNode
  scrolls: boolean
  editing?: boolean
  notice?: string | null
  was?: string | null
  storedHas?: boolean
  versionNumber?: number
  said?: string
  epoch?: number
  rename?: (to: string) => string | null
  /** The skills the open version holds its own copy of: said under a stored `skills` when the panel is read-only. */
  heldSkills?: HeldSkill[]
  /** The knowledge bases the open version holds: said under a stored `knowledge` when the panel is read-only. */
  heldKnowledge?: HeldBase[]
  started?: { line: CanvasLine; to: RouteLocationRaw } | null
  startedMay?: boolean
  /** The edited graph could not be checked: the readings are as stored, or as the edited copy holds them, and may be out of date; the panel says so. */
  unchecked?: boolean
}>()
const emit = defineEmits<{ select: [id: string]; go: [id: string]; connect: [port: string, to: string]; disconnect: [port: string]; leave: [] }>()

/** The focus went to an element outside the panel, or nowhere: what was typed in it is done. */
function focusedOut(event: FocusEvent): void {
  const next = event.relatedTarget

  if (!(next instanceof Node) || !(event.currentTarget as HTMLElement).contains(next)) {
    emit('leave')
  }
}

const drawn = computed(() => drawable(props.graph))
/** The node as drawn: its ports include one an edge leaves by though its type does not list it. */
const shown = computed(() => drawn.value.nodes.find((node) => node.id === props.node.id) ?? props.node)

const kind = computed(() => [typeWords(shown.value.type), shown.value.known ? null : 'not registered here'].filter((part) => part !== null).join(', '))

/** Provider and model, those of the two that are strings, for a node that calls a model. */
const model = computed(() => {
  if (shown.value.calls_model !== true) {
    return null
  }

  const parts = [shown.value.config.provider, shown.value.config.model].filter((part): part is string => typeof part === 'string')

  return parts.length === 0 ? null : parts.join(' / ')
})

/** One line a connection, as the list of nodes says them. */
const lines = computed(() =>
  shown.value.ports.flatMap((port): { port: string; to: string | null }[] => {
    const targets = drawn.value.edges
      .filter((edge) => edge.from === shown.value.id && edge.port === port)
      .map((edge) => edge.to)
      .sort(compare)

    return targets.length === 0 ? [{ port, to: null }] : targets.map((to) => ({ port, to }))
  }),
)

/** What the node is to the stored version, said under the heading to one who may edit. */
const origin = computed(() => (props.editing === true ? originLine(props.node.id, props.was ?? null, props.versionNumber ?? 0, props.storedHas === true) : null))

/** Every node's id in the list's order (along the route), and a row for each port of the node, with where it leads. */
const order = computed(() => alongRoute(drawn.value).map((node) => node.id))
const rows = computed(() => portRows(shown.value, props.graph.edges))
/** The nodes that start the flow and take no input: a port's choice does not offer them. */
const triggers = computed(() => new Set(props.graph.nodes.filter((node) => node.trigger === true).map((node) => node.id)))

function chosen(port: string, to: string): void {
  if (to === '') {
    emit('disconnect', port)
  } else {
    emit('connect', port, to)
  }
}

/**
 * What the node reads from the run, a row each: for a reading of a node, the way to that node or that the graph has none,
 * and whether the reading is in the type's code (no setting of this node holds it).
 */
const read = computed(() => readings(props.node, new Set(props.graph.nodes.map((node) => node.id))))

const settings = computed(() => settingRows(shown.value.config))

/** Of the skills the node's stored `skills` names, those the version holds, with what is said of each. */
const storedSkills = computed(() => storedSkillLines(shown.value.config.skills, props.heldSkills, props.versionNumber ?? 0))
/** The same of the knowledge bases: the copies of the library's the version holds, and how they stand to it. */
const storedKnowledge = computed(() => storedKnowledgeLines(shown.value.config.knowledge, props.heldKnowledge, props.versionNumber ?? 0))

/** What stands under a stored list of names, by the setting's key: its label, what is said of each name, and where a name is read. */
const storedUnder = (key: string) =>
  key === 'skills'
    ? { label: 'The skills this version holds', rows: storedSkills.value, read: READ_THE_SKILL, page: skillPageOf }
    : key === 'knowledge'
      ? { label: 'The knowledge this version holds', rows: storedKnowledge.value, read: READ_THE_BASE, page: basePageOf }
      : null

const heading = ref<HTMLElement | null>(null)
const identity = ref<InstanceType<typeof NodeId> | null>(null)
/** Ids of this panel's own: the heading names the panel, a setting's key its long text. */
const ids = useId()

defineExpose({ focus: () => heading.value?.focus(), focusId: () => identity.value?.focus() })

const label = 'm-0 text-[13px] font-semibold leading-[18px] text-muted'
</script>

<template>
  <aside :aria-labelledby="`${ids}-heading`" :tabindex="scrolls ? 0 : undefined" @focusout="focusedOut" @close.capture="emit('leave')" class="relative flex min-w-0 flex-col border-0 border-t border-solid border-line bg-surface lg:border-t-0 lg:border-l">
    <div class="flex flex-wrap items-baseline gap-x-2.5 gap-y-1 border-b border-line px-4 py-3.5">
      <h2 :id="`${ids}-heading`" ref="heading" tabindex="-1" class="m-0 break-all font-mono text-[15px] font-medium leading-[22px]">{{ shown.id }}</h2>
      <span class="ml-auto text-muted">{{ kind }}</span>
    </div>

    <div class="flex flex-col gap-4 px-4 pb-4 pt-3.5">
      <template v-if="editing && rename">
        <p v-if="origin !== null" class="m-0 min-w-0 text-[13px] leading-[18px] text-muted [overflow-wrap:anywhere]">{{ origin }}</p>
        <NodeId :key="`${node.id}-${epoch ?? 0}`" ref="identity" :id="node.id" :rename="rename" />
        <!-- Always there, so a screen reader hears its words when they come; out of the way while it has none. -->
        <p role="status" :class="said ? 'm-0 min-w-0 text-[13px] leading-[18px] text-muted [overflow-wrap:anywhere]' : 'sr-only'">{{ said }}</p>
      </template>

      <div v-if="started" role="group" :aria-labelledby="`${ids}-started`" class="flex flex-col gap-1">
        <h3 :id="`${ids}-started`" :class="label">How the flow is started</h3>
        <StartedLine :line="started.line" :to="started.to" :may="startedMay" />
      </div>

      <div v-if="model !== null" class="flex flex-col gap-1">
        <h3 :class="label">Model</h3>
        <p class="m-0 break-words font-mono text-[13px]">{{ model }}</p>
      </div>

      <div v-if="editing ? rows.length > 0 : lines.length > 0" class="flex flex-col gap-1">
        <h3 :class="label">Ports</h3>
        <ul v-if="editing" role="list" class="m-0 flex list-none flex-col gap-2.5 p-0">
          <li v-for="(row, i) in rows" :key="row.port" class="min-w-0">
            <PortChoice :port="row.port" :value="row.to" :targets="portTargets(order, row.to, triggers)" :described-by="`${ids}-choosing`" :name-id="`${ids}-port-${i}`" @change="chosen(row.port, $event)" />
            <button
              v-if="row.to !== '' && order.includes(row.to)"
              type="button"
              :aria-describedby="`${ids}-port-${i}`"
              class="mt-1 min-h-6 max-w-full py-0.5 cursor-pointer rounded-md border border-solid border-line-strong bg-surface px-2 text-left text-[12px] font-medium leading-4 text-ink [overflow-wrap:anywhere]"
              @click="emit('go', row.to)"
            >
              {{ goToWords(row.to) }}
            </button>
          </li>
        </ul>
        <ul v-else role="list" class="m-0 flex list-none flex-col gap-0.5 p-0 text-[13px]">
          <li v-for="(line, i) in lines" :key="i">
            <span class="break-all font-mono">{{ line.port }}</span>
            <template v-if="line.to !== null">
              leads to
              <button
                type="button"
                class="cursor-pointer break-all rounded border-0 bg-transparent p-0 font-mono text-ink underline underline-offset-2 hover:text-accent"
                @click="line.to !== null && emit('select', line.to)"
              >
                {{ line.to }}
              </button>
            </template>
            <template v-else> leads nowhere</template>
          </li>
        </ul>
        <!-- It describes each choice above it, which is drawn only with it (`editing`). -->
        <p v-if="editing" :id="`${ids}-choosing`" class="m-0 min-w-0 text-[13px] leading-[18px] text-muted [overflow-wrap:anywhere]">{{ CONNECTING.choosing }}</p>
      </div>

      <div v-if="read.length > 0" role="group" :aria-labelledby="`${ids}-reads`" class="flex flex-col gap-1">
        <h3 :id="`${ids}-reads`" :class="label">Reads from the run</h3>
        <ul role="list" class="m-0 flex list-none flex-col gap-1.5 p-0 text-[13px]">
          <li v-for="(row, i) in read" :key="row.path" class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
            <!-- A space between the parts, which the row's layout does not draw, so the row reads as words when read as one text. -->
            <span :id="`${ids}-read-${i}`" class="min-w-0 break-all font-mono">{{ row.path }}</span>
            <template v-if="row.coded">{{ ' ' }}<span class="text-muted">{{ CODED }}</span></template>
            <template v-if="row.node !== null && !row.held">{{ ' ' }}<span class="text-fail-ink [overflow-wrap:anywhere]">{{ noNodeWords(row.node) }}</span></template>
            <template v-else-if="row.node !== null && row.node !== node.id">
              {{ ' ' }}
              <!-- Two readings may name one node: each button is described by the path of its own row. -->
              <button
                type="button"
                :aria-describedby="`${ids}-read-${i}`"
                class="min-h-6 max-w-full cursor-pointer rounded-md border border-solid border-line-strong bg-surface px-2 py-0.5 text-left text-[12px] font-medium leading-4 text-ink [overflow-wrap:anywhere]"
                @click="emit('go', row.node)"
              >
                {{ goToWords(row.node) }}
              </button>
            </template>
          </li>
        </ul>
        <p v-if="read.some((row) => row.coded)" class="m-0 text-[13px] leading-[18px] text-muted">{{ CODED_HELP }}</p>
        <p v-if="unchecked" class="m-0 text-[13px] leading-[18px] text-muted">{{ READS_UNCHECKED }}</p>
      </div>

      <slot v-if="editing" />

      <div v-else class="flex flex-col gap-1">
        <h3 :class="label">Settings, as stored</h3>
        <p v-if="notice" role="status" class="m-0 text-[13px] leading-[18px] text-muted">{{ notice }}</p>
        <p v-if="settings.length === 0" class="m-0 text-muted">No settings.</p>
        <dl v-else class="m-0 flex flex-col gap-2.5">
          <div v-for="(setting, i) in settings" :key="setting.key" class="flex min-w-0 flex-col gap-1">
            <dt :id="`${ids}-key-${i}`" class="break-all font-mono text-[13px] font-medium">{{ setting.key }}</dt>
            <dd v-if="setting.as === 'text'" class="m-0 whitespace-pre-wrap break-words">{{ setting.text }}</dd>
            <dd v-else-if="setting.as === 'empty'" class="m-0 font-mono text-[13px]">{{ setting.text }}</dd>
            <dd v-else-if="setting.as === 'long'" class="m-0">
              <!-- Text, never markup: a stored instruction is shown as it is, its line breaks kept. It scrolls, so a keyboard reaches it. -->
              <div
                role="group"
                :aria-labelledby="`${ids}-key-${i}`"
                tabindex="0"
                class="max-h-64 overflow-y-auto whitespace-pre-wrap break-words rounded-lg border border-line bg-ground px-3 py-2.5 text-[13px] leading-5"
              >{{ setting.text }}</div>
            </dd>
            <dd v-else class="m-0 flex min-w-0 flex-col gap-2">
              <JsonBlock :key="`${shown.id}\u0000${setting.key}`" :value="setting.value" />
              <!-- Under an agent's skills and knowledge, of each the version holds: what its copy holds, and how it stands to the library. -->
              <ul
                v-if="storedUnder(setting.key) !== null && storedUnder(setting.key)!.rows.length > 0"
                role="list"
                :aria-label="storedUnder(setting.key)!.label"
                class="m-0 flex list-none flex-col gap-2 p-0"
              >
                <li v-for="held in storedUnder(setting.key)!.rows" :key="held.name" class="flex min-w-0 flex-col gap-0.5">
                  <span class="min-w-0 [overflow-wrap:anywhere]">
                    <span class="font-mono text-[13px]">{{ held.name }}</span>
                    <template v-if="held.aside !== null">{{ ' ' }}<span class="text-muted">{{ held.aside }}</span></template>
                  </span>
                  <p
                    v-for="(line, l) in held.lines"
                    :key="l"
                    class="m-0 flex min-w-0 items-start gap-1.5 text-[13px] leading-[18px]"
                    :class="line.warn ? 'text-warn-ink' : 'text-muted'"
                  >
                    <svg v-if="line.warn" aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
                    <span class="min-w-0 [overflow-wrap:anywhere]">
                      <template v-for="(part, p) in line.parts" :key="p"
                        ><span v-if="part.code" class="font-mono text-[12px] text-ink">{{ part.text }}</span
                        ><template v-else>{{ part.text }}</template></template
                      >
                      <template v-if="line.link && storedUnder(setting.key)!.page(held.name) !== null">
                        {{ ' ' }}<RouterLink :to="storedUnder(setting.key)!.page(held.name)!" class="font-medium text-warn-ink underline">{{ storedUnder(setting.key)!.read }}</RouterLink>
                      </template>
                    </span>
                  </p>
                </li>
              </ul>
            </dd>
          </div>
        </dl>
      </div>
    </div>
  </aside>
</template>
