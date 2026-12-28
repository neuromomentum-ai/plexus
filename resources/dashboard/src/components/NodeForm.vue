<script setup lang="ts">
import { ariaDescribedBy } from './fields/ids'
import { computed, nextTick, onBeforeUnmount, ref, toRef, useId, watch, type Ref } from 'vue'
import { fieldWas, otherSettings, withoutAt, withSetting, type Graph } from '../graph/edit'
import { count, pathWords } from '../format'
import { failureFieldsOf, fieldsOf, knowledgeNamedByAnother, namedByAnother, optionsOf, type OptionContext } from '../registry'
import { basePageOf } from '../knowledge/library'
import { knowledgeOptionLines, READ_THE_BASE } from '../knowledge/words'
import { READ_THE_SKILL, skillOptionLines } from '../skills/words'
import { skillPageOf } from '../skills/write'
import { OWN_FLOW, useReturns, type HeldReturns } from '../returns'
import { givenLines, GIVEN, useKeptOf } from '../startFields'
import { SUBFLOW } from '../graph/calls'
import { inEventOrder } from '../graph/shape'
import type { Field, GraphNode, HeldBase, HeldSkill, NodeCall, Registry } from '../types'
import ChoiceField from './fields/ChoiceField.vue'
import ModelSettings from './fields/ModelSettings.vue'
import AddModelHere from './AddModelHere.vue'
import { useAddedModels } from './fields/addedModels'
import ArgumentsField from './fields/ArgumentsField.vue'
import CasesField from './fields/CasesField.vue'
import { fieldsSaid, useCalledForm } from './fields/calledForm'
import { changesOf, type Change } from './fields/changes'
import ClassesField from './fields/ClassesField.vue'
import ConditionsField from './fields/ConditionsField.vue'
import DataField from './fields/DataField.vue'
import DurationField from './fields/DurationField.vue'
import FieldsField from './fields/FieldsField.vue'
import FailureSettings from './FailureSettings.vue'
import GivenField from './fields/GivenField.vue'
import GroupField from './fields/GroupField.vue'
import JsonField from './fields/JsonField.vue'
import ListField from './fields/ListField.vue'
import LongTextField from './fields/LongTextField.vue'
import NamesField from './fields/NamesField.vue'
import NodeField from './fields/NodeField.vue'
import NumberField from './fields/NumberField.vue'
import PatternField from './fields/PatternField.vue'
import PortField from './fields/PortField.vue'
import ReturnsField from './fields/ReturnsField.vue'
import RowsField from './fields/RowsField.vue'
import SchemaField from './fields/SchemaField.vue'
import TextField from './fields/TextField.vue'
import ValueText from './fields/ValueText.vue'
import ToggleField from './fields/ToggleField.vue'
import CalledVersion from './CalledVersion.vue'
import TriangleMark from './TriangleMark.vue'
import TakenFields from './TakenFields.vue'
import GuardOptions from './GuardOptions.vue'
import AlsoStored from './fields/AlsoStored.vue'
import { fieldsFrom } from './fields/inputFields'
import { casesFrom } from '../values/cases'
import { conditionsFrom } from '../values/conditions'
import { labelClass } from './fields/style'
import { partOfNode, type Part } from './fields/keptText'
import { modelTakesTemperature } from './fields/model'
import { fieldAt, nodePath, pagePath, provideUnsent, type Unsent } from './fields/unsent'
import { chosenFlow, noneRegistered, startSource } from './fields/registered'
import {
  ALSO_STORED,
  alsoStored,
  changedLine,
  drawsStored,
  drawsModelBlock,
  effortChoice,
  FAILURE_LABEL,
  fieldRows,
  givenAtOnce,
  givenOffer,
  groupFrom,
  heldPath,
  keepIfSame,
  MODEL_BLOCK,
  namedTexts,
  OTHER_KEY,
  othersLabel,
  refuseOthers,
  saysNoSettings,
  takesTemperature,
  valueAt,
  withField,
  withGivenInOrder,
  withGivenKept,
  withOthers,
} from './fields/values'
import { has, isObject, strings } from '../plain'
import KeptTexts from './KeptTexts.vue'
import WarnLine from './WarnLine.vue'
import { noteCodeClass, wrapClass } from '../style'

/**
 * A node's settings as a form: the node's problems, one field for each of its type's settings (a guard's options under
 * its guard), then what no field draws: on a type of the package a list of it, read only, on an application's a JSON field
 * (for a type with no form, the whole config). It changes nothing itself: every edit is a whole new config in `change`.
 */
const props = defineProps<{
  node: GraphNode
  /** The flow's slug: an event trigger's fields are read from the flow's newest kept start where the registration names none, and a flow trigger may name the flow itself. */
  slug: string
  form: Field[]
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
  const path = pagePath(ids)(id).replace(/^field-(\d+)/, (slotted: string, index: string) => props.form[Number(index)]?.key ?? slotted)

  return nodePath(props.node.id, path.replace(/^guard-options--field-/, ''))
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
const rows = computed(() => fieldRows(props.form))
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

const valueOf = (key: string): unknown => (has(config.value, key) ? config.value[key] : undefined)
/** What the stored node this one was has for the key; nothing for an added node. */
const wasOf = (key: string): { set: boolean; value: unknown } => (props.was === null ? { set: false, value: undefined } : fieldWas(props.stored, props.was, key))

/** The field an index of the form stands for, with the ids that tie its help and its changed line to its control. */
function slot(field: Field, index: number): { id: string; help: string | null; changed: string | null; line: string | null; described: string; none: ReturnType<typeof noneRegistered> } {
  const id = `${ids}-field-${index}`
  const line = props.was === null ? null : changedLine(field.label, props.versionNumber, wasOf(field.key), valueOf(field.key))
  const none = noneRegistered(field, props.registry)
  // Its help, or the sentence that none is registered to choose, stands under the field.
  const helped = (field.help !== undefined && field.help !== '') || none !== null

  return {
    id,
    help: helped ? `${id}-help` : null,
    changed: line === null ? null : `${id}-changed`,
    line,
    described: ariaDescribedBy(helped ? `${id}-help` : '', line === null ? '' : `${id}-changed`) ?? '',
    none,
  }
}

/**
 * What stands under a skill's tick: what the library's skill brings, or its line when it is not ticked, and of the
 * copy the version holds, that it has changed in the library since or that the library lacks it, and whether a save
 * keeps it: unticked here, it does while another node of the graph as edited names it.
 */
const skillLines = (name: string, ticked: boolean) =>
  skillOptionLines({
    ticked,
    library: props.registry?.skills.find((skill) => skill.name === name) ?? null,
    held: props.heldSkills.find((skill) => skill.name === name) ?? null,
    number: props.versionNumber,
    namedElsewhere: namedByAnother(props.graph.nodes, props.node.id, name),
    givenAtOnce: givenAtOnce(config.value).includes(name),
  })

/**
 * What stands under a knowledge base's tick: what the version holds of it, or what a save would take of the
 * library's, and of a copy of the library's that a save would leave out (unticked here and named by no other node of
 * the graph as edited, as the skills' are) that it does.
 */
const knowledgeLines = (name: string, ticked: boolean) =>
  knowledgeOptionLines({
    held: props.heldKnowledge.find((base) => base.name === name) ?? null,
    offered: props.registry?.knowledge?.find((base) => base.name === name) ?? null,
    number: props.versionNumber,
    ticked,
    namedElsewhere: knowledgeNamedByAnother(props.graph.nodes, props.node.id, name),
  })

// "Given at once" offers the skills ticked under "Skills", in the order that list shows them, and nothing else: it is
// told apart by its key.
const isGiven = (field: Field): boolean => field.kind === 'names' && field.key === 'preload' && field.options === 'skills'
const skillsField = computed(() => props.form.find((field) => field.key === 'skills' && field.kind === 'names' && field.options === 'skills'))
const ticked = computed(() => givenOffer(config.value, skillsField.value === undefined ? [] : optionsOf(skillsField.value, context.value)))
// A skill named `new` has no page: its address is the form of a new skill, so it is not linked.
const skillPage = (name: string) => skillPageOf(name)

/** A flow trigger's choice of a flow, where the flow chosen is the one the trigger starts. */
const choosesOwn = (field: Field): boolean => props.node.type === 'trigger.flow' && field.options === 'flows' && valueOf(field.key) === props.slug
/** A field's help, or none when it has none; under a flow trigger's choice of its own flow, what that does. */
const helpOf = (field: Field): string | null => (choosesOwn(field) ? OWN_FLOW : field.help === undefined || field.help === '' ? null : field.help)

const slots = computed(() => new Map(props.form.map((field, index) => [field, slot(field, index)])))

// The Effort choice the model's catalog entry gives the node, and the path under which it holds its value: that key is
// left out of "Other settings" while the choice is shown.
const effort = computed(() => effortChoice(props.form, config.value, props.registry?.model_efforts))
const held = computed(() => (effort.value === null ? null : heldPath(effort.value)))
/** The config of the stored node this one was; nothing for an added node. */
const wasConfig = computed(() => (props.was === null ? null : (props.stored.nodes.find((node) => node.id === props.was)?.config ?? null)))
const noSettings = computed(() => saysNoSettings(props.node, props.form, wasConfig.value))

/** The model's field, chosen among the models: "Add a model" stands under it. */
const modelField = computed(() => props.form.find((field) => field.key === 'model' && field.kind === 'choice' && field.options === 'models') ?? null)
const blockDrawn = computed(() => drawsModelBlock(props.form))
const readsTemperature = computed(() => takesTemperature(props.node.type, props.form))
/** The block stands after the last row that holds one of the model's own fields. */
const MODEL_KEYS = ['model', 'provider', 'max_tokens', 'timeout']
/** The key the block's fault is flagged by: it is no field's key. */
const MODEL_SETTINGS_KEY = '\u0000model'
const blockAfter = computed(() => rows.value.reduce((last, row, at) => (row.some((field) => MODEL_KEYS.includes(field.key)) ? at : last), -1))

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
const guard = computed(() => (props.node.type === 'guard' ? (props.registry?.guard_details?.find((detail) => detail.name === config.value.use) ?? null) : null))
const ownKeys = computed(() => drawn.value.map((field) => field.key))
const guardAfter = computed(() => (guard.value === null ? -1 : rows.value.length - 1))
/** The key the guard's options are flagged by: it is no field's key. */
const GUARD_OPTIONS_KEY = '\u0000guard'

/** A model added beside the choice that the registry does not list yet: what it takes of a temperature is not known. */
const heldModel = computed(() => heldModels.value.some((one) => one.model === config.value.model))
/** What the node stores that no field draws, on a type of the package; null on an application's, which keeps its JSON field. */
const also = computed(() => {
  const listed = alsoStored(config.value, drawn.value, withAdded.value, props.node.type)

  return listed === null || !heldModel.value ? listed : { ...listed, temperature: listed.temperature.map((entry) => ({ path: entry.path, value: entry.value })) }
})
const alsoGroups = computed(() =>
  also.value === null
    ? []
    : [
        { help: ALSO_STORED.nodeHelp, entries: also.value.node },
        { help: ALSO_STORED.optionsHelp, entries: also.value.options },
      ],
)
/** The model's block draws a Temperature field, whose own line says a temperature removed. */
const blockSaysTemperature = computed(() => {
  const model = config.value.model

  return readsTemperature.value && typeof model === 'string' && modelTakesTemperature(model, withAdded.value)
})

/**
 * What the version shown holds that is listed by the guard and the model chosen now and is gone, each said as it stands
 * in that version.
 */
const alsoRemoved = computed(() => {
  const stored = wasConfig.value
  const chosen = (key: string): boolean => ['use', 'model', 'provider'].includes(key)
  const read = stored === null ? null : Object.fromEntries([...Object.entries(stored).filter(([key]) => !chosen(key)), ...Object.entries(config.value).filter(([key]) => chosen(key))])
  const was = read === null ? null : alsoStored(read, drawn.value, withAdded.value, props.node.type)

  return was === null
    ? []
    : [...(blockSaysTemperature.value ? [] : was.temperature), ...was.node, ...was.options]
        .filter((entry) => valueAt(config.value, entry.path) === undefined)
        .map((entry) => changedLine(pathWords(entry.path), props.versionNumber, { set: true, value: entry.value }, undefined, true))
        .filter((line): line is string => line !== null)
})

const alsoBox = ref<HTMLElement | null>(null)

/** A key no field draws taken out, with each object it leaves empty; after the last, the focus goes to the last line of what was removed. */
function removeStored(path: string[]): void {
  const last = also.value !== null && also.value.temperature.length + also.value.node.length + also.value.options.length === 1

  send((now) => withoutAt(now, path))
  if (last) {
    void nextTick(() => [...(alsoBox.value?.querySelectorAll<HTMLElement>(':scope > p') ?? [])].at(-1)?.focus())
  }
}

// The same object for as long as the other settings say the same, so the JSON field is not given a value for nothing.
let heldOthers: Record<string, unknown> | null = null
const others = computed(() => {
  heldOthers = keepIfSame(heldOthers, otherSettings(config.value, drawn.value, held.value))

  return heldOthers
})
const othersField = computed<Field>(() => ({ key: OTHER_KEY, label: othersLabel(props.form), kind: 'json' }))
const othersSlot = computed(() => {
  const id = `${ids}-others`
  const was = props.was === null ? null : (props.stored.nodes.find((node) => node.id === props.was)?.config ?? {})
  const line =
    was === null ? null : changedLine(othersField.value.label, props.versionNumber, { set: true, value: otherSettings(was, drawn.value, held.value) }, others.value)

  return { id, line, changed: line === null ? null : `${id}-changed` }
})

/** The settings of a failed step the config holds, as one object, by which the group is told changed. */
const failureSettingsOf = (config: Record<string, unknown>): Record<string, unknown> => Object.fromEntries(failureFields.value.filter((field) => has(config, field.key)).map((field) => [field.key, config[field.key]]))
const failureSlot = computed(() => {
  const line = wasConfig.value === null ? null : changedLine(FAILURE_LABEL, props.versionNumber, { set: true, value: failureSettingsOf(wasConfig.value) }, failureSettingsOf(config.value))

  return { id: `${ids}-failure`, line, changed: line === null ? null : `${ids}-failure-changed` }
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

  const drawn =
    field.kind === 'fields'
      ? fieldsFrom(was.value) !== null
      : field.kind === 'cases'
        ? was.value === undefined || casesFrom(was.value) !== null
        : field.kind === 'conditions'
          ? was.value === undefined || conditionsFrom(was.value) !== null
          : field.kind === 'arguments' || field.kind === 'values'
            ? was.value === undefined || namedTexts(was.value) !== null
            : field.kind === 'given'
              ? groupFrom(was.value) !== null
              : drawsStored(field.kind, was.value)

  return drawn ? was : { set: false, value: undefined }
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

/** The class whose labels are the node's ports, as the server reads it: the stored `route`, else the only class. */
const routing = computed((): string | null => {
  if (has(config.value, 'route')) {
    return typeof config.value.route === 'string' ? config.value.route : null
  }

  const classes = config.value.classes
  const names = isObject(classes) ? Object.keys(classes) : []

  return names.length === 1 ? names[0]! : null
})
/** The ports the node's edges leave by, as the canvas holds them. */
const taken = computed(() => (context.value.graph.edges ?? []).filter((edge) => edge.from === props.node.id).map((edge) => edge.port))
/** The node's stops, read as the server reads them. */
const stops = computed(() => (Array.isArray(config.value.stops) ? ['refused', 'cut'].filter((stop) => (config.value.stops as unknown[]).includes(stop)) : []))
/** The only class, said in the route's place, where the stored `route` is absent or names it. */
const onlyClass = (field: Field): string | null => {
  const names = optionsOf(field, context.value)
  const only = names.length === 1 ? names[0]!.value : null

  return only !== null && (config.value.route === undefined || config.value.route === only) ? only : null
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

function setOthers(value: unknown): void {
  send((now) => withOthers(now, drawn.value, value, held.value))
}

const refuse = (value: unknown): string | null => refuseOthers(value, props.form, held.value, failureFields.value)

// The keys said invalid, taken back as the form goes: the page holds the boxes' texts apart from these.
const unparsed = new Set<string>()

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
const note = 'm-0 text-[13px] leading-[18px]'
</script>

<template>
  <div class="@container flex min-w-0 flex-col gap-4">
    <section v-if="problems.length > 0" :aria-labelledby="`${ids}-problems`" class="flex flex-col gap-1.5 rounded-lg border border-fail-line bg-fail-tint px-3 py-2.5">
      <h3 :id="`${ids}-problems`" class="m-0 flex items-center gap-1.5 text-[13px] font-semibold leading-[18px] text-fail-ink">
        <TriangleMark :size="14" :drawing="14" split class="flex-none fill-none stroke-current stroke-2 [stroke-linecap:round] [stroke-linejoin:round]" />
        {{ count(problems.length, 'problem') }}
      </h3>
      <ul role="list" class="m-0 flex list-none flex-col gap-1 p-0 text-[13px] leading-[18px] text-fail-ink">
        <li v-for="(problem, i) in problems" :key="i" :class="wrapClass">{{ problem }}</li>
      </ul>
    </section>

    <template v-for="(row, r) in rows" :key="`${epoch}-${r}`">
      <div :class="row.length === 2 ? row2 : row.length === 3 ? row3 : 'flex min-w-0 flex-col'">
        <div v-for="field in row" :key="field.key" class="flex min-w-0 flex-col gap-1">
          <TextField v-if="field.kind === 'text'" :field="field" :value="valueOf(field.key)" :id="slots.get(field)!.id" :described-by="slots.get(field)!.described" @update="set(field, $event)" />
          <ValueText
            v-else-if="field.kind === 'long_text' && field.template === true"
            :field="field"
            :value="valueOf(field.key)"
            :unstored="!wasOf(field.key).set"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :node-id="node.id"
            :help="helpOf(field)"
            :changed="slots.get(field)!.line"
            :graph="graph"
            :problems="problems"
            :kept="keptNames"
            @update="set(field, $event)"
            @history="emit('history', $event)"
            @seal="emit('seal')"
          />
          <LongTextField
            v-else-if="field.kind === 'long_text'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :node-id="node.id"
            :help="helpOf(field)"
            :changed="slots.get(field)!.line"
            @update="set(field, $event)"
          />
          <NumberField
            v-else-if="field.kind === 'number'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <div v-else-if="field.kind === 'choice' && field.options === 'classes' && onlyClass(field) !== null" class="flex min-w-0 flex-col gap-1">
            <span :class="labelClass">{{ field.label }}</span>
            <p :id="slots.get(field)!.id" :class="[wrapClass, note, 'text-ink']"><code class="font-mono text-[13px]">{{ onlyClass(field) }}</code>, its only class.</p>
          </div>
          <ChoiceField v-else-if="field === modelField" :field="field" :value="valueOf(field.key)" :id="slots.get(field)!.id" :described-by="slots.get(field)!.described" :context="context" @update="setModel(field, $event)" />
          <ChoiceField
            v-else-if="field.kind === 'choice'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :context="context"
            :none="field.options === 'classes' ? 'Choose a class' : undefined"
            @update="set(field, $event)"
          />
          <NamesField
            v-else-if="isGiven(field)"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :context="context"
            :offer="ticked"
            none="No skill is ticked above."
            code
            @update="set(field, $event)"
          />
          <NamesField
            v-else-if="field.kind === 'names' && field.options === 'skills'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :context="context"
            :lines="skillLines"
            :link-to="skillPage"
            :link-text="READ_THE_SKILL"
            code
            @update="set(field, $event)"
          />
          <NamesField
            v-else-if="field.kind === 'names' && field.options === 'knowledge'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :context="context"
            :lines="knowledgeLines"
            :link-to="basePageOf"
            :link-text="READ_THE_BASE"
            code
            @update="set(field, $event)"
          />
          <NamesField v-else-if="field.kind === 'names'" :field="field" :value="valueOf(field.key)" :id="slots.get(field)!.id" :described-by="slots.get(field)!.described" :context="context" @update="set(field, $event)" />
          <ToggleField v-else-if="field.kind === 'toggle'" :field="field" :value="valueOf(field.key)" :id="slots.get(field)!.id" :described-by="slots.get(field)!.described" @update="set(field, $event)" />
          <SchemaField
            v-else-if="field.kind === 'schema'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :node-id="node.id"
            :help="helpOf(field)"
            :changed="slots.get(field)!.line"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <FieldsField
            v-else-if="field.kind === 'fields'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :node-id="node.id"
            :help="helpOf(field)"
            :changed="slots.get(field)!.line"
            :chat="node.type === 'trigger.chat'"
            :sentences="problems.filter((problem) => problem.startsWith(`${field.key} `) || problem.startsWith(`${field.key}.`))"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <CasesField
            v-else-if="field.kind === 'cases'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :node-id="node.id"
            :help="helpOf(field)"
            :changed="slots.get(field)!.line"
            :graph="graph"
            :problems="problems"
            :kept="keptNames"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <ArgumentsField
            v-else-if="field.kind === 'arguments'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :node-id="node.id"
            :changed="slots.get(field)!.line"
            :graph="graph"
            :registry="registry"
            :problems="problems"
            :tool="typeof config.tool === 'string' ? config.tool : null"
            :kept="keptNames"
            @update="set(field, $event)"
            @history="emit('history', $event)"
            @seal="emit('seal')"
          />
          <DataField
            v-else-if="field.kind === 'values'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :node-id="node.id"
            :help="helpOf(field)"
            :changed="slots.get(field)!.line"
            :graph="graph"
            :problems="problems"
            :kept="keptNames"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
            @history="emit('history', $event)"
            @seal="emit('seal')"
          />
          <ConditionsField
            v-else-if="field.kind === 'conditions'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :help="helpOf(field)"
            :trigger="node.type"
            :on="strings(config.on)"
            :source="source"
            :kept="keptNames"
            :problems="problems"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <ReturnsField
            v-else-if="field.kind === 'returns'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :help="helpOf(field)"
            :read="returned"
            :chosen="flow !== null"
            :on="strings(config.on)"
            :problems="problems"
            @update="set(field, $event)"
            @again="readReturnsAgain"
          />
          <ListField v-else-if="field.kind === 'list'" :field="field" :value="valueOf(field.key)" :id="slots.get(field)!.id" :described-by="slots.get(field)!.described" @update="set(field, $event)" />
          <DurationField
            v-else-if="field.kind === 'duration'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <PatternField v-else-if="field.kind === 'pattern'" :field="field" :value="valueOf(field.key)" :id="slots.get(field)!.id" :described-by="slots.get(field)!.described" @update="set(field, $event)" />
          <NodeField v-else-if="field.kind === 'node'" :field="field" :value="valueOf(field.key)" :id="slots.get(field)!.id" :described-by="slots.get(field)!.described" :context="context" @update="set(field, $event)" />
          <PortField
            v-else-if="field.kind === 'port'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :context="context"
            :siblings="config"
            @update="set(field, $event)"
          />
          <GroupField
            v-else-if="field.kind === 'group'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :context="context"
            :node-id="node.id"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <RowsField
            v-else-if="field.kind === 'rows'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :context="context"
            :node-id="node.id"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <ClassesField
            v-else-if="field.kind === 'classes'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :help="helpOf(field)"
            :stops="stops"
            :route="routing"
            :taken="taken"
            :was="wasOf(field.key).value"
            @renamed="heldPorts = $event.class === routing ? $event.moves : undefined"
            @named="heldNamed = $event"
            @update="setClasses(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <GivenField
            v-else-if="field.kind === 'given'"
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :node="node"
            :called="called"
            :graph="graph"
            :problems="problems"
            :kept="keptNames"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
            @history="emit('history', $event)"
            @seal="emit('seal')"
          />
          <JsonField
            v-else
            :field="field"
            :value="valueOf(field.key)"
            :id="slots.get(field)!.id"
            :described-by="slots.get(field)!.described"
            :node-id="node.id"
            :help="helpOf(field)"
            :changed="slots.get(field)!.line"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
          />
          <AddModelHere v-if="field === modelField" :registry="registry" @added="(model: string, provider: string) => modelAdded(field, model, provider)" />
          <!-- The input's rows, the cases, the conditions, the data and the classes say their help under their label; the arguments, a text with values, the fields a flow returns and what a called run is given, their own. -->
          <p v-if="slots.get(field)!.help !== null && field.kind !== 'fields' && field.kind !== 'schema' && field.kind !== 'cases' && field.kind !== 'conditions' && field.kind !== 'arguments' && field.kind !== 'values' && field.kind !== 'classes' && field.kind !== 'returns' && field.kind !== 'given' && !(field.kind === 'long_text' && field.template === true)" :id="slots.get(field)!.help!" :class="[wrapClass, note, 'text-muted']">
            <template v-if="slots.get(field)!.none !== null">{{ slots.get(field)!.none!.before }}<code :class="noteCodeClass">{{ slots.get(field)!.none!.code }}</code>.</template>
            <template v-else>{{ helpOf(field) }}</template>
          </p>
          <!-- With no version of the called flow known, its input is not drawn, and no line stands under it. -->
          <WarnLine v-if="slots.get(field)!.line !== null && (field.kind !== 'given' || called !== null)" warn :id="slots.get(field)!.changed!">{{ slots.get(field)!.line }}</WarnLine>
        </div>
      </div>
      <CalledVersion v-if="node.type === SUBFLOW && row.some((field) => field.key === 'flow')" :call="call" :checked="callChecked" />
      <ModelSettings
        v-if="blockDrawn && r === blockAfter"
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
      />
      <GuardOptions
        v-if="r === guardAfter"
        :config="config"
        :problems="problems"
        :own="ownKeys"
        :registry="registry"
        :context="context"
        :stored="wasConfig"
        :version-number="versionNumber"
        :id="`${ids}-guard-options`"
        :node-id="node.id"
        @update="send"
        @invalid="flag(GUARD_OPTIONS_KEY, $event)"
      />
    </template>

    <!-- What a run of the chosen record, event, mailbox or flow is given, as its registration, a kept start or the flow's returns name it: read, never edited here. -->
    <TakenFields v-if="given !== null" :heading="GIVEN.heading" :note="given.note" :lines="given.lines" />

    <p v-if="noSettings" :class="[note, 'text-muted']">A trigger has no settings.</p>
    <template v-else-if="also !== null">
      <div v-if="also.temperature.length + also.node.length + also.options.length + alsoRemoved.length > 0" ref="alsoBox" class="flex min-w-0 flex-col gap-1">
        <AlsoStored :id="`${ids}-also`" :label="ALSO_STORED.label" :help="null" :entries="also.temperature" :more="alsoGroups" @remove="removeStored" />
        <WarnLine v-for="line in alsoRemoved" :key="line" tabindex="-1" warn>{{ line }}</WarnLine>
      </div>
    </template>
    <div v-else class="flex min-w-0 flex-col gap-1">
      <JsonField
        :key="epoch"
        :field="othersField"
        :value="others"
        :id="othersSlot.id"
        :described-by="othersSlot.changed ?? ''"
        :node-id="node.id"
        :help="null"
        :changed="othersSlot.line"
        :refuse="refuse"
        @update="setOthers"
        @invalid="flag(OTHER_KEY, $event)"
      />
      <WarnLine v-if="othersSlot.line !== null" warn :id="othersSlot.changed!">{{ othersSlot.line }}</WarnLine>
    </div>

    <div v-if="failureFields.length > 0" class="flex min-w-0 flex-col gap-1">
      <FailureSettings :id="failureSlot.id" :fields="failureFields" :config="config" :described-by="failureSlot.changed ?? ''" @set="(key, value) => send((now) => withSetting(now, key, value))" />
      <WarnLine v-if="failureSlot.line !== null" warn :id="failureSlot.changed!">{{ failureSlot.line }}</WarnLine>
    </div>

    <KeptTexts v-if="unsent !== undefined" :id="`${ids}-kept`" :stem="`${ids}-`" :part="keptPart" :owner="guardChosen" :owns="isOfGuard" :again="() => called" />
  </div>
</template>
