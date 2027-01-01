<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowReactive, toRef, useId, watch, type Ref } from 'vue'
import { fieldWas, withSetting, type Graph } from '../graph/edit'
import { rowPlace, showControl } from '../navigation'
import { failureFieldsOf, fieldsOf, type OptionContext } from '../registry'
import { useReturns, type HeldReturns } from '../returns'
import { givenLines, GIVEN, useKeptOf } from '../startFields'
import { SUBFLOW } from '../graph/calls'
import { FAILURE_GROUP, failureHead, groupHead, showTroubled, useOpenGroups, type PanelFrame } from '../graph/openGroups'
import { inEventOrder } from '../graph/listens'
import type { Field, GraphNode, HeldBase, HeldSkill, NodeCall, Registry, Section } from '../types'
import ModelSettings from './fields/ModelSettings.vue'
import { useAddedModels } from './fields/addedModels'
import { fieldsSaid, useCalledForm } from './fields/calledForm'
import { changesOf, type Change } from './fields/changes'
import { drawsField, fieldOfProblem, isGiven, placeOfProblem } from './fields/drawn'
import { rowSaid } from './fields/faults'
import { byFieldKey, fieldId } from './fields/ids'
import { optionRowId } from './fields/options'
import { arranged } from './fields/sections'
import FailureSettings from './FailureSettings.vue'
import CalledVersion from './CalledVersion.vue'
import PanelGroup from './PanelGroup.vue'
import PanelPart from './PanelPart.vue'
import ProblemCount from './ProblemCount.vue'
import StepField from './StepField.vue'
import TakenFields from './TakenFields.vue'
import GuardOptions from './GuardOptions.vue'
import { partOfNode, type Part } from './fields/keptText'
import { fieldAt, nodePath, pagePath, provideUnsent, type Unsent } from './fields/unsent'
import { chosenFlow, startSource } from './fields/registered'
import {
  changedLine,
  drawsModelBlock,
  FAILURE_LABEL,
  fieldRows,
  guardFields,
  guardOf,
  MODEL_BLOCK,
  nestedId,
  takesTemperature,
  withField,
  withGivenInOrder,
  withGivenKept,
} from './fields/values'
import { has } from '../plain'
import KeptTexts from './KeptTexts.vue'
import OtherSettings from './OtherSettings.vue'
import WarnLine from './WarnLine.vue'
import { afterPartsClass, openPartClass } from './fields/style'
import { wrapClass } from '../style'

/**
 * A node's settings as a form: its problems, the fields in the groups its type names, what no field draws (on an
 * application's type a JSON field), and what a failed step does. Every edit is a whole new config in `change`.
 */
const props = defineProps<{
  node: GraphNode
  /** The flow's slug: an event trigger's fields are read from the flow's newest kept start where the registration names none, and a flow trigger may name the flow itself. */
  slug: string
  form: Field[]
  /** The groups the type lays its fields in; none for a type that names none. */
  sections?: Section[]
  stored: Graph
  /** The id this node has in the stored graph (a renamed node's fields are compared with it); null for an added node, whose fields are compared with nothing. */
  was: string | null
  versionNumber: number
  registry: Registry | null
  knowledge: string[]
  /** The names of the skills the version holds its own copy of. */
  skills: string[]
  /** The same skills, each with the tools its copy brings and how the copy stands to the library's. */
  heldSkills: HeldSkill[]
  /** What the version holds of each knowledge base: how many documents, and how the copy stands to the library. */
  heldKnowledge: HeldBase[]
  graph: Graph
  problems: string[]
  /** Whether the provider was set by following a model while this node's panel is open; the form keeps its own when not given. */
  following?: { followed: boolean }
  /** What the chosen flow returns, as this node's panel last read it; the form keeps its own when not given. */
  returnsHeld?: HeldReturns
  /** Where the page holds the texts its nodes' boxes cannot send; none where nothing holds them. */
  unsent?: Unsent
  /** A sub-flow node's call, and whether it is the check's: the version a save would take. */
  call?: NodeCall
  callChecked?: boolean
}>()

const emit = defineEmits<{
  /** With `ports`, the edges leaving the node by each `from` leave by its `to`: a label of its routing class renamed. */
  change: [config: Record<string, unknown>, ports?: { from: string; to: string }[]]
  /** A JSON field's text is not one the config can take: `key` is the field's, or the one of the keys no field covers. */
  invalid: [key: string, invalid: boolean]
  /** Undo or Redo asked from inside a field. */
  history: [step: 'undo' | 'redo']
  /** A field ended a step of its own: nothing typed after joins the change before. */
  seal: []
  /** A model was added to Settings from beside the node's model: the registry is read again, so the list holds it. */
  modelAdded: [model: string]
}>()

const ids = useId()

/** A box's key in the page's map: the node, the own key of the field or of the guard's option, then the box's path inside it. */
function unsentKey(id: string): string {
  return nodePath(props.node.id, byFieldKey(pagePath(ids)(id), props.form).replace(/^guard-options--field-/, ''))
}

if (props.unsent !== undefined) {
  provideUnsent(toRef(props, 'unsent') as Ref<Unsent>, unsentKey)
}

/** The node as the list of its kept texts asks for it. */
const keptPart = (): Part => partOfNode(props.node, withAdded.value, fieldsSaid(called.value))
/** A guard node's guard: a text of none of the node's own fields is one of its options'. */
const guardChosen = (): unknown => (props.node.type === 'guard' ? props.node.config.use : null)
const isOfGuard = (path: string): boolean => path !== 'others' && fieldAt(path, props.form) === undefined

/** Whether the form set the provider by following a model; a provider chosen by hand ends it. */
const following = props.following ?? { followed: false }
const { heldModels, withAdded, hold, withProvider } = useAddedModels(() => props.registry, following)

const context = computed<OptionContext>(() => ({ registry: withAdded.value, knowledge: props.knowledge, skills: props.skills, heldSkills: props.heldSkills, heldKnowledge: props.heldKnowledge, graph: props.graph, config: props.node.config }))
/** The fields of what a failed step of the type does, drawn as a group under the form. */
const failureFields = computed(() => failureFieldsOf(props.registry, props.node.type))
/** Every field that draws a key of the config: the form's and the group's. */
const drawn = computed(() => [...props.form, ...failureFields.value])
/** The form as it is laid: the fields of no group, where there are any, then each group, each part by its rows. */
const parts = computed(() => {
  const { open, groups } = arranged(props.form, props.sections ?? [])

  return [
    ...(open.length > 0 ? [{ section: null, first: false, fields: open }] : []),
    ...groups.map(({ section, fields }, at) => ({ section, first: at === 0, fields })),
  ].map((part) => ({ ...part, rows: fieldRows(part.fields) }))
})
const rows = computed(() => parts.value.flatMap((part) => part.rows))
/** The flow whose returns the form ticks among, and what they are, read again after a save where it is this one. */
const flow = computed(() => chosenFlow(props.node, props.form))
const { read: returned, again: readReturnsAgain } = useReturns(() => flow.value, () => props.slug, () => props.versionNumber, props.returnsHeld)
const source = computed(() => startSource(props.node, props.form, props.registry, returned.value))
/** What the graph's trigger starts from: the panel's own node where it is one, else the first node that starts runs. */
const start = computed(() => {
  const trigger = props.graph.nodes.find((one) => one.trigger === true)

  return source.value ?? (trigger === undefined ? null : startSource(trigger, fieldsOf(props.registry, trigger.type), props.registry))
})
/** What the newest kept start of the trigger's event names, read where its registration names none; null while read. */
const kept = useKeptOf(() => props.slug, () => start.value)
/** The same fields, for the values a field offers: none while they are read or where they could not be. */
const keptNames = computed(() => (Array.isArray(kept.value) ? kept.value : []))

/** What the called version takes, by which a sub-flow node's `input` is drawn; null for another node and with no version. */
const called = useCalledForm(() => props.call)

const given = computed(() => (source.value === null ? null : givenLines(source.value, kept.value)))
const config = computed(() => props.node.config)

/** What the stored node this one was has for the key; nothing for an added node. */
const wasOf = (key: string): { set: boolean; value: unknown } => (props.was === null ? { set: false, value: undefined } : fieldWas(props.stored, props.was, key))

/** The line under a field that differs from the stored version; none under a call's input while it is not drawn. */
function lineOf(field: Field): string | null {
  if (props.was === null || (field.kind === 'given' && called.value === null)) {
    return null
  }

  const now = has(config.value, field.key) ? config.value[field.key] : undefined

  return changedLine(field.label, props.versionNumber, wasOf(field.key), now)
}

/** The config of the stored node this one was; nothing for an added node. */
const wasConfig = computed(() => (props.was === null ? null : (props.stored.nodes.find((node) => node.id === props.was)?.config ?? null)))

/** The model's field, chosen among the models: "Add a model" stands under it. */
const modelField = computed(() => props.form.find((field) => field.key === 'model' && field.kind === 'choice' && field.options === 'models') ?? null)
const blockDrawn = computed(() => drawsModelBlock(props.form))
const readsTemperature = computed(() => takesTemperature(props.node.type, props.form))
/** The block stands after the last row that holds one of the model's own fields. */
const MODEL_KEYS = ['model', 'provider', 'max_tokens', 'timeout']
/** The key the block's fault is flagged by: it is no field's key. */
const MODEL_SETTINGS_KEY = '\u0000model'
const blockAfter = computed(() => {
  const holding = rows.value.filter((row) => row.some((field) => MODEL_KEYS.includes(field.key)))

  return blockDrawn.value ? (holding.at(-1) ?? null) : null
})
/** Whether the block says one of its settings changed. */
const blockChanged = ref(false)
/** The settings of the block that hold what cannot be sent, as it named them last. */
const blockFaulty = ref<string[]>([])

const openGroups = useOpenGroups()
/** The keys said invalid, taken back as the form goes: the page holds the boxes' texts apart from these. */
const unparsed = shallowReactive(new Set<string>())
const holdsBlock = (held: Field[][]): boolean => held.some((row) => row === blockAfter.value)
/** Whether a sentence is said at one of the fields; one of a numbered row is of the field a press of it leads to. */
function saysOne(fields: Field[], sentence: string): boolean {
  const field = fieldOfProblem(fields, sentence, config.value)

  return field !== null &&
    (rowSaid(field.kind, sentence) === null || field === fieldOfProblem(drawn.value, sentence, config.value))
}

/** The problems fields have: the check's sentences of them, and the keys of those that hold what cannot be sent. */
const troublesOf = (fields: Field[]): string[] => [
  ...props.problems.filter((sentence) => saysOne(fields, sentence)),
  ...fields.map((field) => field.key).filter((key) => unparsed.has(key)),
]
/** The problems of each group by its name; the settings of the model are of the group they stand in. */
const troubles = computed(() => {
  const ofBlock = unparsed.has(MODEL_SETTINGS_KEY) ? blockFaulty.value : []
  const own = parts.value.flatMap(({ section, fields, rows: held }): [string, string[]][] =>
    section === null ? [] : [[section.name, [...troublesOf(fields), ...(holdsBlock(held) ? ofBlock : [])]]])

  return new Map([...own, [FAILURE_GROUP, troublesOf(failureFields.value)]])
})
showTroubled(openGroups, () => troubles.value)

const restClass = computed(() => afterPartsClass(parts.value.some((part) => part.section !== null)))

/** What frames a part of the form: a column for the fields of no group, else the group with the line of its content. */
function frameOf(
  { section, first, fields, rows: held }: (typeof parts.value)[number],
  at: number,
): PanelFrame {
  if (section === null) {
    return { class: openPartClass }
  }

  return {
    id: `${ids}-group-${at}`,
    ...groupHead(openGroups, props.node, section, fields, first),
    changed: fields.some((field) => lineOf(field) !== null) || (holdsBlock(held) && blockChanged.value),
    problems: troubles.value.get(section.name)?.length,
  }
}

/** The model chosen, with the provider that follows it (`providerFor`), in one change. */
function setModel(field: Field, value: unknown): void {
  send((now) => withProvider(now, withField(now, field, value, emptiedTo(field)), value))
}

/** A model added beside the choice is chosen, held with the provider it was added under until the registry holds it. */
function modelAdded(field: Field, model: string, provider: string): void {
  hold(model, provider)
  setModel(field, model)
  emit('modelAdded', model)
}

/** A guard node's guard as the registry describes it: its options stand under the node's fields, after the last row. */
const guard = computed(() => guardOf(props.registry, props.node.type, config.value))
const ownKeys = computed(() => drawn.value.map((field) => field.key))
const guardAfter = computed(() => (guard.value === null ? null : (rows.value.at(-1) ?? null)))
/** The key the guard's options are flagged by: it is no field's key. */
const GUARD_OPTIONS_KEY = '\u0000guard'
const guardBlock = `${ids}-guard-options`

/** The settings of a failed step the config holds, as one object, by which the group is told changed. */
const failureSettingsOf = (config: Record<string, unknown>): Record<string, unknown> => Object.fromEntries(failureFields.value.filter((field) => has(config, field.key)).map((field) => [field.key, config[field.key]]))
const failureSlot = computed(() => {
  const line = wasConfig.value === null ? null : changedLine(FAILURE_LABEL, props.versionNumber, { set: true, value: failureSettingsOf(wasConfig.value) }, failureSettingsOf(config.value))

  return { id: `${ids}-failure`, line, changed: line === null ? null : `${ids}-failure-changed` }
})

/** The id of what a problem leads to: a field of failing, an option of the guard, a row of a field or a field. */
function controlOf({ field, row }: NonNullable<ReturnType<typeof placeOfProblem>>): string {
  if (failureFields.value.includes(field)) {
    return `${failureSlot.value.id}-${field.key}`
  }

  if (guard.value !== null && !drawn.value.includes(field)) {
    const options = guardFields(guard.value, ownKeys.value)

    return nestedId(guardBlock, options.findIndex(({ key }) => key === field.key))
  }

  const option = optionRowId(guardBlock, String(row))

  return document.getElementById(option) === null ? rowPlace(fieldId(ids, props.form, field), row) : option
}

/** A pressed problem of one of the fields: its group opens, and the focus goes to its place once it is seen. */
watch(openGroups.sought, async (sentence) => {
  const place = sentence === null ? null : placeOfProblem(drawn.value, sentence, config.value, guard.value)

  if (place === null) {
    return
  }

  const { field } = place
  const failing = failureFields.value.includes(field)
  const group = failing ? FAILURE_GROUP : parts.value.find((part) => part.fields.includes(field))?.section?.name

  openGroups.taken()

  if (group !== undefined) {
    openGroups.show(group)
  }

  await nextTick()
  showControl(controlOf(place))
})

// What the form itself changed is told from what changed under it (the copy was reset to the stored graph): a field
// that holds text of its own is drawn again, from the config, only for the second.
let own = false
const epoch = ref(0)

const made = changesOf(() => props.node.config)

function send(change: Change<Record<string, unknown>>, ports?: { from: string; to: string }[]): void {
  own = true
  emit('change', made(change), ports)
  void nextTick(() => {
    own = false
  })
}

watch(config, () => {
  if (!own) {
    for (const key of [...unparsed]) {
      flag(key, false)
    }

    epoch.value++
  }
})

/** What an emptied field goes back to: a stored empty value, never one that rows cannot draw. */
function emptiedTo(field: Field): { set: boolean; value: unknown } {
  const was = wasOf(field.key)

  return drawsField(field.kind, was.value) ? was : { set: false, value: undefined }
}

function set(field: Field, value: unknown): void {
  if (field.key === 'provider' && field.options === 'providers') {
    following.followed = false
  }

  send((now) => {
    const next = withField(now, field, field.key === 'on' ? inEventOrder(props.node.type, value) : value, emptiedTo(field))

    // A skill left unticked is dropped from what is given at once, in the same edit.
    // What is given at once is written in the order of the skills, so two agents set alike are one version.
    return field.key === 'skills' ? withGivenKept(next) : isGiven(field) ? withGivenInOrder(next) : next
  })
}

/** A field's new value, by the way its field takes it. */
function changed(field: Field, value: unknown): void {
  if (field === modelField.value) {
    setModel(field, value)
  } else if (field.kind === 'classes') {
    setClasses(field, value)
  } else {
    set(field, value)
  }
}

// The moves the classes said before the update they belong to: held until it comes.
let heldPorts: { from: string; to: string }[] | undefined = undefined
let heldNamed: { from: string; to: string | null }[] = []

/** The classes changed: a label of the routing class renamed takes its edge, and a class renamed or removed its route. */
function setClasses(field: Field, value: unknown): void {
  const ports = heldPorts
  const moves = heldNamed

  heldPorts = undefined
  heldNamed = []
  send((now) => {
    const named = moves.find((one) => typeof now.route === 'string' && one.from === now.route)
    const next = withField(now, field, value, emptiedTo(field))

    return named === undefined ? next : withSetting(next, 'route', named.to ?? undefined)
  }, ports)
}

function flag(key: string, invalid: boolean): void {
  if (invalid !== unparsed.has(key)) {
    if (invalid) {
      unparsed.add(key)
    } else {
      unparsed.delete(key)
    }

    emit('invalid', key, invalid)
  }
}

onBeforeUnmount(() => {
  for (const key of [...unparsed]) {
    flag(key, false)
  }
})

const row2 = 'grid grid-cols-1 gap-3 @min-[22rem]:grid-cols-2'
const row3 = 'grid grid-cols-1 gap-3 @min-[22rem]:grid-cols-3'
</script>

<template>
  <div class="@container flex min-w-0 flex-col">
    <section v-if="problems.length > 0" :aria-labelledby="`${ids}-problems`" class="mb-4 flex flex-col gap-1.5 rounded-lg border border-fail-line bg-fail-tint px-3 py-2.5">
      <h3 :id="`${ids}-problems`" class="m-0 flex items-center gap-1.5 text-[13px] font-semibold leading-[18px] text-fail-ink">
        <ProblemCount :problems="problems.length" />
      </h3>
      <ul role="list" class="m-0 flex list-none flex-col gap-1 p-0 text-[13px] leading-[18px] text-fail-ink">
        <li v-for="(problem, i) in problems" :key="i" :class="wrapClass">{{ problem }}</li>
      </ul>
    </section>

    <PanelPart v-for="(part, p) in parts" :key="p" :frame="frameOf(part, p)">
      <template v-for="(row, r) in part.rows" :key="`${epoch}-${r}`">
        <div :class="row.length === 2 ? row2 : row.length === 3 ? row3 : 'flex min-w-0 flex-col has-[>:only-child:empty]:hidden'">
          <StepField
            v-for="field in row"
            :key="field.key"
            :field="field"
            :form="form"
            :ids="ids"
            :node="node"
            :slug="slug"
            :before="wasOf(field.key)"
            :line="lineOf(field)"
            :version-number="versionNumber"
            :held-skills="heldSkills"
            :held-knowledge="heldKnowledge"
            :graph="graph"
            :problems="problems"
            :registry="registry"
            :context="context"
            :is-model="field === modelField"
            :kept="keptNames"
            :called="called"
            :returned="returned"
            :flow="flow"
            :source="source"
            @update="changed(field, $event)"
            @invalid="flag(field.key, $event)"
            @history="emit('history', $event)"
            @seal="emit('seal')"
            @model-added="(model: string, provider: string) => modelAdded(field, model, provider)"
            @again="readReturnsAgain"
            @renamed="heldPorts = $event"
            @named="heldNamed = $event"
          />
        </div>
        <CalledVersion v-if="node.type === SUBFLOW && row.some((field) => field.key === 'flow')" :call="call" :checked="callChecked" />
        <ModelSettings
          v-if="row === blockAfter"
          :model="config.model"
          :provider="config.provider"
          :config="config"
          :registry="withAdded"
          :temperature="readsTemperature"
          :stored="wasConfig"
          :version-number="versionNumber"
          :id="`${ids}-${MODEL_BLOCK}`"
          @update="send"
          @invalid="flag(MODEL_SETTINGS_KEY, $event)"
          @faulty="blockFaulty = $event"
          @changed="blockChanged = $event"
        />
        <GuardOptions
          v-if="row === guardAfter"
          :config="config"
          :problems="problems"
          :own="ownKeys"
          :registry="registry"
          :context="context"
          :stored="wasConfig"
          :version-number="versionNumber"
          :id="guardBlock"
          :node-id="node.id"
          @update="send"
          @invalid="flag(GUARD_OPTIONS_KEY, $event)"
        />
      </template>
    </PanelPart>

    <div :class="[restClass, 'flex min-w-0 flex-col gap-4 empty:hidden']">
      <!-- What a run of the chosen record, event, mailbox or flow is given, as its registration, a kept start or the flow's returns name it: read, never edited here. -->
      <TakenFields v-if="given !== null" :heading="GIVEN.heading" :note="given.note" :lines="given.lines" />

      <OtherSettings
        :node="node"
        :form="form"
        :drawn="drawn"
        :failure-fields="failureFields"
        :stored="stored"
        :was="was"
        :version-number="versionNumber"
        :registry="registry"
        :with-added="withAdded"
        :held-models="heldModels"
        :temperature="readsTemperature"
        :was-config="wasConfig"
        :epoch="epoch"
        :ids="ids"
        @change="send"
        @invalid="flag"
      />
    </div>
    <!-- With no text to show it draws no box, so its class shows nothing. -->
    <KeptTexts
      v-if="unsent !== undefined"
      :class="restClass"
      :id="`${ids}-kept`"
      :stem="`${ids}-`"
      :part="keptPart"
      :owner="guardChosen"
      :owns="isOfGuard"
      :again="() => called"
    />

    <PanelGroup
      v-if="failureFields.length > 0"
      :id="`${ids}-failure-group`"
      :changed="failureSlot.line !== null"
      :problems="troubles.get(FAILURE_GROUP)?.length"
      v-bind="failureHead(openGroups, node, failureFields)"
    >
      <FailureSettings
        :id="failureSlot.id"
        :fields="failureFields"
        :config="config"
        :problems="problems"
        :described-by="failureSlot.changed ?? ''"
        @set="(key, value) => send((now) => withSetting(now, key, value))"
      />
      <WarnLine v-if="failureSlot.line !== null" warn :id="failureSlot.changed!">{{ failureSlot.line }}</WarnLine>
    </PanelGroup>
  </div>
</template>
