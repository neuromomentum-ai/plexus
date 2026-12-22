<script setup lang="ts">
import { computed, watch } from 'vue'
import { withSetting } from '../../graph/edit'
import type { OptionContext } from '../../registry'
import type { Field, ModelSetting, Registry } from '../../types'
import FieldFaults from '../FieldFaults.vue'
import ChoiceField from './ChoiceField.vue'
import EffortField from './EffortField.vue'
import { useFaults } from './faults'
import { MODEL_WORDS, settingsOf, temperatureSent, thinkingOn } from './model'
import NumberField from './NumberField.vue'
import { labelClass, noteClass } from './style'
import TextField from './TextField.vue'
import ToggleField from './ToggleField.vue'
import { changedLine, effortHelp, effortOf, heldPath, nestedId, reaches, valueAt, withValueAt } from './values'

type Config = Record<string, unknown>

/**
 * "Settings of {model}": the effort, the temperature where `temperature` says the node's type reads one, and each setting
 * the application names for the model, written under `options` at its path. `stored` is the stored version's config of
 * the node, null for an added one: a changed line is said against it, and an emptied parent it holds empty comes back.
 */
const props = defineProps<{
  model: unknown
  provider: unknown
  config: Config
  registry: Registry | null
  temperature: boolean
  stored: Config | null
  versionNumber: number
  id: string
  /** The server's sentences by key: `temperature` stands under its field, which `temperatureId` names where given. */
  faults?: Record<string, string[]>
  temperatureId?: string
}>()
const emit = defineEmits<{ update: [config: Config]; invalid: [invalid: boolean] }>()

const model = computed(() => (typeof props.model === 'string' && props.model !== '' ? props.model : null))
const effort = computed(() => (model.value === null ? null : effortOf({ ...props.config, model: props.model, provider: props.provider }, props.registry?.model_efforts ?? [])))
const detail = computed(() => (model.value === null ? null : (props.registry?.model_details?.find((one) => one.model === model.value) ?? null)))

/** The temperature's field, for a model Settings holds that takes one: what it shows, and whether it is off for thinking. */
const temperatureField = computed(() => {
  const highest = detail.value?.temperature ?? null

  if (!props.temperature || detail.value === null || highest === null) {
    return null
  }

  const stored = props.config.temperature
  const thinking = valueAt(props.config, ['options', 'thinking'])
  const { why } = temperatureSent(stored, highest, thinking, detail.value.by_sdk)
  const off = detail.value.by_sdk && thinkingOn(thinking)

  return { highest, off, shown: why === null || why === 'thinking' ? stored : undefined }
})

/** The settings named for the model whose path the config can hold, each with the field that draws it. */
const named = computed(() =>
  settingsOf(model.value, props.registry)
    .map((setting) => ({ setting, path: ['options', ...setting.path], field: fieldOf(setting) }))
    .filter((one) => reaches(props.config, one.path)),
)

function fieldOf(setting: ModelSetting): Field {
  return { key: setting.key, label: setting.label, kind: setting.kind, help: setting.help, options: setting.options }
}

const nothing = computed(() => effort.value === null && temperatureField.value === null && named.value.length === 0)
const context = computed<OptionContext>(() => ({ registry: props.registry, knowledge: [], skills: [], graph: { nodes: [] } }))

/** The ids of a control of the block, its help and its changed line, by its place. */
function slot(at: number, label: string, path: readonly string[], help: string | null, given?: string): { id: string; help: string | null; line: string | null; changed: string; described: string } {
  const id = given ?? nestedId(props.id, at)
  const was = props.stored === null ? null : valueAt(props.stored, path)
  const line = props.stored === null ? null : changedLine(label, props.versionNumber, { set: was !== undefined, value: was }, valueAt(props.config, path))

  return { id, help: help === null ? null : `${id}-help`, line, changed: `${id}-changed`, described: [help === null ? '' : `${id}-help`, line === null ? '' : `${id}-changed`].filter((part) => part !== '').join(' ') }
}

const effortSlot = computed(() => (effort.value === null ? null : slot(0, 'Effort', heldPath(effort.value), effortHelp(effort.value))))
const temperatureHelp = computed(() => (temperatureField.value === null ? null : temperatureField.value.off ? MODEL_WORDS.thinking(model.value!) : MODEL_WORDS.temperatureHelp(temperatureField.value.highest)))
const temperatureSlot = computed(() => (temperatureField.value === null ? null : slot(1, 'Temperature', ['temperature'], temperatureHelp.value, props.temperatureId)))
const temperatureFaults = computed(() => props.faults?.temperature ?? [])
const namedSlots = computed(() => named.value.map((one, at) => slot(at + 2, one.setting.label, one.path, one.setting.help ?? null)))

const { mark, keep } = useFaults((invalid) => emit('invalid', invalid))

/** The Temperature field's own key, by its highest: another highest draws it again, with no fault of the earlier one. */
const temperatureKey = computed(() => (temperatureField.value === null ? null : temperatureField.value.off ? 'temperature/off' : `temperature/${temperatureField.value.highest}`))

// A field that goes (another model, another highest, the thinking turned on) takes its fault with it.
watch([temperatureKey, named], () => keep((key) => key === temperatureKey.value || named.value.some((one) => one.setting.key === key)))

function setEffort(value: string | undefined): void {
  if (effort.value !== null) {
    emit('update', withValueAt(props.config, heldPath(effort.value), value, props.stored))
  }
}

/** Only a number from 0 to the highest arrives here: the field refuses any other. */
function setTemperature(value: unknown): void {
  emit('update', withSetting(props.config, 'temperature', value))
}

/** A setting at its path; an emptied text or number, a choice of none and a toggle that is off write no key. */
function setNamed(path: string[], value: unknown): void {
  emit('update', withValueAt(props.config, path, value === false || value === '' ? undefined : value, props.stored))
}
</script>

<template>
  <p v-if="model === null" :class="[noteClass, 'text-muted']">{{ MODEL_WORDS.chooseModel }}</p>
  <div v-else role="group" :aria-labelledby="`${id}-heading`" class="flex min-w-0 flex-col gap-2">
    <span :id="`${id}-heading`" :class="[labelClass, '[overflow-wrap:anywhere]']">{{ MODEL_WORDS.settingsOf(model) }}</span>
    <div data-inner class="flex min-w-0 flex-col gap-3">
      <p v-if="nothing" :class="[noteClass, 'text-muted']">{{ MODEL_WORDS.noSetting }}</p>

      <div v-if="effort !== null && effortSlot !== null" class="flex min-w-0 flex-col gap-1">
        <EffortField :choice="effort" :value="valueAt(config, heldPath(effort))" :id="effortSlot.id" :described-by="effortSlot.described" @update="setEffort" />
        <p :id="effortSlot.help!" :class="[noteClass, 'text-muted']">{{ effortHelp(effort) }}</p>
        <p v-if="effortSlot.line !== null" :id="effortSlot.changed" :class="[noteClass, 'flex items-start gap-1.5 text-warn-ink']">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ effortSlot.line }}</span>
        </p>
      </div>

      <div v-if="temperatureField !== null && temperatureSlot !== null" class="flex min-w-0 flex-col gap-1">
        <NumberField
          :key="temperatureKey!"
          :field="{ key: 'temperature', label: 'Temperature', kind: 'number' }"
          :value="temperatureField.shown"
          :id="temperatureSlot.id"
          :described-by="[temperatureSlot.described, temperatureFaults.length > 0 ? `${temperatureSlot.id}-error` : ''].filter((part) => part !== '').join(' ')"
          :refused="temperatureFaults.length > 0"
          :min="0"
          :max="temperatureField.highest"
          :off="temperatureField.off"
          short
          @update="setTemperature"
          @invalid="mark(temperatureKey!, $event)"
        />
        <p :id="temperatureSlot.help!" :class="[noteClass, 'text-muted']">{{ temperatureHelp }}</p>
        <FieldFaults :id="`${temperatureSlot.id}-error`" :lines="temperatureFaults" />
        <p v-if="temperatureSlot.line !== null" :id="temperatureSlot.changed" :class="[noteClass, 'flex items-start gap-1.5 text-warn-ink']">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ temperatureSlot.line }}</span>
        </p>
      </div>

      <div v-for="(one, at) in named" :key="one.setting.key" class="flex min-w-0 flex-col gap-1">
        <NumberField
          v-if="one.setting.kind === 'number'"
          :field="one.field"
          :value="valueAt(config, one.path)"
          :id="namedSlots[at]!.id"
          :described-by="namedSlots[at]!.described"
          :min="one.setting.min"
          :max="one.setting.max"
          @update="setNamed(one.path, $event)"
          @invalid="mark(one.setting.key, $event)"
        />
        <ChoiceField
          v-else-if="one.setting.kind === 'choice'"
          :field="one.field"
          :value="valueAt(config, one.path)"
          :id="namedSlots[at]!.id"
          :described-by="namedSlots[at]!.described"
          :context="context"
          :none="MODEL_WORDS.notGiven"
          @update="setNamed(one.path, $event)"
        />
        <ToggleField v-else-if="one.setting.kind === 'toggle'" :field="one.field" :value="valueAt(config, one.path)" :id="namedSlots[at]!.id" :described-by="namedSlots[at]!.described" @update="setNamed(one.path, $event)" />
        <TextField v-else :field="one.field" :value="valueAt(config, one.path)" :id="namedSlots[at]!.id" :described-by="namedSlots[at]!.described" @update="setNamed(one.path, $event)" />
        <p v-if="namedSlots[at]!.help !== null" :id="namedSlots[at]!.help!" :class="[noteClass, 'text-muted']">{{ one.setting.help }}</p>
        <p v-if="namedSlots[at]!.line !== null" :id="namedSlots[at]!.changed" :class="[noteClass, 'flex items-start gap-1.5 text-warn-ink']">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ namedSlots[at]!.line }}</span>
        </p>
      </div>
    </div>
  </div>
</template>
