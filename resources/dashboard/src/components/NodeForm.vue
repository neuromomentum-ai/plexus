<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import { fieldWas, otherSettings, type Graph } from '../graph/edit'
import { count } from '../format'
import { fieldsOf, knowledgeNamedByAnother, namedByAnother, optionsOf, type OptionContext } from '../registry'
import { basePageOf } from '../knowledge/library'
import { knowledgeOptionLines, READ_THE_BASE } from '../knowledge/words'
import { READ_THE_SKILL, skillOptionLines } from '../skills/words'
import { skillPageOf } from '../skills/write'
import { givenLines, GIVEN, keptFields, type KeptRead } from '../startFields'
import type { Field, GraphNode, HeldBase, HeldSkill, Registry } from '../types'
import ChoiceField from './fields/ChoiceField.vue'
import EffortField from './fields/EffortField.vue'
import ArgumentsField from './fields/ArgumentsField.vue'
import CasesField from './fields/CasesField.vue'
import ConditionsField from './fields/ConditionsField.vue'
import DataField from './fields/DataField.vue'
import FieldsField from './fields/FieldsField.vue'
import JsonField from './fields/JsonField.vue'
import LongTextField from './fields/LongTextField.vue'
import NamesField from './fields/NamesField.vue'
import NumberField from './fields/NumberField.vue'
import SchemaField from './fields/SchemaField.vue'
import TextField from './fields/TextField.vue'
import ValueText from './fields/ValueText.vue'
import ToggleField from './fields/ToggleField.vue'
import TakenFields from './TakenFields.vue'
import { fieldsFrom } from './fields/inputFields'
import { casesFrom } from '../values/cases'
import { conditionsFrom } from '../values/conditions'
import { labelClass } from './fields/style'
import { inEventOrder, noneRegistered, startSource, writesEventsInOrder } from './fields/registered'
import {
  changedLine,
  effortChoice,
  effortHelp,
  fieldRows,
  givenAtOnce,
  givenOffer,
  heldPath,
  keepIfSame,
  namedTexts,
  OTHER_KEY,
  refuseOthers,
  saysNoSettings,
  valueAt,
  withField,
  withGivenInOrder,
  withGivenKept,
  withOthers,
  withValueAt,
} from './fields/values'

/**
 * A node's settings as a form: the node's problems, one field for each of its type's settings, then one JSON field for
 * the keys no field covers (or, for a type with no form, for the whole config). It changes nothing itself: every edit
 * is a whole new config in `change`.
 */
const props = defineProps<{
  node: GraphNode
  /** The flow's slug: an event trigger's fields are read from the flow's newest kept start where the registration names none. */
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
}>()

const emit = defineEmits<{
  change: [config: Record<string, unknown>]
  /** A JSON field's text is not one the config can take: `key` is the field's, or the one of the keys no field covers. */
  invalid: [key: string, invalid: boolean]
  /** Undo or Redo asked from inside a field. */
  history: [step: 'undo' | 'redo']
  /** A field ended a step of its own: nothing typed after joins the change before. */
  seal: []
}>()

const ids = useId()

const context = computed<OptionContext>(() => ({ registry: props.registry, knowledge: props.knowledge, skills: props.skills, heldSkills: props.heldSkills, heldKnowledge: props.heldKnowledge, graph: props.graph }))
const rows = computed(() => fieldRows(props.form))
const source = computed(() => startSource(props.node, props.form, props.registry))
/** What the graph's trigger starts from: the panel's own node where it is one, else the first node that starts runs. */
const start = computed(() => {
  const trigger = props.graph.nodes.find((one) => one.trigger === true)

  return source.value ?? (trigger === undefined ? null : startSource(trigger, fieldsOf(props.registry, trigger.type), props.registry))
})
/** What the newest kept start of the trigger's event names, read where its registration names none; null while read. */
const kept = ref<KeptRead | null>(null)
const keptOf = computed(() => (start.value?.kind === 'event' && start.value.named.length === 0 ? start.value.name : null))
/** The same fields, for the values a field offers: none while they are read or where they could not be. */
const keptNames = computed(() => (Array.isArray(kept.value) ? kept.value : []))

watch(
  keptOf,
  async (event) => {
    kept.value = null

    if (event === null) {
      return
    }

    const fields = await keptFields(props.slug, event)

    // An answer for an event chosen before this one is not this one's.
    if (keptOf.value === event) {
      kept.value = fields
    }
  },
  { immediate: true },
)

const given = computed(() => (source.value === null ? null : givenLines(source.value, kept.value)))
const config = computed(() => props.node.config)

const has = (object: object, key: string): boolean => Object.prototype.hasOwnProperty.call(object, key)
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
    described: [helped ? `${id}-help` : '', line === null ? '' : `${id}-changed`].filter((part) => part !== '').join(' '),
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

/** A field's help, or none when it has none. */
const helpOf = (field: Field): string | null => (field.help === undefined || field.help === '' ? null : field.help)

const slots = computed(() => new Map(props.form.map((field, index) => [field, slot(field, index)])))

// The Effort choice the model's catalog entry gives the node, and the path under which it holds its value: that key is
// left out of "Other settings" while the choice is shown.
const effort = computed(() => effortChoice(props.form, config.value, props.registry?.model_efforts))
const held = computed(() => (effort.value === null ? null : heldPath(effort.value)))
/** The config of the stored node this one was; nothing for an added node. */
const wasConfig = computed(() => (props.was === null ? null : (props.stored.nodes.find((node) => node.id === props.was)?.config ?? null)))
const noSettings = computed(() => saysNoSettings(props.node, props.form, wasConfig.value))
const effortSlot = computed(() => {
  const id = `${ids}-effort`
  const path = held.value
  const line =
    props.was === null || path === null
      ? null
      : changedLine('Effort', props.versionNumber, { set: wasConfig.value !== null && valueAt(wasConfig.value, path) !== undefined, value: wasConfig.value === null ? undefined : valueAt(wasConfig.value, path) }, valueAt(config.value, path))

  return { id, help: `${id}-help`, line, changed: line === null ? null : `${id}-changed`, described: [`${id}-help`, line === null ? '' : `${id}-changed`].filter((part) => part !== '').join(' ') }
})

// The same object for as long as the other settings say the same, so the JSON field is not given a value for nothing.
let heldOthers: Record<string, unknown> | null = null
const others = computed(() => {
  heldOthers = keepIfSame(heldOthers, props.form.length > 0 ? otherSettings(config.value, props.form, held.value) : config.value)

  return heldOthers
})
const othersField = computed<Field>(() => ({ key: OTHER_KEY, label: props.form.length > 0 ? 'Other settings' : 'Settings', kind: 'json' }))
const othersSlot = computed(() => {
  const id = `${ids}-others`
  const was = props.was === null ? null : (props.stored.nodes.find((node) => node.id === props.was)?.config ?? {})
  const line =
    was === null ? null : changedLine(othersField.value.label, props.versionNumber, { set: true, value: props.form.length > 0 ? otherSettings(was, props.form, held.value) : was }, others.value)

  return { id, line, changed: line === null ? null : `${id}-changed` }
})

// What the form itself changed is told from what changed under it (the copy was reset to the stored graph): a field
// that holds text of its own is drawn again, from the config, only for the second.
let own = false
const epoch = ref(0)

function send(config: Record<string, unknown>): void {
  own = true
  emit('change', config)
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
            : true

  return drawn ? was : { set: false, value: undefined }
}

function set(field: Field, value: unknown): void {
  const next = withField(config.value, field, writesEventsInOrder(props.node, field) ? inEventOrder(value) : value, emptiedTo(field))

  // A skill left unticked is dropped from what is given at once, in the same edit.
  // What is given at once is written in the order of the skills, so two agents set alike are one version.
  send(field.key === 'skills' ? withGivenKept(next) : isGiven(field) ? withGivenInOrder(next) : next)
}

function setOthers(value: unknown): void {
  send(withOthers(config.value, props.form, value, held.value))
}

/** The Effort choice changed: the value at its path, or nothing for Not set. */
function setEffort(value: string | undefined): void {
  if (held.value !== null) {
    send(withValueAt(config.value, held.value, value, wasConfig.value))
  }
}

const refuse = (value: unknown): string | null => refuseOthers(value, props.form, held.value)

// A JSON field that is left (another node was chosen) takes its text with it: its refusal is no more.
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

// The view a person chose for a field drawn in two ways (a list, or JSON): kept while this node stays chosen, also when
// a field is drawn again from the config.
const views = new Map<string, 'list' | 'json'>()

const row2 = 'grid grid-cols-1 gap-3 @min-[22rem]:grid-cols-2'
const row3 = 'grid grid-cols-1 gap-3 @min-[22rem]:grid-cols-3'
const note = 'm-0 text-[13px] leading-[18px]'
</script>

<template>
  <div class="@container flex min-w-0 flex-col gap-4">
    <section v-if="problems.length > 0" :aria-labelledby="`${ids}-problems`" class="flex flex-col gap-1.5 rounded-lg border border-fail-line bg-fail-tint px-3 py-2.5">
      <h3 :id="`${ids}-problems`" class="m-0 flex items-center gap-1.5 text-[13px] font-semibold leading-[18px] text-fail-ink">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="flex-none fill-none stroke-current stroke-2 [stroke-linecap:round] [stroke-linejoin:round]">
          <path d="M7 1.5l6 10.5H1z" />
          <path d="M7 5.5v3M7 10.2v.1" />
        </svg>
        {{ count(problems.length, 'problem', 'problems') }}
      </h3>
      <ul role="list" class="m-0 flex list-none flex-col gap-1 p-0 text-[13px] leading-[18px] text-fail-ink">
        <li v-for="(problem, i) in problems" :key="i" class="min-w-0 [overflow-wrap:anywhere]">{{ problem }}</li>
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
          <ChoiceField v-else-if="field.kind === 'choice'" :field="field" :value="valueOf(field.key)" :id="slots.get(field)!.id" :described-by="slots.get(field)!.described" :context="context" @update="set(field, $event)" />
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
            :chosen="views.get(field.key)"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
            @choose="views.set(field.key, $event)"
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
            :on="Array.isArray(config.on) ? config.on.filter((one): one is string => typeof one === 'string') : []"
            :source="source"
            :kept="keptNames"
            :problems="problems"
            @update="set(field, $event)"
            @invalid="flag(field.key, $event)"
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
          <!-- The input's rows, the cases, the conditions and the data say their help under their label, as the boards draw it; the arguments and a text with values, their own. -->
          <p v-if="slots.get(field)!.help !== null && field.kind !== 'fields' && field.kind !== 'cases' && field.kind !== 'conditions' && field.kind !== 'arguments' && field.kind !== 'values' && !(field.kind === 'long_text' && field.template === true)" :id="slots.get(field)!.help!" :class="[note, 'min-w-0 [overflow-wrap:anywhere] text-muted']">
            <template v-if="slots.get(field)!.none !== null">{{ slots.get(field)!.none!.before }}<code class="font-mono text-[12px] text-ink">{{ slots.get(field)!.none!.code }}</code>.</template>
            <template v-else>{{ field.help }}</template>
          </p>
          <p v-if="slots.get(field)!.line !== null" :id="slots.get(field)!.changed!" :class="[note, 'flex items-start gap-1.5 text-warn-ink']">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ slots.get(field)!.line }}</span>
          </p>
        </div>
      </div>
      <div v-if="effort !== null && row.some((field) => field.key === 'model')" class="flex min-w-0 flex-col gap-1">
        <EffortField :choice="effort" :value="valueAt(config, held!)" :id="effortSlot.id" :described-by="effortSlot.described" @update="setEffort" />
        <p :id="effortSlot.help" :class="[note, 'min-w-0 [overflow-wrap:anywhere] text-muted']">{{ effortHelp(effort) }}</p>
        <p v-if="effortSlot.line !== null" :id="effortSlot.changed!" :class="[note, 'flex items-start gap-1.5 text-warn-ink']">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ effortSlot.line }}</span>
        </p>
      </div>
    </template>

    <!-- What a run of the chosen record or event is given, as its registration or a kept start names it: read, never edited here. -->
    <TakenFields v-if="given !== null" :heading="GIVEN.heading" :note="given.note" :lines="given.lines" />

    <p v-if="noSettings" :class="[note, 'text-muted']">A trigger has no settings.</p>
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
      <p v-if="othersSlot.line !== null" :id="othersSlot.changed!" :class="[note, 'flex items-start gap-1.5 text-warn-ink']">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">{{ othersSlot.line }}</span>
      </p>
    </div>
  </div>
</template>
