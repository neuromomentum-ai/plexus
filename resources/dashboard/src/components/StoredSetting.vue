<script setup lang="ts">
import { computed } from 'vue'
import type { SettingRow } from '../canvas'
import { basePageOf } from '../knowledge/library'
import { READ_THE_BASE, storedKnowledgeLines } from '../knowledge/words'
import { READ_THE_SKILL, storedSkillLines } from '../skills/words'
import { skillPageOf } from '../skills/write'
import type { ReturnsRead } from '../returns'
import type { Field, GraphEdge, GraphNode, HeldBase, HeldSkill, Registry } from '../types'
import type { CalledForm, notTakenWords } from './fields/calledForm'
import GivenRead from './fields/GivenRead.vue'
import ValueTextRead from './fields/ValueTextRead.vue'
import AnswerLines from './AnswerLines.vue'
import ArgumentsField from './fields/ArgumentsField.vue'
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
import WarnLine from './WarnLine.vue'
import { isObject, isStrings, strings } from '../plain'
import { leftRuleClass, noteCodeClass, plainListOf, wrapClass } from '../style'
import { groupHeadingClass } from './fields/style'

/** One stored setting of a version only read, its key and its value drawn by the read-only piece of its kind. */
const props = defineProps<{
  setting: SettingRow
  /** The head over the setting says its key already: the key is left to a screen reader. */
  titled?: boolean
  /** The panel's own id and the setting's place among the rows, by which the ids of its parts are made. */
  ids: string
  i: number
  /** The node as drawn. */
  shown: GraphNode
  graph: { nodes: GraphNode[]; edges: GraphEdge[] }
  form?: Field[]
  registry?: Registry | null
  heldSkills?: HeldSkill[]
  heldKnowledge?: HeldBase[]
  versionNumber?: number
  /** A sub-flow's stored input where it is a map, with what the called version takes and why it is not taken. */
  givenInput: Record<string, unknown> | null
  calledFields: CalledForm['fields'] | null
  refusal: ReturnType<typeof notTakenWords>
  /** The flow a stored trigger ticks the fields of, and what it returns. */
  flow: string | null
  returned: ReturnsRead | null
}>()
const emit = defineEmits<{ again: [] }>()

/** Whether a stored setting is a text with values, drawn with its pieces: a string whose field takes values. */
const templated = (key: string): boolean =>
  typeof props.shown.config[key] === 'string' &&
  (props.form ?? []).some((field) => field.key === key && field.kind === 'long_text' && field.template === true)

/** The field of a stored setting drawn as cases in words: a `cases` field whose value holds a case rows can draw. */
const casesField = (key: string): Field | null => {
  const field = (props.form ?? []).find((one) => one.key === key && one.kind === 'cases')
  const rows = casesFrom(props.shown.config[key])

  return field !== undefined && rows !== null && rows.length > 0 ? field : null
}

/** The field of a stored setting drawn as conditions in words: a `conditions` field whose value holds one rows can draw. */
const conditionsField = (key: string): Field | null => {
  const field = (props.form ?? []).find((one) => one.key === key && one.kind === 'conditions')
  const rows = conditionsFrom(props.shown.config[key])

  return field !== undefined && rows !== null && rows.length > 0 ? field : null
}

/** The field of a stored setting drawn as the ticked fields of a flow: a `returns` field whose value is a list of texts that holds one. */
const returnsField = (key: string): Field | null => {
  const field = (props.form ?? []).find((one) => one.key === key && one.kind === 'returns')

  return field !== undefined && isStrings(props.shown.config[key]) && props.shown.config[key].length > 0 ? field : null
}

/** The field of a stored setting drawn as names and what stands under each: a map of arguments, or data that is a map of texts, that holds one. */
const namedField = (key: string): Field | null => {
  const field = (props.form ?? []).find((one) => one.key === key && (one.kind === 'arguments' || one.kind === 'values'))
  const stored = props.shown.config[key]
  const held = field?.kind === 'arguments' ? Object.keys(isObject(stored) ? stored : {}) : (namedTexts(stored) ?? [])

  return field !== undefined && held.length > 0 ? field : null
}

/** A stored Transform's values with the label of their setting; null where rows cannot draw them, or there are none. */
const shapedValues = (key: string): { label: string; rows: ShapedRow[] } | null => {
  const field = (props.form ?? []).find((one) => one.key === key && one.kind === 'shaped')
  const rows = shapedRows(props.shown.config[key]) ?? []

  return field !== undefined && rows.length > 0 ? { label: field.label, rows } : null
}

/** Of the skills the node's stored `skills` names, those the version holds, with what is said of each. */
const storedSkills = computed(() =>
  storedSkillLines(props.shown.config.skills, props.heldSkills, props.versionNumber ?? 0),
)
/** The same of the knowledge bases: the copies of the library's the version holds, and how they stand to it. */
const storedKnowledge = computed(() =>
  storedKnowledgeLines(props.shown.config.knowledge, props.heldKnowledge, props.versionNumber ?? 0),
)

/** What stands under a stored list of names, by the setting's key: its label, what is said of each name, and where a name is read. */
const storedUnder = (key: string) =>
  key === 'skills'
    ? { label: 'The skills this version holds', rows: storedSkills.value, read: READ_THE_SKILL, page: skillPageOf }
    : key === 'knowledge'
      ? { label: 'The knowledge this version holds', rows: storedKnowledge.value, read: READ_THE_BASE, page: basePageOf }
      : null
</script>

<template>
  <div class="flex min-w-0 flex-col gap-1">
    <dt :id="`${ids}-key-${i}`" :class="titled ? 'sr-only' : setting.named ? groupHeadingClass : 'break-all font-mono text-[13px] font-medium'">{{ setting.key }}</dt>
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
        @again="emit('again')"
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
          <dl v-else :class="['m-0 flex flex-col gap-1', leftRuleClass]">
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
      <AnswerLines
        :key="`${shown.id}\u0000${setting.key}`"
        :value="setting.value"
        role="group"
        :aria-labelledby="`${ids}-key-${i}`"
      />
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
