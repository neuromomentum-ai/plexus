<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { otherSettings, withoutAt, type Graph } from '../graph/edit'
import { pathWords } from '../format'
import type { Field, GraphNode, ModelDetail, Registry } from '../types'
import AlsoStored from './fields/AlsoStored.vue'
import type { Change } from './fields/changes'
import JsonField from './fields/JsonField.vue'
import { modelTakesTemperature } from './fields/model'
import { noteClass } from './fields/style'
import WarnLine from './WarnLine.vue'
import {
  ALSO_STORED,
  alsoStored,
  changedLine,
  effortChoice,
  heldPath,
  keepIfSame,
  OTHER_KEY,
  othersLabel,
  refuseOthers,
  saysNoSettings,
  valueAt,
  withOthers,
} from './fields/values'

/**
 * What a node stores that no field draws: on a type of the package a list of it, read only, on an application's a JSON
 * field. It changes nothing itself: every edit is a change of the config, in `change`.
 */
const props = defineProps<{
  node: GraphNode
  form: Field[]
  /** Every field that draws a key of the config, and of those the ones of a failed step. */
  drawn: Field[]
  failureFields: Field[]
  stored: Graph
  was: string | null
  versionNumber: number
  registry: Registry | null
  /** The registry with the models added beside the choice, and those of them it does not list yet. */
  withAdded: Registry | null
  heldModels: ModelDetail[]
  /** Whether the model's block reads a temperature. */
  temperature: boolean
  /** The config of the stored node this one was; nothing for an added node. */
  wasConfig: Record<string, unknown> | null
  /** Counts the changes made under the form, so that the JSON field is drawn again. */
  epoch: number
  /** The form's own id, under which the kept texts of the box are keyed. */
  ids: string
}>()

const emit = defineEmits<{
  change: [change: Change<Record<string, unknown>>]
  invalid: [key: string, invalid: boolean]
}>()

const config = computed(() => props.node.config)

// The Effort choice the model's catalog entry gives the node, and the path under which it holds its value: that key is
// left out of "Other settings" while the choice is shown.
const effort = computed(() => effortChoice(props.form, config.value, props.registry?.model_efforts))
const held = computed(() => (effort.value === null ? null : heldPath(effort.value)))
const noSettings = computed(() => saysNoSettings(props.node, props.form, props.wasConfig))

/** A model added beside the choice that the registry does not list yet: what it takes of a temperature is not known. */
const heldModel = computed(() => props.heldModels.some((one) => one.model === config.value.model))
/** What the node stores that no field draws, on a type of the package; null on an application's, which keeps its JSON field. */
const also = computed(() => {
  const listed = alsoStored(config.value, props.drawn, props.withAdded, props.node.type)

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

  return props.temperature && typeof model === 'string' && modelTakesTemperature(model, props.withAdded)
})

/**
 * What the version shown holds that is listed by the guard and the model chosen now and is gone, each said as it stands
 * in that version.
 */
const alsoRemoved = computed(() => {
  const stored = props.wasConfig
  const chosen = (key: string): boolean => ['use', 'model', 'provider'].includes(key)
  const read = stored === null ? null : Object.fromEntries([...Object.entries(stored).filter(([key]) => !chosen(key)), ...Object.entries(config.value).filter(([key]) => chosen(key))])
  const was = read === null ? null : alsoStored(read, props.drawn, props.withAdded, props.node.type)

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

  emit('change', (now) => withoutAt(now, path))
  if (last) {
    void nextTick(() => [...(alsoBox.value?.querySelectorAll<HTMLElement>(':scope > p') ?? [])].at(-1)?.focus())
  }
}

// The same object for as long as the other settings say the same, so the JSON field is not given a value for nothing.
let heldOthers: Record<string, unknown> | null = null
const others = computed(() => {
  heldOthers = keepIfSame(heldOthers, otherSettings(config.value, props.drawn, held.value))

  return heldOthers
})
const othersField = computed<Field>(() => ({ key: OTHER_KEY, label: othersLabel(props.form), kind: 'json' }))
const othersSlot = computed(() => {
  const id = `${props.ids}-others`
  const was = props.was === null ? null : (props.stored.nodes.find((node) => node.id === props.was)?.config ?? {})
  const line =
    was === null ? null : changedLine(othersField.value.label, props.versionNumber, { set: true, value: otherSettings(was, props.drawn, held.value) }, others.value)

  return { id, line, changed: line === null ? null : `${id}-changed` }
})

function setOthers(value: unknown): void {
  emit('change', (now) => withOthers(now, props.drawn, value, held.value))
}

const refuse = (value: unknown): string | null => refuseOthers(value, props.form, held.value, props.failureFields)
</script>

<template>
  <p v-if="noSettings" :class="[noteClass, 'text-muted']">A trigger has no settings.</p>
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
      @invalid="emit('invalid', OTHER_KEY, $event)"
    />
    <WarnLine v-if="othersSlot.line !== null" warn :id="othersSlot.changed!">{{ othersSlot.line }}</WarnLine>
  </div>
</template>
