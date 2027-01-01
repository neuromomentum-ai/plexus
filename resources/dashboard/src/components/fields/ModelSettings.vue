<script setup lang="ts">
import { ariaDescribedBy } from './ids'
import { computed, watch } from 'vue'
import { withSetting } from '../../graph/edit'
import { sentence } from '../../plain'
import type { OptionContext } from '../../registry'
import type { Field, ModelSetting, Registry } from '../../types'
import FieldFaults from '../FieldFaults.vue'
import ChoiceField from './ChoiceField.vue'
import EffortField from './EffortField.vue'
import type { Change } from './changes'
import { useFaults } from './faults'
import { MODEL_WORDS, TEMPERATURE, temperatureSent } from './model'
import NumberField from './NumberField.vue'
import { fieldHelpClass, labelClass, noteClass } from './style'
import TextField from './TextField.vue'
import ToggleField from './ToggleField.vue'
import { provideNamed } from './unsent'
import { changedLine, effortHelp, effortOf, heldPath, modelBoxes, nestedId, settingId, valueAt, withValueAt } from './values'
import WarnLine from '../WarnLine.vue'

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
const emit = defineEmits<{
  update: [change: Change<Config>]
  invalid: [invalid: boolean]
  /** The settings at fault, by a key of each, said before `invalid`. */
  faulty: [keys: string[]]
  /** Whether a line of the block says a setting changed since the stored version. */
  changed: [changed: boolean]
}>()

const model = computed(() => sentence(props.model))
const effort = computed(() => (model.value === null ? null : effortOf({ ...props.config, model: props.model, provider: props.provider }, props.registry?.model_efforts ?? [])))

const boxes = computed(() => modelBoxes(props.id, model.value, props.config, props.registry, props.temperature))

/** The temperature's field, for a model Settings holds that takes one: what it shows, and whether it is off for thinking. */
const temperatureField = computed(() => {
  const box = boxes.value.temperature

  if (box === null) {
    return null
  }

  const stored = props.config.temperature

  return { ...box, shown: temperatureSent(stored, box.max, undefined, false).why === null ? stored : undefined }
})

/** The settings named for the model whose path the config can hold, each with the field that draws it. */
const named = computed(() => boxes.value.settings.map((box) => ({ ...box, field: fieldOf(box.setting) })))

function fieldOf(setting: ModelSetting): Field {
  return { key: setting.key, label: setting.label, kind: setting.kind, help: setting.help, options: setting.options }
}

const nothing = computed(() => effort.value === null && temperatureField.value === null && named.value.length === 0)
const context = computed<OptionContext>(() => ({ registry: props.registry, knowledge: [], skills: [], graph: { nodes: [] } }))

/** The ids of a control of the block, its help and its changed line, by the control's own. */
function slot(id: string, label: string, path: readonly string[], help: string | null): { id: string; help: string | null; line: string | null; changed: string; described: string } {
  const was = props.stored === null ? null : valueAt(props.stored, path)
  const line = props.stored === null ? null : changedLine(label, props.versionNumber, { set: was !== undefined, value: was }, valueAt(props.config, path))

  return { id, help: help === null ? null : `${id}-help`, line, changed: `${id}-changed`, described: ariaDescribedBy(help === null ? '' : `${id}-help`, line === null ? '' : `${id}-changed`) ?? '' }
}

const effortSlot = computed(() => (effort.value === null ? null : slot(nestedId(props.id, 0), 'Effort', heldPath(effort.value), effortHelp(effort.value))))
const temperatureHelp = computed(() => (temperatureField.value === null ? null : temperatureField.value.off ? MODEL_WORDS.thinking(model.value!) : MODEL_WORDS.temperatureHelp(temperatureField.value.max)))
const temperatureSlot = computed(() => (temperatureField.value === null ? null : slot(props.temperatureId ?? temperatureField.value.id, TEMPERATURE.label, temperatureField.value.path, temperatureHelp.value)))
const temperatureFaults = computed(() => props.faults?.temperature ?? [])

/** The keys of the settings drawn so far, each in a place it keeps: another model may name a setting before this one. */
const places: string[] = []

function placeOf(key: string): number {
  if (!places.includes(key)) {
    places.push(key)
  }

  return places.indexOf(key) + 2
}

const namedSlots = computed(() => named.value.map((one) => slot(nestedId(props.id, placeOf(one.setting.key)), one.setting.label, one.path, one.setting.help ?? null)))

watch(
  () => [effortSlot.value, temperatureSlot.value, ...namedSlots.value].some((one) => one !== null && one.line !== null),
  (changed) => emit('changed', changed),
  { immediate: true },
)

// The application may name another setting before this one, so a text is held by its setting's key.
provideNamed((id) => {
  const key = places.find((one) => nestedId(props.id, placeOf(one)) === id)

  return key === undefined ? id : settingId(props.id, key)
})

const { mark, keep } = useFaults((invalid) => emit('invalid', invalid), (keys) => emit('faulty', keys))

/** The Temperature field's own key, by its highest: another highest draws it again, with no fault of the earlier one. */
const temperatureKey = computed(() => (temperatureField.value === null ? null : temperatureField.value.off ? 'temperature/off' : `temperature/${temperatureField.value.max}`))

// A field that goes (another model, another highest, the thinking turned on) takes its fault with it.
watch([temperatureKey, named], () => keep((key) => key === temperatureKey.value || named.value.some((one) => one.setting.key === key)))

function setEffort(value: string | undefined): void {
  if (effort.value !== null) {
    const path = heldPath(effort.value)

    emit('update', (config) => withValueAt(config, path, value, props.stored))
  }
}

/** Only a number from 0 to the highest arrives here: the field refuses any other. */
function setTemperature(value: unknown): void {
  emit('update', (config) => withSetting(config, 'temperature', value))
}

/** A setting at its path; an emptied text or number, a choice of none and a toggle that is off write no key. */
function setNamed(path: string[], value: unknown): void {
  emit('update', (config) => withValueAt(config, path, value === false || value === '' ? undefined : value, props.stored))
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
        <p :id="effortSlot.help!" :class="fieldHelpClass">{{ effortHelp(effort) }}</p>
        <WarnLine v-if="effortSlot.line !== null" warn wrap :id="effortSlot.changed">{{ effortSlot.line }}</WarnLine>
      </div>

      <div v-if="temperatureField !== null && temperatureSlot !== null" class="flex min-w-0 flex-col gap-1">
        <NumberField
          :key="temperatureKey!"
          :field="TEMPERATURE"
          :value="temperatureField.shown"
          :id="temperatureSlot.id"
          :described-by="ariaDescribedBy(temperatureFaults.length > 0 ? `${temperatureSlot.id}-error` : '', temperatureSlot.described) ?? ''"
          :refused="temperatureFaults.length > 0"
          :min="temperatureField.min"
          :max="temperatureField.max"
          :off="temperatureField.off"
          short
          @update="setTemperature"
          @invalid="mark(temperatureKey!, $event)"
        />
        <FieldFaults :id="`${temperatureSlot.id}-error`" :lines="temperatureFaults" />
        <p :id="temperatureSlot.help!" :class="fieldHelpClass">{{ temperatureHelp }}</p>
        <WarnLine v-if="temperatureSlot.line !== null" warn wrap :id="temperatureSlot.changed">{{ temperatureSlot.line }}</WarnLine>
      </div>

      <div v-for="(one, at) in named" :key="one.setting.key" class="flex min-w-0 flex-col gap-1">
        <NumberField
          v-if="one.setting.kind === 'number'"
          :field="one.field"
          :value="valueAt(config, one.path)"
          :id="namedSlots[at]!.id"
          :described-by="namedSlots[at]!.described"
          :min="one.min"
          :max="one.max"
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
        <p v-if="namedSlots[at]!.help !== null" :id="namedSlots[at]!.help!" :class="fieldHelpClass">{{ one.setting.help }}</p>
        <WarnLine v-if="namedSlots[at]!.line !== null" warn wrap :id="namedSlots[at]!.changed">{{ namedSlots[at]!.line }}</WarnLine>
      </div>
    </div>
  </div>
</template>
