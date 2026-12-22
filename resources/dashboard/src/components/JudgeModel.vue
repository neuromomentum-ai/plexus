<script setup lang="ts">
import { lineIconClass } from '../style'
import { computed, ref } from 'vue'
import { withSetting } from '../graph/edit'
import type { OptionContext } from '../registry'
import type { Field, ModelDetail, Registry } from '../types'
import AddModelHere from './AddModelHere.vue'
import ChoiceField from './fields/ChoiceField.vue'
import { useFaults } from './fields/faults'
import ModelSettings from './fields/ModelSettings.vue'
import { followsModel, providerFor } from './fields/model'
import NumberField from './fields/NumberField.vue'
import { errorClass, noteClass } from './fields/style'
import { withField } from './fields/values'
import FieldFaults from './FieldFaults.vue'
import { has } from '../plain'

type Config = Record<string, unknown>

/**
 * The judge's model as a node's block: the four fields of `fields`, the model with no provider's default, then the
 * settings of the model. `faults` are the server's sentences by key (`model`, `max_tokens`, `temperature`, `options`).
 */
const props = defineProps<{ model: Config; fields: Field[]; registry: Registry | null; id: string; faults: Record<string, string[]> }>()
const emit = defineEmits<{ update: [model: Config]; added: [model: string]; invalid: [invalid: boolean] }>()

/** Models added beside the choice, held as models of Settings until the registry read again holds them. */
const added = ref<ModelDetail[]>([])
const withAdded = computed<Registry | null>(() => {
  const registry = props.registry
  const held = added.value.filter((one) => !(registry?.models ?? []).includes(one.model))

  if (registry === null || held.length === 0) {
    return registry
  }

  return { ...registry, models: [...registry.models, ...held.map((one) => one.model)], model_details: [...(registry.model_details ?? []).filter((detail) => !held.some((one) => one.model === detail.model)), ...held] }
})
const context = computed<OptionContext>(() => ({ registry: withAdded.value, knowledge: [], skills: [], graph: { nodes: [] } }))

const following = { followed: false }
const slotId = (field: Field): string => `${props.id}-${field.key}`
const helpId = (field: Field): string => `${slotId(field)}-help`
const errorId = (key: string): string => `${props.id}-${key}-error`
const said = (key: string): string[] => props.faults[key] ?? []
const valueOf = (field: Field): unknown => (has(props.model, field.key) ? props.model[field.key] : undefined)
const lacksModel = computed(() => typeof props.model.model !== 'string' || props.model.model === '')
const temperatureDrawn = computed(() => (withAdded.value?.model_details?.find((detail) => detail.model === props.model.model)?.temperature ?? null) !== null)
const waitingId = computed(() => `${props.id}-model-waits`)
const waits = (field: Field): boolean => field.key === 'model' && lacksModel.value
const describedOf = (field: Field): string => [waits(field) ? waitingId.value : '', field.help === undefined || field.help === '' ? '' : helpId(field), said(field.key).length > 0 ? errorId(field.key) : ''].filter((part) => part !== '').join(' ')

const { mark } = useFaults((invalid) => emit('invalid', invalid))

function set(field: Field, value: unknown): void {
  emit('update', withField(props.model, field, value, { set: false, value: undefined }))
}

/** The model chosen, with the provider that follows it, in one change. */
function setModel(field: Field, value: unknown): void {
  const next = withField(props.model, field, value, { set: false, value: undefined })
  const details = withAdded.value?.model_details ?? []
  const held = { provider: props.model.provider, was: typeof props.model.model === 'string' ? props.model.model : null, followed: following.followed }
  const provider = providerFor(value, details, withAdded.value?.providers ?? [], held)

  following.followed = followsModel(details, held)
  emit('update', provider === 'keep' ? next : withSetting(next, 'provider', provider))
}

function setProvider(field: Field, value: unknown): void {
  following.followed = false
  set(field, value)
}

function modelAdded(field: Field, model: string, provider: string): void {
  added.value = [...added.value.filter((one) => one.model !== model), { model, provider, temperature: null, by_sdk: false, off: false }]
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
        :field="{ ...field, label: 'Its model' }"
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
      <p v-if="field.help !== undefined && field.help !== ''" :id="helpId(field)" :class="[noteClass, 'text-muted']">{{ field.help }}</p>
      <p v-if="waits(field)" :id="waitingId" :class="errorClass">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" :class="lineIconClass"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">Choose a model for the judge.</span>
      </p>
      <FieldFaults :id="errorId(field.key)" :lines="said(field.key)" />
    </div>
    </div>
    <ModelSettings :model="model.model" :provider="model.provider" :config="model" :registry="withAdded" temperature :stored="null" :version-number="0" :id="`${id}-settings`" :faults="faults" :temperature-id="`${id}-temperature`" @update="emit('update', $event)" @invalid="mark('\u0000settings', $event)" />
    <div :id="`${id}-options`" tabindex="-1">
      <FieldFaults :id="errorId('options')" :lines="[...(temperatureDrawn ? [] : said('temperature')), ...said('options')]" />
    </div>
  </div>
</template>
