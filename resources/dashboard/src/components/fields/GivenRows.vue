<script lang="ts">
import type { Graph } from '../../graph/edit'
import type { GraphNode, TypedName } from '../../types'

/** What the rows of a node's given values share at every depth. */
export interface GivenPlace {
  node: GraphNode
  graph: Graph
  /** The key of the node's setting, before the names of the fields in the key of a text. */
  key: string
  problems: string[]
  /** What the newest kept start of this flow's own event names. */
  kept?: TypedName[]
  /** The id of the heading, which takes the focus once an entry is removed. */
  heading: string
  /** What is said of an entry no field names, by its dot path; null where nothing says the fields. */
  refusal: (path: string) => string | null
  /** The sentences said of a field or of a place in it, by its dot path. */
  faults?: Record<string, string[]>
}
</script>

<script setup lang="ts">
import { computed } from 'vue'
import { focusAfter, focusControlAfter } from '../../navigation'
import { without } from '../../plain'
import { kindOf, ownOf, problemsAt, problemsUnder, type FieldState } from '../../runInputForm'
import { wrapClass, pairLineClass } from '../../style'
import { changedRow, emptyRow, isPlainText, textFieldOf, type GivenLevel, type GivenRow, type GivenState } from '../../values/given'
import { goneLines } from '../../values/path'
import ErrorLine from '../ErrorLine.vue'
import GivenControl from '../GivenControl.vue'
import type { Change } from './changes'
import FieldLabel from './FieldLabel.vue'
import { ariaDescribedBy } from './ids'
import FieldName from './FieldName.vue'
import GivenEntryRead from './GivenEntryRead.vue'
import { typeWords, type InputField } from './inputFields'
import SideSwitch from './SideSwitch.vue'
import StoredOnly, { FIELD_STORED } from './StoredOnly.vue'
import { fieldHelpClass, groupBoxClass, noteClass, wideButtonClass } from './style'
import ValueChoice from './ValueChoice.vue'
import ValueText from './ValueText.vue'

/**
 * The fields a called run or a tool is given, one level: each written here or chosen from the run, a group's own by these rows again,
 * then the entries no field names, read only. It holds nothing: every edit is sent as a change of the level's newest rows and entries.
 */
const props = defineProps<{
  /** The id the fields' ids are made of: the section's, or a group's own. */
  id: string
  fields: readonly InputField[]
  rows: GivenState
  /** The entries of this level that no field names. */
  others: Record<string, unknown>
  /** The names of the groups these fields stand in. */
  path: string[]
  /** The dot paths of the required fields given nothing. */
  missing: string[]
  place: GivenPlace
}>()
const emit = defineEmits<{
  update: [change: Change<GivenLevel>]
  /** A text of the control with this id cannot be read, or can again. */
  invalid: [id: string, invalid: boolean]
  history: [step: 'undo' | 'redo']
  seal: []
}>()

/** A field as it is drawn. */
interface Drawn {
  field: InputField
  row: GivenRow
  id: string
  /** A field of another definition is drawn anew, since a text's box is made from its first text. */
  key: string
  path: string[]
  kind: 'typed' | 'group' | 'items' | 'control'
  /** Said while it is required and given nothing. */
  required: string[]
  /** That, then what the place says of it: for a value shown whole, of a place in it too. */
  said: string[]
  /** What is said of a chosen value whose source is gone. */
  gone: string[]
}

function drawnOf(field: InputField): Drawn {
  const row = ownOf(props.rows, field.name) ?? emptyRow(field)
  const path = [...props.path, field.name]
  const at = path.join('.')
  const kind = kindOf(field)
  const faults = props.place.faults ?? {}
  const required = props.missing.includes(at) ? [`${field.name} is required`] : []
  const whole = row.side === 'run' || row.stored !== undefined

  return {
    field,
    row,
    id: `${props.id}--field-${field.name}`,
    key: JSON.stringify(field),
    path,
    kind: kind === 'group' || kind === 'items' ? kind : isPlainText(field) || (kind === 'any' && row.side === 'fixed') ? 'typed' : 'control',
    required,
    said: [...required, ...(whole ? problemsUnder(faults, at) : problemsAt(faults, path, field))],
    gone: row.side === 'run' ? goneLines(field.name, [row.path], props.place.problems) : [],
  }
}

/** A group with no field of its own is no box, as in "Run now", unless something is said of it or given for it. */
const drawn = computed(() =>
  props.fields.map(drawnOf).filter(({ field, row, kind, required }) => kind !== 'group' || field.fields.length > 0 || required.length > 0 || row.side === 'run' || row.stored !== undefined || row.kept !== undefined),
)

const boxed = (one: Drawn): boolean => one.kind === 'group' || one.kind === 'items'
/** What a box says above its switch; where the value chosen for it is gone, all of it stands under the choice. */
const overSwitch = (one: Drawn): string[] => (boxed(one) && one.gone.length === 0 ? one.said : [])
const underChoice = (one: Drawn): string[] => (boxed(one) && one.gone.length === 0 ? [] : [...one.said, ...one.gone])
const problemId = (one: Drawn): string => `${one.id}--problem`
const whatId = (one: Drawn): string => `${one.id}--what`
const describedOf = (one: Drawn): string | undefined =>
  ariaDescribedBy(one.said.length + one.gone.length > 0 ? problemId(one) : null, one.field.what === undefined ? null : whatId(one))
/** What the control of a fixed value says under itself: a box says its own above its switch, and those of its items there. */
const controlProblems = (one: Drawn): Record<string, string[]> =>
  boxed(one) ? { ...props.place.faults, [one.path.join('.')]: [] } : { [one.path.join('.')]: one.said }

const changeRow = ({ field }: Drawn, change: Change<GivenRow>): void =>
  emit('update', (now) => ({ ...now, rows: { ...now.rows, [field.name]: change(ownOf(now.rows, field.name) ?? emptyRow(field)) } }))
const set = (one: Drawn, part: Partial<GivenRow>): void => changeRow(one, (row) => changedRow(one.field, row, part))

function restart(one: Drawn): void {
  changeRow(one, () => emptyRow(one.field))
  focusControlAfter(`${one.id}--row`)
}

function remove(name: string): void {
  emit('update', (now) => ({ ...now, others: without(now.others, [name]) }))
  focusAfter(props.place.heading)
}

const setInner = (one: Drawn, change: Change<GivenLevel>): void =>
  changeRow(one, (row) => {
    const { rows, others } = change({ rows: row.fields, others: row.kept ?? {} })

    return changedRow(one.field, row, { fields: rows, kept: Object.keys(others).length === 0 ? undefined : others })
  })
const refusalOf = (name: string): string | null => props.place.refusal([...props.path, name].join('.'))
const setFixed = (one: Drawn, fixed: FieldState): void => set(one, { fixed })
</script>

<template>
  <div class="flex min-w-0 flex-col gap-3">
    <template v-for="one in drawn" :key="one.key">
      <StoredOnly
        v-if="one.row.stored !== undefined"
        :id="one.id"
        :label="one.field.name"
        :value="one.row.stored"
        :problems="one.said"
        v-bind="FIELD_STORED"
        @restart="restart(one)"
      >
        <FieldName :field="one.field" />
      </StoredOnly>

      <component
        :is="boxed(one) ? 'fieldset' : 'div'"
        v-else
        :id="`${one.id}--row`"
        :aria-describedby="boxed(one) ? describedOf(one) : undefined"
        :class="boxed(one) ? groupBoxClass : 'min-w-0'"
      >
        <legend v-if="boxed(one)" class="max-w-full px-1 [overflow-wrap:anywhere]">
          <span :id="`${one.id}-label`"><FieldName :field="one.field" /></span>
        </legend>

        <ValueText
          v-if="one.kind === 'typed'"
          :id="one.id"
          :field="textFieldOf([place.key, ...one.path.slice(0, -1)].join('.'), one.field.name)"
          :value="one.row.text"
          described-by=""
          :node-id="place.node.id"
          :help="one.field.what ?? null"
          :type="typeWords(one.field)"
          :changed="null"
          :graph="place.graph"
          :problems="place.problems"
          :kept="place.kept"
          :rows="1"
          :fault="one.said"
          strong
          in-row
          @update="set(one, { text: typeof $event === 'string' ? $event : '' })"
          @history="emit('history', $event)"
          @seal="emit('seal')"
        >
          <SideSwitch v-if="!isPlainText(one.field)" :id="one.id" :name="one.field.name" :side="one.row.side" @turn="set(one, { side: $event })" />
        </ValueText>

        <div v-else class="flex min-w-0 flex-col" :class="boxed(one) ? 'gap-2' : 'gap-1'">
          <p v-if="boxed(one) && one.field.what !== undefined" :id="whatId(one)" :class="fieldHelpClass">{{ one.field.what }}</p>
          <ErrorLine v-if="overSwitch(one).length > 0" :id="problemId(one)" role="alert" bare>{{ overSwitch(one).join(' ') }}</ErrorLine>
          <template v-if="!boxed(one)">
            <span v-if="one.row.side === 'run'" :id="`${one.id}-label`" :class="wrapClass"><FieldName :field="one.field" /></span>
            <FieldLabel v-else :id="one.id" :field="one.field" />
          </template>

          <SideSwitch v-if="one.field.runAlone !== true" :id="one.id" :name="one.field.name" :side="one.row.side" :group="one.kind === 'group'" @turn="set(one, { side: $event })" />

          <template v-if="one.row.side === 'run'">
            <ValueChoice
              :id="one.id"
              :path="one.row.path"
              :graph="place.graph"
              :node="place.node.id"
              :described-by="describedOf(one) ?? ''"
              :kept="place.kept"
              :refused="one.said.length + one.gone.length > 0"
              :field="one.field"
              @update="set(one, { path: $event })"
            />
            <ErrorLine v-if="underChoice(one).length > 0" :id="problemId(one)" role="alert">{{ underChoice(one).join(' ') }}</ErrorLine>
            <p v-if="!boxed(one) && one.field.what !== undefined" :id="whatId(one)" :class="fieldHelpClass">{{ one.field.what }}</p>
          </template>
          <GivenRows
            v-else-if="one.kind === 'group'"
            :id="one.id"
            :fields="one.field.fields"
            :rows="one.row.fields"
            :others="one.row.kept ?? {}"
            :path="one.path"
            :missing="missing"
            :place="place"
            @update="setInner(one, $event)"
            @invalid="(id: string, invalid: boolean) => emit('invalid', id, invalid)"
            @history="emit('history', $event)"
            @seal="emit('seal')"
          />
          <GivenControl
            v-else-if="one.row.fixed !== null"
            :id="one.id"
            :field="one.field"
            :model-value="one.row.fixed"
            :problems="controlProblems(one)"
            :path="one.path"
            :unsent="one.id"
            :said-required="one.required.length > 0"
            @update:model-value="setFixed(one, $event)"
            @invalid="emit('invalid', one.id, $event)"
          />
        </div>
      </component>
    </template>

    <div v-for="(entry, name) in others" :key="`others-${name}`" class="flex min-w-0 flex-col gap-1.5 rounded-lg border border-line bg-ground px-2.5 py-2">
      <span :class="pairLineClass">
        <code class="font-mono text-[13px] leading-5" :class="wrapClass">{{ name }}</code>{{ ' ' }}<GivenEntryRead :entry="entry" :node="place.node" />
      </span>
      <p v-if="refusalOf(String(name)) !== null" :class="[noteClass, 'text-muted']">{{ refusalOf(String(name)) }}</p>
      <button type="button" :aria-label="`Remove ${name}`" :class="[wideButtonClass, 'self-start']" @click="remove(String(name))">Remove</button>
    </div>
  </div>
</template>
