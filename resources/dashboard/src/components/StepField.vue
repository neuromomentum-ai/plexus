<script setup lang="ts">
import { computed } from 'vue'
import { knowledgeNamedByAnother, namedByAnother, optionsOf, type OptionContext } from '../registry'
import { basePageOf } from '../knowledge/library'
import { knowledgeOptionLines, READ_THE_BASE } from '../knowledge/words'
import { READ_THE_SKILL, skillOptionLines } from '../skills/words'
import { skillPageOf } from '../skills/write'
import { OWN_FLOW, type ReturnsRead } from '../returns'
import type { Graph } from '../graph/edit'
import { toolDetail } from '../values/arguments'
import type { Field, GraphNode, HeldBase, HeldSkill, Registry, TypedName } from '../types'
import { toolOptionLines } from '../tools/words'
import AddModelHere from './AddModelHere.vue'
import ChoiceField from './fields/ChoiceField.vue'
import ArgumentsField from './fields/ArgumentsField.vue'
import CasesField from './fields/CasesField.vue'
import ClassesField from './fields/ClassesField.vue'
import ConditionsField from './fields/ConditionsField.vue'
import DurationField from './fields/DurationField.vue'
import FieldsField from './fields/FieldsField.vue'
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
import { ariaDescribedBy, fieldId } from './fields/ids'
import type { CalledForm } from './fields/calledForm'
import { DATA_FIELDS } from './fields/dataFields'
import { isGiven, placesProblems, problemsUnder, saysOwnHelp } from './fields/drawn'
import { problemsOf } from './fields/faults'
import { stopsOf } from './fields/classes'
import { CHAT_TRIGGER } from './fields/inputFields'
import { noneRegistered, type startSource } from './fields/registered'
import { fieldHelpClass, labelClass, noteClass } from './fields/style'
import { givenAtOnce, givenOffer } from './fields/values'
import { has, isObject, strings } from '../plain'
import { noteCodeClass } from '../style'
import FieldFaults from './FieldFaults.vue'
import ToolSaid from './ToolSaid.vue'
import WarnLine from './WarnLine.vue'

/** One field of a step's form: the control of its kind, then its problems, its help and its changed line. */
const props = defineProps<{
  field: Field
  /** The node's whole form, by which the field's place makes its ids and "Given at once" reads the skills. */
  form: Field[]
  /** The form's own id. */
  ids: string
  node: GraphNode
  slug: string
  /** What the stored node this one was has for the field's key; not set for an added node. */
  before: { set: boolean; value: unknown }
  /** The line that says how the field differs from the stored version; none where it does not. */
  line: string | null
  versionNumber: number
  heldSkills: HeldSkill[]
  heldKnowledge: HeldBase[]
  graph: Graph
  problems: string[]
  registry: Registry | null
  context: OptionContext
  /** The model's field, chosen among the models: "Add a model" stands under it. */
  isModel: boolean
  kept: TypedName[]
  called: CalledForm | null
  returned: ReturnsRead | null
  flow: string | null
  source: ReturnType<typeof startSource>
}>()

const emit = defineEmits<{
  update: [value: unknown]
  invalid: [invalid: boolean]
  history: [step: 'undo' | 'redo']
  seal: []
  modelAdded: [model: string, provider: string]
  /** The flow's returns are asked to be read again. */
  again: []
  /** The labels of the routing class renamed, and the classes renamed or removed, said before the update. */
  renamed: [moves: { from: string; to: string }[] | undefined]
  named: [moves: { from: string; to: string | null }[]]
}>()

const config = computed(() => props.node.config)
const value = computed(() => (has(config.value, props.field.key) ? config.value[props.field.key] : undefined))

/** The step's problems said under the field: those its own piece does not say, and all where an input is not drawn. */
const under = computed(() => {
  const undrawn = props.field.kind === 'given' && props.called === null

  return problemsUnder(props.field, undrawn ? undefined : value.value, props.problems)
})
const refused = computed(() => under.value.length > 0)

/** The ids that tie the field's problems, its help and its changed line to its control. */
const part = computed(() => {
  const id = fieldId(props.ids, props.form, props.field)
  const line = props.line
  const none = noneRegistered(props.field, props.registry)
  // Its help, or the sentence that none is registered to choose, stands under the field.
  const helped = (props.field.help !== undefined && props.field.help !== '') || none !== null

  return {
    id,
    problem: `${id}-problem`,
    help: helped ? `${id}-help` : null,
    changed: line === null ? null : `${id}-changed`,
    line,
    described: ariaDescribedBy(
      refused.value ? `${id}-problem` : '',
      helped ? `${id}-help` : '',
      line === null ? '' : `${id}-changed`,
    ) ?? '',
    none,
  }
})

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

const chosenTool = computed(() => toolDetail(props.registry, value.value))
/** What stands under a tool's tick, ticked or not. */
const toolLines = (name: string) => toolOptionLines(toolDetail(props.registry, name))

const skillsField = computed(() => props.form.find((field) => field.key === 'skills' && field.kind === 'names' && field.options === 'skills'))
const ticked = computed(() =>
  givenOffer(config.value, skillsField.value === undefined ? [] : optionsOf(skillsField.value, props.context)),
)
// A skill named `new` has no page: its address is the form of a new skill, so it is not linked.
const skillPage = (name: string) => skillPageOf(name)

/** A flow trigger's choice of a flow, where the flow chosen is the one the trigger starts. */
const choosesOwn = (field: Field): boolean =>
  props.node.type === 'trigger.flow' && field.options === 'flows' && value.value === props.slug
/** A field's help, or none when it has none; under a flow trigger's choice of its own flow, what that does. */
const helpOf = (field: Field): string | null => (choosesOwn(field) ? OWN_FLOW : field.help === undefined || field.help === '' ? null : field.help)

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
const taken = computed(() =>
  (props.context.graph.edges ?? []).filter((edge) => edge.from === props.node.id).map((edge) => edge.port),
)
/** The node's stops, read as the server reads them. */
const stops = computed(() => stopsOf(config.value.stops))
/** The only class, said in the route's place, where the stored `route` is absent or names it. */
const onlyClass = (field: Field): string | null => {
  const names = optionsOf(field, props.context)
  const only = names.length === 1 ? names[0]!.value : null

  return only !== null && (config.value.route === undefined || config.value.route === only) ? only : null
}
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <TextField v-if="field.kind === 'text'" :field="field" :value="value" :id="part.id" :described-by="part.described" :refused="refused" @update="emit('update', $event)" />
    <ValueText
      v-else-if="field.kind === 'long_text' && field.template === true"
      :field="field"
      :value="value"
      :unstored="!before.set"
      :id="part.id"
      :described-by="part.described"
      :node-id="node.id"
      :help="helpOf(field)"
      :changed="part.line"
      :graph="graph"
      :problems="problems"
      :fault="problemsOf(problems, field.key, true)"
      :kept="kept"
      @update="emit('update', $event)"
      @history="emit('history', $event)"
      @seal="emit('seal')"
    />
    <LongTextField
      v-else-if="field.kind === 'long_text'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :refused="refused"
      :node-id="node.id"
      :help="helpOf(field)"
      :changed="part.line"
      @update="emit('update', $event)"
    />
    <NumberField
      v-else-if="field.kind === 'number'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :refused="refused"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    />
    <div v-else-if="field.kind === 'choice' && field.options === 'classes' && onlyClass(field) !== null" class="flex min-w-0 flex-col gap-1">
      <span :class="labelClass">{{ field.label }}</span>
      <p :id="part.id" tabindex="-1" :class="[noteClass, 'text-ink']"><code class="font-mono text-[13px]">{{ onlyClass(field) }}</code>, its only class.</p>
    </div>
    <ChoiceField v-else-if="isModel" :field="field" :value="value" :id="part.id" :described-by="part.described" :refused="refused" :context="context" @update="emit('update', $event)" />
    <ChoiceField
      v-else-if="field.kind === 'choice'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :refused="refused"
      :context="context"
      :none="field.options === 'classes' ? 'Choose a class' : undefined"
      @update="emit('update', $event)"
    />
    <NamesField
      v-else-if="isGiven(field)"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :context="context"
      :offer="ticked"
      none="No skill is ticked above."
      code
      @update="emit('update', $event)"
    />
    <NamesField
      v-else-if="field.kind === 'names' && field.options === 'tools'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :context="context"
      :lines="toolLines"
      code
      @update="emit('update', $event)"
    />
    <NamesField
      v-else-if="field.kind === 'names' && field.options === 'skills'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :context="context"
      :lines="skillLines"
      :link-to="skillPage"
      :link-text="READ_THE_SKILL"
      code
      @update="emit('update', $event)"
    />
    <NamesField
      v-else-if="field.kind === 'names' && field.options === 'knowledge'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :context="context"
      :lines="knowledgeLines"
      :link-to="basePageOf"
      :link-text="READ_THE_BASE"
      code
      @update="emit('update', $event)"
    />
    <NamesField v-else-if="field.kind === 'names'" :field="field" :value="value" :id="part.id" :described-by="part.described" :context="context" @update="emit('update', $event)" />
    <ToggleField v-else-if="field.kind === 'toggle'" :field="field" :value="value" :id="part.id" :described-by="part.described" :refused="refused" @update="emit('update', $event)" />
    <SchemaField
      v-else-if="field.kind === 'schema'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :node-id="node.id"
      :help="helpOf(field)"
      :changed="part.line"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    ><FieldFaults :id="part.problem" :lines="under" /></SchemaField>
    <FieldsField
      v-else-if="field.kind === 'fields'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :node-id="node.id"
      :help="helpOf(field)"
      :changed="part.line"
      :chat="node.type === CHAT_TRIGGER"
      :problems="problems"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    />
    <CasesField
      v-else-if="field.kind === 'cases'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :node-id="node.id"
      :help="helpOf(field)"
      :changed="part.line"
      :graph="graph"
      :problems="problems"
      :kept="kept"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    />
    <ArgumentsField
      v-else-if="field.kind === 'arguments'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :node-id="node.id"
      :changed="part.line"
      :graph="graph"
      :registry="registry"
      :problems="problems"
      :tool="typeof config.tool === 'string' ? config.tool : null"
      :kept="kept"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
      @history="emit('history', $event)"
      @seal="emit('seal')"
    />
    <component
      :is="DATA_FIELDS[field.kind]"
      v-else-if="DATA_FIELDS[field.kind] !== undefined"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :node-id="node.id"
      :help="helpOf(field)"
      :changed="part.line"
      :graph="graph"
      :problems="problems"
      :kept="kept"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
      @history="emit('history', $event)"
      @seal="emit('seal')"
    />
    <ConditionsField
      v-else-if="field.kind === 'conditions'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :help="helpOf(field)"
      :trigger="node.type"
      :on="strings(config.on)"
      :source="source"
      :kept="kept"
      :problems="problems"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    />
    <ReturnsField
      v-else-if="field.kind === 'returns'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :help="helpOf(field)"
      :read="returned"
      :chosen="flow !== null"
      :on="strings(config.on)"
      :problems="problems"
      @update="emit('update', $event)"
      @again="emit('again')"
    ><FieldFaults :id="part.problem" :lines="under" /></ReturnsField>
    <ListField v-else-if="field.kind === 'list'" :field="field" :value="value" :id="part.id" :described-by="part.described" @update="emit('update', $event)" />
    <DurationField
      v-else-if="field.kind === 'duration'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :refused="refused"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    />
    <PatternField v-else-if="field.kind === 'pattern'" :field="field" :value="value" :id="part.id" :described-by="part.described" :refused="refused" @update="emit('update', $event)" />
    <NodeField v-else-if="field.kind === 'node'" :field="field" :value="value" :id="part.id" :described-by="part.described" :refused="refused" :context="context" @update="emit('update', $event)" />
    <PortField
      v-else-if="field.kind === 'port'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :refused="refused"
      :context="context"
      :siblings="config"
      @update="emit('update', $event)"
    />
    <GroupField
      v-else-if="field.kind === 'group'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :context="context"
      :node-id="node.id"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    />
    <RowsField
      v-else-if="field.kind === 'rows'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :context="context"
      :node-id="node.id"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    />
    <ClassesField
      v-else-if="field.kind === 'classes'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :help="helpOf(field)"
      :stops="stops"
      :route="routing"
      :taken="taken"
      :was="before.value"
      @renamed="emit('renamed', $event.class === routing ? $event.moves : undefined)"
      @named="emit('named', $event)"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    ><FieldFaults :id="part.problem" :lines="under" /></ClassesField>
    <GivenField
      v-else-if="field.kind === 'given'"
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :node="node"
      :called="called"
      :graph="graph"
      :problems="problems"
      :kept="kept"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
      @history="emit('history', $event)"
      @seal="emit('seal')"
    ><FieldFaults :id="part.problem" :lines="under" /></GivenField>
    <JsonField
      v-else
      :field="field"
      :value="value"
      :id="part.id"
      :described-by="part.described"
      :node-id="node.id"
      :help="helpOf(field)"
      :changed="part.line"
      @update="emit('update', $event)"
      @invalid="emit('invalid', $event)"
    />
    <FieldFaults v-if="!placesProblems(field)" :id="part.problem" :lines="under" />
    <AddModelHere v-if="isModel" :registry="registry" @added="(model: string, provider: string) => emit('modelAdded', model, provider)" />
    <p v-if="part.help !== null && !saysOwnHelp(field)" :id="part.help!" :class="fieldHelpClass">
      <template v-if="part.none !== null">{{ part.none!.before }}<code :class="noteCodeClass">{{ part.none!.code }}</code>.</template>
      <template v-else>{{ helpOf(field) }}</template>
    </p>
    <ToolSaid v-if="field.kind === 'choice' && field.options === 'tools' && chosenTool !== null" :tool="chosenTool" />
    <WarnLine v-if="part.line !== null" warn :id="part.changed!">{{ part.line }}</WarnLine>
  </div>
</template>
