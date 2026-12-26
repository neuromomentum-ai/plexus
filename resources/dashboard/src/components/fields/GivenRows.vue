<script lang="ts">
import type { Graph } from '../../graph/edit'
import type { GraphNode, TypedName } from '../../types'

/** What the rows of a sub-flow's `input` share at every depth. */
export interface GivenPlace {
  /** The sub-flow node. */
  node: GraphNode
  graph: Graph
  /** The key of the node's setting, before the names of the fields in the key of a text. */
  key: string
  problems: string[]
  /** What the newest kept start of this flow's own event names. */
  kept?: TypedName[]
  /** The id of the heading, which takes the focus once an entry is removed. */
  heading: string
  /** What is said of an entry no field names; null where no version says its fields. */
  refusal: string | null
}
</script>

<script setup lang="ts">
import { computed } from 'vue'
import { focusAfter, focusControlAfter } from '../../navigation'
import { without } from '../../plain'
import { kindOf, ownOf, type FieldState } from '../../runInputForm'
import { wrapClass } from '../../style'
import { changedRow, emptyRow, isPlainText, type GivenLevel, type GivenRow, type GivenState } from '../../values/given'
import { goneLines } from '../../values/path'
import ErrorLine from '../ErrorLine.vue'
import GivenControl from '../GivenControl.vue'
import type { Change } from './changes'
import FieldLabel from './FieldLabel.vue'
import FieldName from './FieldName.vue'
import GivenEntryRead from './GivenEntryRead.vue'
import { typeWords, type InputField } from './inputFields'
import SideSwitch from './SideSwitch.vue'
import StoredOnly, { FIELD_STORED } from './StoredOnly.vue'
import { groupBoxClass, noteClass, wideButtonClass } from './style'
import ValueChoice from './ValueChoice.vue'
import ValueText from './ValueText.vue'

/**
 * The fields a called run is given, one level: each written here or chosen from the run, a group's own by these rows again,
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
  /** What is said of a chosen value whose source is gone. */
  gone: string[]
}

function drawnOf(field: InputField): Drawn {
  const row = ownOf(props.rows, field.name) ?? emptyRow(field)
  const path = [...props.path, field.name]
  const kind = kindOf(field)

  return {
    field,
    row,
    id: `${props.id}--field-${field.name}`,
    key: JSON.stringify(field),
    path,
    kind: kind === 'group' || kind === 'items' ? kind : isPlainText(field) || (kind === 'any' && row.side === 'fixed') ? 'typed' : 'control',
    required: props.missing.includes(path.join('.')) ? [`${field.name} is required`] : [],
    gone: row.side === 'run' ? goneLines(field.name, [row.path], props.place.problems) : [],
  }
}

/** A group with no field of its own is no box, as in "Run now", unless something is said of it or given for it. */
const drawn = computed(() =>
  props.fields.map(drawnOf).filter(({ field, row, kind, required }) => kind !== 'group' || field.fields.length > 0 || required.length > 0 || row.side === 'run' || row.stored !== undefined || row.kept !== undefined),
)

const boxed = (one: Drawn): boolean => one.kind === 'group' || one.kind === 'items'
/** What stands under a chosen value: a box says that it is required above its switch. */
const underChoice = (one: Drawn): string[] => (boxed(one) ? one.gone : [...one.required, ...one.gone])
const problemId = (one: Drawn): string => `${one.id}--problem`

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
        :problems="[]"
        v-bind="FIELD_STORED"
        @restart="restart(one)"
      >
        <FieldName :field="one.field" />
      </StoredOnly>

      <component
        :is="boxed(one) ? 'fieldset' : 'div'"
        v-else
        :id="`${one.id}--row`"
        :aria-describedby="boxed(one) && one.required.length > 0 ? problemId(one) : undefined"
        :class="boxed(one) ? groupBoxClass : 'min-w-0'"
      >
        <legend v-if="boxed(one)" class="max-w-full px-1 [overflow-wrap:anywhere]">
          <span :id="`${one.id}-label`"><FieldName :field="one.field" /></span>
        </legend>

        <ValueText
          v-if="one.kind === 'typed'"
          :id="one.id"
          :field="{ key: [place.key, ...one.path].join('.'), label: one.field.name, kind: 'long_text', template: true }"
          :value="one.row.text"
          described-by=""
          :node-id="place.node.id"
          :help="null"
          :type="typeWords(one.field)"
          :changed="null"
          :graph="place.graph"
          :problems="place.problems"
          :kept="place.kept"
          :rows="1"
          :fault="one.required[0]"
          strong
          in-row
          @update="set(one, { text: typeof $event === 'string' ? $event : '' })"
          @history="emit('history', $event)"
          @seal="emit('seal')"
        >
          <SideSwitch v-if="!isPlainText(one.field)" :id="one.id" :name="one.field.name" :side="one.row.side" @turn="set(one, { side: $event })" />
        </ValueText>

        <div v-else class="flex min-w-0 flex-col" :class="boxed(one) ? 'gap-2' : 'gap-1'">
          <ErrorLine v-if="boxed(one) && one.required.length > 0" :id="problemId(one)" role="alert" bare>{{ one.required[0] }}</ErrorLine>
          <template v-if="!boxed(one)">
            <span v-if="one.row.side === 'run'" :id="`${one.id}-label`" :class="wrapClass"><FieldName :field="one.field" /></span>
            <FieldLabel v-else :id="one.id" :field="one.field" />
          </template>

          <SideSwitch :id="one.id" :name="one.field.name" :side="one.row.side" :group="one.kind === 'group'" @turn="set(one, { side: $event })" />

          <template v-if="one.row.side === 'run'">
            <ValueChoice
              :id="one.id"
              :path="one.row.path"
              :graph="place.graph"
              :node="place.node.id"
              :described-by="one.required.length + one.gone.length > 0 ? problemId(one) : ''"
              :kept="place.kept"
              :refused="one.required.length + one.gone.length > 0"
              :field="one.field"
              @update="set(one, { path: $event })"
            />
            <ErrorLine v-if="underChoice(one).length > 0" :id="problemId(one)" role="alert">{{ underChoice(one).join(' ') }}</ErrorLine>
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
            :problems="boxed(one) || one.required.length === 0 ? {} : { [one.path.join('.')]: one.required }"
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
      <span class="flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-0.5">
        <code class="font-mono text-[13px] leading-5" :class="wrapClass">{{ name }}</code>{{ ' ' }}<GivenEntryRead :entry="entry" :node="place.node" />
      </span>
      <p v-if="place.refusal !== null" :class="[noteClass, 'text-muted']">{{ place.refusal }}</p>
      <button type="button" :aria-label="`Remove ${name}`" :class="[wideButtonClass, 'self-start']" @click="remove(String(name))">Remove</button>
    </div>
  </div>
</template>
