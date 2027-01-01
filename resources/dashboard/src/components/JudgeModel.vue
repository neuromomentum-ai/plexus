<script setup lang="ts">
import { ariaDescribedBy } from './fields/ids'
import { computed } from 'vue'
import type { OptionContext } from '../registry'
import type { Field, Registry } from '../types'
import AddModelHere from './AddModelHere.vue'
import ChoiceField from './fields/ChoiceField.vue'
import { changesOf, type Change } from './fields/changes'
import { useFaults } from './fields/faults'
import { KEPT_FAULT, partOfJudge, type Part } from './fields/keptText'
import { modelTakesTemperature } from './fields/model'
import ModelSettings from './fields/ModelSettings.vue'
import { useAddedModels } from './fields/addedModels'
import NumberField from './fields/NumberField.vue'
import { fieldHelpClass } from './fields/style'
import { JUDGE_BLOCK, withField } from './fields/values'
import FieldFaults from './FieldFaults.vue'
import { has, sentence } from '../plain'
import ErrorLine from './ErrorLine.vue'
import KeptTexts from './KeptTexts.vue'

type Config = Record<string, unknown>

/**
 * The judge's model as a node's block: the four fields of `fields`, the model with no provider's default, then the
 * settings of the model. `faults` are the server's sentences by key (`model`, `max_tokens`, `temperature`, `options`).
 */
const props = defineProps<{ model: Config; fields: Field[]; registry: Registry | null; id: string; faults: Record<string, string[]> }>()
const emit = defineEmits<{ update: [model: Config]; added: [model: string]; invalid: [invalid: boolean] }>()

const following = { followed: false }
const { withAdded, hold, withProvider } = useAddedModels(() => props.registry, following)
const context = computed<OptionContext>(() => ({ registry: withAdded.value, knowledge: [], skills: [], graph: { nodes: [] } }))

const slotId = (field: Field): string => `${props.id}-${field.key}`
const helpId = (field: Field): string => `${slotId(field)}-help`
const errorId = (key: string): string => `${props.id}-${key}-error`
const said = (key: string): string[] => props.faults[key] ?? []
const valueOf = (field: Field): unknown => (has(props.model, field.key) ? props.model[field.key] : undefined)
/** The model's field as its choice says it. */
const modelField = computed(() => ({ ...props.fields.find((field) => field.key === 'model')!, label: 'Its model' }))
const lacksModel = computed(() => sentence(props.model.model) === null)
const temperatureDrawn = computed(() => modelTakesTemperature(props.model.model, withAdded.value))
const waitingId = computed(() => `${props.id}-model-waits`)
const waits = (field: Field): boolean => field.key === 'model' && lacksModel.value
const describedOf = (field: Field): string => ariaDescribedBy(
  waits(field) ? waitingId.value : '',
  said(field.key).length > 0 ? errorId(field.key) : '',
  field.help === undefined || field.help === '' ? '' : helpId(field),
) ?? ''

const keptPart = (): Part => partOfJudge(props.fields, props.model.model, withAdded.value)

const { mark } = useFaults((invalid) => emit('invalid', invalid))

const made = changesOf(() => props.model)
const send = (change: Change<Config>): void => emit('update', made(change))

function set(field: Field, value: unknown): void {
  send((now) => withField(now, field, value, { set: false, value: undefined }))
}

/** The model chosen, with the provider that follows it, in one change. */
function setModel(field: Field, value: unknown): void {
  send((now) => withProvider(now, withField(now, field, value, { set: false, value: undefined }), value))
}

function setProvider(field: Field, value: unknown): void {
  following.followed = false
  set(field, value)
}

function modelAdded(field: Field, model: string, provider: string): void {
  hold(model, provider)
  setModel(field, model)
  emit('added', model)
}
</script>

<template>
  <div class="flex min-w-0 flex-col gap-3">
    <div class="flex min-w-0 flex-wrap gap-x-3 gap-y-3">
      <div v-for="field in fields" :id="slotId(field) + '-place'" :key="field.key" :class="['flex min-w-0 flex-col gap-1', field.kind === 'number' ? 'w-full sm:w-[calc(50%-6px)]' : 'w-full']">
        <ChoiceField
          v-if="field.key === 'model' && field.options === 'models'"
          :field="modelField"
          :value="valueOf(field)"
          :id="slotId(field)"
          :described-by="describedOf(field)"
          :context="context"
          require-model
          :refused="said(field.key).length > 0 || waits(field)"
          @update="setModel(field, $event)"
        />
        <ChoiceField v-else-if="field.kind === 'choice'" :field="field" :value="valueOf(field)" :id="slotId(field)" :described-by="describedOf(field)" :context="context" :refused="said(field.key).length > 0" @update="setProvider(field, $event)" />
        <NumberField
          v-else-if="field.kind === 'number'"
          :field="field"
          :value="valueOf(field)"
          :id="slotId(field)"
          :described-by="describedOf(field)"
          :refused="said(field.key).length > 0"
          @update="set(field, $event)"
          @invalid="mark(field.key, $event)"
        />
        <AddModelHere v-if="field.key === 'model'" :registry="registry" @added="(model: string, provider: string) => modelAdded(field, model, provider)" />
        <ErrorLine v-if="waits(field)" :id="waitingId">Choose a model for the judge.</ErrorLine>
        <FieldFaults :id="errorId(field.key)" :lines="said(field.key)" />
        <p v-if="field.help !== undefined && field.help !== ''" :id="helpId(field)" :class="fieldHelpClass">{{ field.help }}</p>
      </div>
    </div>
    <ModelSettings :model="model.model" :provider="model.provider" :config="model" :registry="withAdded" temperature :stored="null" :version-number="0" :id="`${id}-${JUDGE_BLOCK}`" :faults="faults" :temperature-id="`${id}-temperature`" @update="send" @invalid="mark('\u0000settings', $event)" />
    <KeptTexts :id="`${id}-kept`" :stem="`${id}-`" :part="keptPart" @invalid="mark(KEPT_FAULT, $event)" />
    <div :id="`${id}-options`" tabindex="-1">
      <FieldFaults :id="errorId('options')" :lines="[...(temperatureDrawn ? [] : said('temperature')), ...said('options')]" />
    </div>
  </div>
</template>
