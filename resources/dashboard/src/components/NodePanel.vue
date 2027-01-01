<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { inModelCard, modelCard, settingRows, type SettingRow } from '../canvas'
import { PORTS_OF_A_CALL_PARTS, SUBFLOW } from '../graph/calls'
import { CONNECTING } from '../graph/editWords'
import { CONNECTIONS_GROUP, failureHead, foldOf, groupHead, showTroubled, useOpenGroups, type PanelFrame } from '../graph/openGroups'
import { idsAlongRoute } from '../graph/order'
import { CODED, CODED_HELP, goToWords, noNodeWords, originLine, portRows, portTargets, READS_UNCHECKED } from '../graph/panelWords'
import { readings } from '../graph/reads'
import { connectionsLine, leftEmptyLine, SHARED_GROUPS } from '../graph/said'
import { drawable, nodeIds, typeWords } from '../graph/shape'
import { showControl } from '../navigation'
import { useReturns } from '../returns'
import { failureFieldsOf, sectionsOf } from '../registry'
import { GIVEN, givenLines, useKeptOf } from '../startFields'
import type { CanvasLine } from '../trigger'
import type { Field, GraphEdge, GraphNode, HeldBase, HeldSkill, NodeCall, Registry } from '../types'
import { notTakenWords, useCalledForm } from './fields/calledForm'
import { placeOfProblem } from './fields/drawn'
import { portProblems } from './fields/faults'
import { ariaDescribedBy } from './fields/ids'
import { takenLines, takenOf } from './fields/inputFields'
import { chosenFlow, startSource } from './fields/registered'
import { arranged } from './fields/sections'
import { FAILURE_LABEL, formKeys, guardOf, optionKeys, othersLabel } from './fields/values'
import CalledVersion from './CalledVersion.vue'
import FieldFaults from './FieldFaults.vue'
import LineParts from './LineParts.vue'
import NodeId from './NodeId.vue'
import PanelGroup from './PanelGroup.vue'
import PanelPart from './PanelPart.vue'
import PortChoice from './PortChoice.vue'
import PortLeads from './PortLeads.vue'
import StartedLine from './StartedLine.vue'
import StoredSetting from './StoredSetting.vue'
import TakenFields from './TakenFields.vue'
import { compare, isObject } from '../plain'
import {
  subheadClass,
  wrapClass,
  sidePanelClass,
  sidePanelHeadClass,
  sidePanelPartsClass,
  sidePanelBandClass,
  plainListOf,
  pairLineClass,
} from '../style'
import { afterPartsClass, fieldHelpClass, groupHeadingClass, openPartClass, typeSentenceClass } from './fields/style'

/**
 * `scrolls`: the panel scrolls on its own (a tab stop). `editing`: the settings are the default slot's form, the slot
 * `foot` stands last, the id is a field (`rename` answers when refused) and each port a choice; `was`, `storedHas`,
 * `versionNumber` say what the node is to the stored version, `epoch` changes when edits are given up.
 */
const props = defineProps<{
  graph: { nodes: GraphNode[]; edges: GraphEdge[] }
  node: GraphNode
  scrolls: boolean
  editing?: boolean
  /** What a step of the type does, in its own sentence; null for a type that says none. */
  says?: string | null
  notice?: string | null
  /** The reader may edit the version once its form is read: while it is not, the panel does not say it is only read. */
  editable?: boolean
  was?: string | null
  storedHas?: boolean
  versionNumber?: number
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
  /** The node type's form, by which a stored text with values is drawn with its pieces; none before the registry is read. */
  form?: Field[]
  /** The flow's slug, by which an event trigger's kept fields are read, and a flow trigger that names the flow itself is known. */
  slug?: string
  /** The registry the form was read from, for what a stored setting's pieces name. */
  registry?: Registry | null
  /** A sub-flow node's call and whether it is the check's, said here when the panel is read-only; the form says it while editing. */
  call?: NodeCall
  callChecked?: boolean
}>()
const emit = defineEmits<{ select: [id: string]; connect: [port: string, to: string]; disconnect: [port: string]; leave: [] }>()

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

/** One line a connection, as the list of nodes says them. */
const lines = computed(() =>
  shown.value.ports.filter((port) => port !== '').flatMap((port): { port: string; to: string | null }[] => {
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
const order = computed(() => idsAlongRoute(drawn.value))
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
const read = computed(() => readings(props.node, nodeIds(props.graph.nodes)))

/** The fields a trigger's stored input names, drawn as lines in the place of its JSON; null where it is shown as stored. */
const taken = computed(() => takenOf(shown.value.type, shown.value.config))
/** The fields of what a failed step of the type does. */
const failing = computed(() => failureFieldsOf(props.registry ?? null, shown.value.type))
const settings = computed(() => {
  const { config, type } = shown.value
  const rows = settingRows(config, props.form ?? [], props.registry ?? null, type, failing.value)

  return rows.filter((setting) => taken.value === null || setting.key !== 'input')
})
/** The model's keys as one card, drawn where the first of them stands; null with no model's block. */
const card = computed(() => modelCard(settings.value, props.form ?? []))
const cardRow = computed(() =>
  card.value === null ? undefined : settings.value.find((setting) => inModelCard(setting.key)),
)

/** The flow a stored trigger ticks the fields of, and what that flow returns; none while editing, whose form reads its own. */
const flow = computed(() => (props.editing === true ? null : chosenFlow(shown.value, props.form ?? [])))
const { read: returned, again: readReturnsAgain } = useReturns(() => flow.value, () => props.slug, () => props.versionNumber)

/** A stored record's, event's, flow's or mail's trigger, read as the editor's form reads it; null for another node, or editing. */
const source = computed(() => (props.editing === true ? null : startSource(shown.value, props.form ?? [], props.registry ?? null, returned.value)))

/** What the flow's newest kept start of the event names, where its registration names none; null while read. */
const kept = useKeptOf(() => props.slug, () => source.value)

const given = computed(() => (source.value === null ? null : givenLines(source.value, kept.value)))
/** A stored sub-flow's input where it is a map that holds an entry; any other is shown as stored. */
const givenInput = computed(() => {
  const input = shown.value.config.input

  return shown.value.type === SUBFLOW && isObject(input) && Object.keys(input).length > 0 ? input : null
})
/** What the called version takes, by which a stored sub-flow's input is read; the form asks for it while editing. */
const called = useCalledForm(() => (props.editing === true || givenInput.value === null ? undefined : props.call))
/** Null while nothing names the fields, as while those of an event are read. */
const calledFields = computed(() => called.value?.fields ?? null)
const refusal = computed(() => notTakenWords(called.value))

const heading = ref<HTMLElement | null>(null)
const identity = ref<InstanceType<typeof NodeId> | null>(null)
/** Ids of this panel's own: the heading names the panel, a setting's key its long text. */
const ids = useId()

const openGroups = useOpenGroups()
/** The last group: open at first only where the type's form shows nothing over it. */
const connections = computed(() => foldOf(openGroups, props.node.type, CONNECTIONS_GROUP, props.form?.length === 0))
/** Of the step's problems, those about a port, said in the last group. */
const ofPorts = computed(() => portProblems(props.node.problems ?? []))
showTroubled(
  openGroups,
  () => new Map([[CONNECTIONS_GROUP, ofPorts.value]]),
  () => `${props.epoch ?? 0} ${props.node.id}`,
)

interface StoredPart {
  frame: PanelFrame
  /** What stands over the rows where no group's head does. */
  heading?: string
  rows: SettingRow[]
  /** The line of the fields a group holds nothing for. */
  empty?: string | null
}

/**
 * The stored settings as the form lays them: those of no group and a guard's options, each group, the
 * keys no field draws, then failing.
 */
const parts = computed((): StoredPart[] => {
  const { type, config } = shown.value
  const form = props.form ?? []
  const { open, groups } = arranged(form, sectionsOf(props.registry ?? null, type))
  // The model's card stands with the model, also what it draws of settings that no field does.
  const fieldOf = ({ key }: SettingRow): string => (card.value !== null && inModelCard(key) ? 'model' : key)
  const rowsOf = (fields: Field[]) => settings.value.filter((row) => fields.some((field) => field.key === fieldOf(row)))
  const drawn = new Set([...formKeys(form), FAILURE_LABEL])
  const options = new Set(optionKeys(config, form, props.registry ?? null, type))
  const beside = settings.value.filter((row) => !drawn.has(fieldOf(row)))
  const others = beside.filter((row) => !options.has(row.key))
  const rest = { class: `flex min-w-0 flex-col ${afterPartsClass(groups.length > 0)}` }

  return [
    { frame: { class: openPartClass }, rows: [...rowsOf(open), ...beside.filter((row) => options.has(row.key))] },
    ...groups.map(({ section, fields }, at) => ({
      frame: { id: `${ids}-group-${at}`, ...groupHead(openGroups, shown.value, section, fields, at === 0) },
      rows: rowsOf(fields),
      empty: leftEmptyLine(config, fields),
    })),
    ...(others.length > 0 ? [{ frame: rest, heading: othersLabel(form), rows: others }] : []),
    ...(failing.value.length > 0 ? [{
      frame: { id: `${ids}-failure`, ...failureHead(openGroups, shown.value, failing.value) },
      rows: settings.value.filter((row) => row.key === FAILURE_LABEL),
      empty: leftEmptyLine(config, failing.value),
    }] : []),
  ]
})

/** Nothing is stored, and no group stands there to say what was left empty. */
const bare = computed(
  () => settings.value.length === 0 && taken.value === null && !parts.value.some(({ frame }) => 'title' in frame),
)
/** Whether the head over a setting says its key already. */
const titled = ({ frame }: StoredPart, key: string): boolean => 'title' in frame && frame.title === key
/** An editor's last group holds the id; a reader's holds the ports and the readings, where the step has any. */
const connected = computed(
  () => props.editing === true || lines.value.length + read.value.length + ofPorts.value.length > 0,
)

/** The panel, which scrolls on its own on a wide screen. */
const box = ref<HTMLElement | null>(null)

// Another step's panel starts at its top. A step renamed is the same one: its old id is gone and its new one is new.
watch(
  [() => props.node.id, () => props.graph] as const,
  ([id, graph], [last, before]) => {
    if (id !== last && box.value !== null && (nodeIds(graph.nodes).has(last) || nodeIds(before.nodes).has(id))) {
      box.value.scrollTop = 0
    }
  },
  { flush: 'post' },
)

/** Opens the group of the id, and puts the focus on it once it is seen. */
async function focusId(): Promise<void> {
  openGroups.show(CONNECTIONS_GROUP)
  await nextTick()
  identity.value?.focus()
}

/** Leads to what a problem of the step is about; the focus stays on the heading where nothing of the panel is. */
function reveal(sentence: string): void {
  heading.value?.focus()
  openGroups.seek(sentence)
}

/** The form takes the sentence of a field; of the others, one about a port leads to the first port. */
watch(openGroups.sought, async (sentence) => {
  const { type, config } = props.node
  const fields = props.editing === true ? [...(props.form ?? []), ...failing.value] : []
  const guard = props.editing === true ? guardOf(props.registry ?? null, type, config) : null

  if (sentence === null || placeOfProblem(fields, sentence, config, guard) !== null) {
    return
  }

  openGroups.taken()

  if (props.editing === true && portProblems([sentence]).length > 0) {
    openGroups.show(CONNECTIONS_GROUP)
    await nextTick()
    showControl(`${ids}-ports`)
  }
})

defineExpose({ focus: () => heading.value?.focus(), focusId, reveal })
</script>

<template>
  <aside
    ref="box"
    :aria-labelledby="`${ids}-heading`"
    :tabindex="scrolls ? 0 : undefined"
    :class="sidePanelClass"
    @focusout="focusedOut"
    @close.capture="emit('leave')"
  >
    <div :class="sidePanelHeadClass">
      <h2 :id="`${ids}-heading`" ref="heading" tabindex="-1" class="m-0 break-all font-mono text-[15px] font-medium leading-[22px]">{{ shown.id }}</h2>
      <span class="ml-auto text-muted">{{ kind }}</span>
    </div>

    <div :class="sidePanelPartsClass">
      <div :class="openPartClass">
        <p v-if="says" :class="typeSentenceClass">{{ says }}</p>
        <p v-if="editing && rename && origin !== null" class="m-0 text-[13px] leading-[18px] text-muted" :class="wrapClass">{{ origin }}</p>

        <div v-if="started" role="group" :aria-labelledby="`${ids}-started`" class="flex flex-col gap-1">
          <h3 :id="`${ids}-started`" :class="subheadClass">How the flow is started</h3>
          <StartedLine :line="started.line" :to="started.to" :may="startedMay" />
        </div>

        <CalledVersion v-if="!editing" :call="call" :checked="callChecked" />
      </div>

      <slot name="run" />

      <slot v-if="editing" />

      <template v-else>
        <PanelPart v-for="(part, p) in parts" :key="p" :frame="part.frame">
          <template v-if="p === 0">
            <p v-if="notice" role="status" class="m-0 text-[13px] leading-[18px] text-muted">{{ notice }}</p>
            <TakenFields v-if="taken !== null" heading="Input" :lines="takenLines(taken)" />
            <p v-if="bare" class="m-0 text-muted">No settings.</p>
          </template>
          <div
            v-if="part.rows.length > 0 || part.empty"
            :class="['flex min-w-0 flex-col', part.heading === undefined ? 'gap-3' : 'gap-1']"
          >
            <h3 v-if="part.heading !== undefined" :class="subheadClass">{{ part.heading }}</h3>
            <dl v-if="part.rows.length > 0" class="m-0 flex flex-col gap-3">
              <template v-for="setting in part.rows" :key="setting.key">
                <div v-if="setting === cardRow" class="flex min-w-0 flex-col gap-2">
                  <dt :class="titled(part, 'Model') ? 'sr-only' : groupHeadingClass">Model</dt>
                  <dd class="m-0 min-w-0">
                    <dl class="m-0 flex flex-col gap-0.5 rounded-lg border border-solid border-line bg-ground px-3 py-2">
                      <div v-for="line in card" :key="line.key" :class="pairLineClass">
                        <dt class="font-mono text-[13px] leading-5 text-ink" :class="wrapClass">{{ line.key }}</dt>
                        <dd :class="[wrapClass, 'm-0 whitespace-pre-wrap text-muted', line.json ? 'font-mono text-[12px] leading-5' : 'text-[13px] leading-5']">{{ line.text }}</dd>
                        <dd v-if="line.note !== undefined" class="m-0 basis-full text-[13px] leading-[18px] text-muted [overflow-wrap:anywhere]">{{ line.note }}</dd>
                      </div>
                    </dl>
                  </dd>
                </div>
                <StoredSetting
                  v-else-if="card === null || !inModelCard(setting.key)"
                  :setting="setting"
                  :titled="titled(part, setting.key)"
                  :ids="ids"
                  :i="settings.indexOf(setting)"
                  :shown="shown"
                  :graph="graph"
                  :form="form"
                  :registry="registry"
                  :held-skills="heldSkills"
                  :held-knowledge="heldKnowledge"
                  :version-number="versionNumber"
                  :given-input="givenInput"
                  :called-fields="calledFields"
                  :refusal="refusal"
                  :flow="flow"
                  :returned="returned"
                  @again="readReturnsAgain"
                />
              </template>
            </dl>
            <p v-if="part.empty" :class="fieldHelpClass">{{ part.empty }}</p>
          </div>
          <TakenFields
            v-if="p === 0 && given !== null"
            :heading="GIVEN.heading"
            :note="given.note"
            :lines="given.lines"
          />
        </PanelPart>
      </template>

      <PanelGroup
        v-if="connected"
        :id="`${ids}-connections`"
        :title="SHARED_GROUPS.connections.title"
        :says="SHARED_GROUPS.connections.says"
        :line="connectionsLine(shown, graph.edges)"
        :problems="ofPorts.length"
        v-bind="connections"
      >
        <NodeId
          v-if="editing && rename"
          :key="`${node.id}-${epoch ?? 0}`"
          ref="identity"
          :id="node.id"
          :rename="rename"
        />
        <FieldFaults :id="`${ids}-port-problems`" :lines="ofPorts" />

        <div v-if="editing ? rows.length > 0 : lines.length > 0" class="flex flex-col gap-1">
          <h4 :class="subheadClass">Ports</h4>
          <ul v-if="editing" :id="`${ids}-ports`" role="list" :class="plainListOf('gap-2.5')">
            <li v-for="(row, i) in rows" :key="row.port" class="min-w-0">
              <!-- A pressed problem of a port leads to the first choice, so the sentences describe that one. -->
              <PortChoice
                :port="row.port"
                :value="row.to"
                :targets="portTargets(order, row.to, triggers)"
                :described-by="
                  ariaDescribedBy(i === 0 && ofPorts.length > 0 ? `${ids}-port-problems` : null, `${ids}-choosing`)
                "
                :name-id="`${ids}-port-${i}`"
                @change="chosen(row.port, $event)"
              />
              <button
                v-if="row.to !== '' && order.includes(row.to)"
                type="button"
                :aria-describedby="`${ids}-port-${i}`"
                class="mt-1 min-h-6 max-w-full py-0.5 cursor-pointer rounded-md border border-solid border-line-strong bg-surface px-2 text-left text-[12px] font-medium leading-4 text-ink [overflow-wrap:anywhere]"
                @click="emit('select', row.to)"
              >
                {{ goToWords(row.to) }}
              </button>
            </li>
          </ul>
          <ul v-else role="list" class="m-0 flex list-none flex-col gap-0.5 p-0 text-[13px]">
            <PortLeads v-for="(line, i) in lines" :key="i" :port="line.port" :to="line.to" @select="emit('select', $event)" />
          </ul>
          <!-- It describes each choice above it, which is drawn only with it (`editing`). -->
          <p v-if="editing" :id="`${ids}-choosing`" class="m-0 text-[13px] leading-[18px] text-muted" :class="wrapClass">{{ CONNECTING.choosing }}</p>
          <p v-if="shown.type === SUBFLOW" class="m-0 text-[13px] leading-[18px] text-muted" :class="wrapClass"><LineParts :parts="PORTS_OF_A_CALL_PARTS" /></p>
        </div>

        <div v-if="read.length > 0" role="group" :aria-labelledby="`${ids}-reads`" class="flex flex-col gap-1">
          <h4 :id="`${ids}-reads`" :class="subheadClass">Reads from the run</h4>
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
                  @click="emit('select', row.node)"
                >
                  {{ goToWords(row.node) }}
                </button>
              </template>
            </li>
          </ul>
          <p v-if="read.some((row) => row.coded)" class="m-0 text-[13px] leading-[18px] text-muted">{{ CODED_HELP }}</p>
          <p v-if="unchecked" class="m-0 text-[13px] leading-[18px] text-muted">{{ READS_UNCHECKED }}</p>
        </div>
      </PanelGroup>

      <p v-if="!editing && !editable" :class="[sidePanelBandClass, 'my-0 pt-3.5 text-muted']">
        This version is only read here.
      </p>
      <div v-if="editing && $slots.foot" :class="[sidePanelBandClass, 'flex flex-col gap-4 pt-4']">
        <slot name="foot" />
      </div>
    </div>
  </aside>
</template>
