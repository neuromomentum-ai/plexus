<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { inModelCard, modelCard, settingRows } from '../canvas'
import { PORTS_OF_A_CALL_PARTS, SUBFLOW } from '../graph/calls'
import { CONNECTING } from '../graph/editWords'
import { idsAlongRoute } from '../graph/order'
import { CODED, CODED_HELP, goToWords, noNodeWords, originLine, portRows, portTargets, READS_UNCHECKED } from '../graph/panelWords'
import { readings } from '../graph/reads'
import { drawable, nodeIds, typeWords } from '../graph/shape'
import { basePageOf } from '../knowledge/library'
import { READ_THE_BASE, storedKnowledgeLines } from '../knowledge/words'
import { READ_THE_SKILL, storedSkillLines } from '../skills/words'
import { skillPageOf } from '../skills/write'
import { useReturns } from '../returns'
import { failureFieldsOf } from '../registry'
import { GIVEN, givenLines, useKeptOf } from '../startFields'
import type { CanvasLine } from '../trigger'
import type { Field, GraphEdge, GraphNode, HeldBase, HeldSkill, NodeCall, Registry } from '../types'
import { notTakenWords, useCalledForm } from './fields/calledForm'
import GivenRead from './fields/GivenRead.vue'
import { takenLines, takenOf } from './fields/inputFields'
import { chosenFlow, startSource } from './fields/registered'
import ValueTextRead from './fields/ValueTextRead.vue'
import AnswerLines from './AnswerLines.vue'
import ArgumentsField from './fields/ArgumentsField.vue'
import CalledVersion from './CalledVersion.vue'
import CasesField from './fields/CasesField.vue'
import ConditionsField from './fields/ConditionsField.vue'
import DataField from './fields/DataField.vue'
import ShapedRead from './fields/ShapedRead.vue'
import LineParts from './LineParts.vue'
import ReturnsField from './fields/ReturnsField.vue'
import { EMPTY_LIST, namedTexts } from './fields/values'
import { shapedRows, type ShapedRow } from '../values/shaped'
import { casesFrom } from '../values/cases'
import { conditionsFrom } from '../values/conditions'
import JsonBlock from './JsonBlock.vue'
import NodeId from './NodeId.vue'
import PortChoice from './PortChoice.vue'
import PortLeads from './PortLeads.vue'
import StartedLine from './StartedLine.vue'
import TakenFields from './TakenFields.vue'
import { compare, isObject, isStrings, strings } from '../plain'
import { noteCodeClass, subheadClass, wrapClass, sidePanelClass, sidePanelHeadClass, sidePanelBodyClass, plainListOf, pairLineClass } from '../style'
import WarnLine from './WarnLine.vue'
import { groupHeadingClass } from './fields/style'

/**
 * `scrolls`: the panel scrolls on its own (a tab stop). `editing`: the settings are the default slot's form, the id
 * a field (`rename` answers when refused) and each port a choice; `was`, `storedHas`, `versionNumber` say what the
 * node is to the stored version, `epoch` changes when edits are given up.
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
const settings = computed(() => settingRows(shown.value.config, props.form ?? [], props.registry ?? null, shown.value.type, failureFieldsOf(props.registry ?? null, shown.value.type)).filter((setting) => taken.value === null || setting.key !== 'input'))
/** The model's keys as one card, drawn where the first of them stands; null with no model's block. */
const card = computed(() => modelCard(settings.value, props.form ?? []))
const cardAt = computed(() => (card.value === null ? -1 : settings.value.findIndex((setting) => inModelCard(setting.key))))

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

/** Whether a stored setting is a text with values, drawn with its pieces: a string whose field takes values. */
const templated = (key: string): boolean =>
  typeof shown.value.config[key] === 'string' && (props.form ?? []).some((field) => field.key === key && field.kind === 'long_text' && field.template === true)

/** The field of a stored setting drawn as cases in words: a `cases` field whose value holds a case rows can draw. */
const casesField = (key: string): Field | null => {
  const field = (props.form ?? []).find((one) => one.key === key && one.kind === 'cases')
  const rows = casesFrom(shown.value.config[key])

  return field !== undefined && rows !== null && rows.length > 0 ? field : null
}

/** The field of a stored setting drawn as conditions in words: a `conditions` field whose value holds one rows can draw. */
const conditionsField = (key: string): Field | null => {
  const field = (props.form ?? []).find((one) => one.key === key && one.kind === 'conditions')
  const rows = conditionsFrom(shown.value.config[key])

  return field !== undefined && rows !== null && rows.length > 0 ? field : null
}

/** The field of a stored setting drawn as the ticked fields of a flow: a `returns` field whose value is a list of texts that holds one. */
const returnsField = (key: string): Field | null => {
  const field = (props.form ?? []).find((one) => one.key === key && one.kind === 'returns')

  return field !== undefined && isStrings(shown.value.config[key]) && shown.value.config[key].length > 0 ? field : null
}

/** The field of a stored setting drawn as names and their texts: arguments or data whose value is a map of texts that holds one. */
const namedField = (key: string): Field | null => {
  const field = (props.form ?? []).find((one) => one.key === key && (one.kind === 'arguments' || one.kind === 'values'))
  const rows = namedTexts(shown.value.config[key])

  return field !== undefined && rows !== null && rows.length > 0 ? field : null
}

/** A stored Transform's values with the label of their setting; null where rows cannot draw them, or there are none. */
const shapedValues = (key: string): { label: string; rows: ShapedRow[] } | null => {
  const field = (props.form ?? []).find((one) => one.key === key && one.kind === 'shaped')
  const rows = shapedRows(shown.value.config[key]) ?? []

  return field !== undefined && rows.length > 0 ? { label: field.label, rows } : null
}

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

</script>

<template>
  <aside :aria-labelledby="`${ids}-heading`" :tabindex="scrolls ? 0 : undefined" @focusout="focusedOut" @close.capture="emit('leave')" :class="sidePanelClass">
    <div :class="sidePanelHeadClass">
      <h2 :id="`${ids}-heading`" ref="heading" tabindex="-1" class="m-0 break-all font-mono text-[15px] font-medium leading-[22px]">{{ shown.id }}</h2>
      <span class="ml-auto text-muted">{{ kind }}</span>
    </div>

    <div :class="sidePanelBodyClass">
      <template v-if="editing && rename">
        <p v-if="origin !== null" class="m-0 text-[13px] leading-[18px] text-muted" :class="wrapClass">{{ origin }}</p>
        <NodeId :key="`${node.id}-${epoch ?? 0}`" ref="identity" :id="node.id" :rename="rename" />
      </template>

      <div v-if="started" role="group" :aria-labelledby="`${ids}-started`" class="flex flex-col gap-1">
        <h3 :id="`${ids}-started`" :class="subheadClass">How the flow is started</h3>
        <StartedLine :line="started.line" :to="started.to" :may="startedMay" />
      </div>

      <div v-if="model !== null" class="flex flex-col gap-1">
        <h3 :class="subheadClass">Model</h3>
        <p class="m-0 break-words font-mono text-[13px]">{{ model }}</p>
      </div>

      <div v-if="editing ? rows.length > 0 : lines.length > 0" class="flex flex-col gap-1">
        <h3 :class="subheadClass">Ports</h3>
        <ul v-if="editing" role="list" :class="plainListOf('gap-2.5')">
          <li v-for="(row, i) in rows" :key="row.port" class="min-w-0">
            <PortChoice :port="row.port" :value="row.to" :targets="portTargets(order, row.to, triggers)" :described-by="`${ids}-choosing`" :name-id="`${ids}-port-${i}`" @change="chosen(row.port, $event)" />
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
        <h3 :id="`${ids}-reads`" :class="subheadClass">Reads from the run</h3>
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

      <CalledVersion v-if="!editing" :call="call" :checked="callChecked" />

      <slot v-if="editing" />

      <div v-else class="flex flex-col gap-1">
        <h3 :class="subheadClass">Settings, as stored</h3>
        <p v-if="notice" role="status" class="m-0 text-[13px] leading-[18px] text-muted">{{ notice }}</p>
        <TakenFields v-if="taken !== null" heading="Input" :lines="takenLines(taken)" />
        <p v-if="settings.length === 0 && taken === null" class="m-0 text-muted">No settings.</p>
        <dl v-else-if="settings.length > 0" class="m-0 flex flex-col gap-2.5">
          <template v-for="(setting, i) in settings" :key="setting.key">
            <div v-if="card !== null && i === cardAt" class="flex min-w-0 flex-col gap-2">
              <dt :class="groupHeadingClass">Model</dt>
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
            <div v-else-if="card === null || !inModelCard(setting.key)" class="flex min-w-0 flex-col gap-1">
              <dt :id="`${ids}-key-${i}`" :class="setting.named ? groupHeadingClass : 'break-all font-mono text-[13px] font-medium'">{{ setting.key }}</dt>
              <dd v-if="setting.key === 'input' && givenInput !== null" class="m-0 min-w-0">
                <GivenRead :key="shown.id" :fields="calledFields" :entries="givenInput" :node="shown" :refusal="refusal" />
              </dd>
              <dd v-else-if="setting.as === 'text'" class="m-0 whitespace-pre-wrap break-words">
                <ValueTextRead v-if="templated(setting.key)" :text="setting.text" :node="shown" />
                <template v-else>{{ setting.text }}</template>
              </dd>
              <dd v-else-if="setting.as === 'empty'" class="m-0 font-mono text-[13px]">{{ setting.text }}</dd>
              <dd v-else-if="setting.as === 'long'" class="m-0">
                <!-- Text, never markup: a stored instruction is shown as it is, its line breaks kept. It scrolls, so a keyboard reaches it. -->
                <div
                  role="group"
                  :aria-labelledby="`${ids}-key-${i}`"
                  tabindex="0"
                  class="max-h-64 overflow-y-auto whitespace-pre-wrap break-words rounded-lg border border-line bg-ground px-3 py-2.5 text-[13px] leading-5"
                ><ValueTextRead v-if="templated(setting.key)" :text="setting.text" :node="shown" /><template v-else>{{ setting.text }}</template></div>
              </dd>
              <dd v-else-if="returnsField(setting.key) !== null" class="m-0 min-w-0">
                <ReturnsField
                  :field="returnsField(setting.key)!"
                  :value="setting.value"
                  :id="`${ids}-returns-${i}`"
                  described-by=""
                  :help="null"
                  :read="returned"
                  :chosen="flow !== null"
                  :on="strings(shown.config.on)"
                  :problems="[]"
                  read-only
                  @again="readReturnsAgain"
                />
              </dd>
              <dd v-else-if="setting.as === 'lines'" class="m-0 min-w-0">
                <ul v-if="setting.lines!.length > 0" role="list" :aria-labelledby="`${ids}-key-${i}`" class="m-0 flex list-none flex-col gap-0.5 p-0">
                  <li v-for="(line, l) in setting.lines" :key="l" class="min-w-0 whitespace-pre-wrap break-words">{{ line }}</li>
                </ul>
                <p v-else class="m-0 text-muted">{{ EMPTY_LIST }}</p>
              </dd>
              <dd v-else-if="setting.as === 'words'" class="m-0 min-w-0">
                <ul v-if="setting.items!.length > 0" role="list" :aria-labelledby="`${ids}-key-${i}`" :class="plainListOf('gap-2')">
                  <li v-for="(item, n) in setting.items" :key="n" class="min-w-0">
                    <!-- An item that is no object is shown as stored; a key no field names is its own row, written as a key is. -->
                    <JsonBlock v-if="item.words === null" :value="item.value" />
                    <dl v-else class="m-0 flex flex-col gap-1 border-0 border-l-2 border-solid border-line pl-3">
                      <div v-for="(word, w) in item.words" :key="w" class="flex min-w-0 flex-col gap-0.5">
                        <dt :class="word.named ? 'text-[13px] font-medium leading-[18px] text-muted' : 'break-all font-mono text-[13px] font-medium leading-[18px] text-muted'">{{ word.label }}</dt>
                        <dd v-if="word.as === 'text'" class="m-0 whitespace-pre-wrap break-words">{{ word.text }}</dd>
                        <dd v-else class="m-0 min-w-0"><JsonBlock :value="word.value" /></dd>
                      </div>
                    </dl>
                  </li>
                </ul>
                <p v-else class="m-0 text-muted">{{ EMPTY_LIST }}</p>
              </dd>
              <dd v-else-if="casesField(setting.key) !== null" class="m-0 min-w-0">
                <CasesField
                  :key="`${shown.id}\u0000${setting.key}`"
                  :field="casesField(setting.key)!"
                  :value="setting.value"
                  :id="`${ids}-cases-${i}`"
                  described-by=""
                  :node-id="shown.id"
                  :help="null"
                  :changed="null"
                  :graph="graph"
                  :problems="[]"
                  read-only
                />
              </dd>
              <dd v-else-if="conditionsField(setting.key) !== null" class="m-0 min-w-0">
                <ConditionsField
                  :key="`${shown.id}\u0000${setting.key}`"
                  :field="conditionsField(setting.key)!"
                  :value="setting.value"
                  :id="`${ids}-conditions-${i}`"
                  described-by=""
                  :help="null"
                  :trigger="shown.type"
                  :on="[]"
                  :source="null"
                  :problems="[]"
                  read-only
                />
              </dd>
              <dd v-else-if="namedField(setting.key) !== null" class="m-0 min-w-0">
                <ArgumentsField
                  v-if="namedField(setting.key)!.kind === 'arguments'"
                  :key="`${shown.id}\u0000${setting.key}`"
                  :field="namedField(setting.key)!"
                  :value="setting.value"
                  :id="`${ids}-named-${i}`"
                  described-by=""
                  :node-id="shown.id"
                  :changed="null"
                  :graph="graph"
                  :registry="registry ?? null"
                  :problems="[]"
                  :tool="typeof shown.config.tool === 'string' ? shown.config.tool : null"
                  read-only
                />
                <DataField
                  v-else
                  :key="`${shown.id}\u0000${setting.key}`"
                  :field="namedField(setting.key)!"
                  :value="setting.value"
                  :id="`${ids}-named-${i}`"
                  described-by=""
                  :node-id="shown.id"
                  :help="null"
                  :changed="null"
                  :graph="graph"
                  :problems="[]"
                  read-only
                />
              </dd>
              <dd v-else-if="shapedValues(setting.key) !== null" class="m-0 min-w-0">
                <ShapedRead v-bind="shapedValues(setting.key)!" :node="shown" />
              </dd>
              <dd v-else-if="setting.as === 'answer'" class="m-0 min-w-0">
                <AnswerLines :key="`${shown.id}\u0000${setting.key}`" :value="setting.value" role="group" :aria-labelledby="`${ids}-key-${i}`" />
              </dd>
              <dd v-else class="m-0 flex min-w-0 flex-col gap-2">
                <JsonBlock :key="`${shown.id}\u0000${setting.key}`" :value="setting.value" />
                <!-- Under an agent's skills and knowledge, of each the version holds: what its copy holds, and how it stands to the library. -->
                <ul
                  v-if="storedUnder(setting.key) !== null && storedUnder(setting.key)!.rows.length > 0"
                  role="list"
                  :aria-label="storedUnder(setting.key)!.label"
                  :class="plainListOf('gap-2')"
                >
                  <li v-for="held in storedUnder(setting.key)!.rows" :key="held.name" class="flex min-w-0 flex-col gap-0.5">
                    <span :class="wrapClass">
                      <span class="font-mono text-[13px]">{{ held.name }}</span>
                      <template v-if="held.aside !== null">{{ ' ' }}<span class="text-muted">{{ held.aside }}</span></template>
                    </span>
                    <WarnLine v-for="(line, l) in held.lines" :key="l" :warn="line.warn">
                      <LineParts :parts="line.parts" :code="noteCodeClass" />
                      <template v-if="line.link && storedUnder(setting.key)!.page(held.name) !== null">
                        {{ ' ' }}<RouterLink :to="storedUnder(setting.key)!.page(held.name)!" class="font-medium text-warn-ink underline">{{ storedUnder(setting.key)!.read }}</RouterLink>
                      </template>
                    </WarnLine>
                  </li>
                </ul>
              </dd>
              <dd v-if="setting.note !== undefined" class="m-0 text-[13px] leading-[18px] text-muted [overflow-wrap:anywhere]">{{ setting.note }}</dd>
            </div>
          </template>
        </dl>
        <TakenFields v-if="given !== null" :heading="GIVEN.heading" :note="given.note" :lines="given.lines" class="mt-2.5" />
      </div>
    </div>
  </aside>
</template>
