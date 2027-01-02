<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { patch, post } from '../api'
import {
  addBody,
  changeBody,
  highestOf,
  highestText,
  modelForm,
  modelPath,
  outcomeOfCall,
  PRICE_KEYS,
  problemLines,
  sdkWords,
  SETTINGS,
  takenAway,
  temperatureRule,
  type ModelForm,
  type Outcome,
} from '../settings/page'
import type { CatalogEntry, ProviderStatus } from '../types'
import { fieldHelpClass, borderOf, checkClass } from './fields/style'
import { useModal } from './modal'
import SettingsDialog from './SettingsDialog.vue'
import { withoutSaidAt } from '../plain'
import { formLabelClass, bareSetOf, inputClass } from '../style'
import DialogField from './DialogField.vue'

/**
 * The dialog of a model of the catalog: "Add a model", or a model's fields to change, whether it is turned off and its
 * highest temperature. It sends the stamp the page read. The server's problems are listed above the buttons, a
 * temperature's under its field. It stays open while a request is in flight. A save closes it; the page reads again.
 */
const props = defineProps<{ providers: ProviderStatus[]; stamp: string }>()
/** `saved` says what was done, the model's id, its provider and the stamp the settings have by it. */
const emit = defineEmits<{ saved: [words: string, model: string, provider: string, stamp: string | undefined]; stale: [sentence: string] }>()

const ids = useId()
const modal = useModal()
// The dialog's contents exist only while it is open, so each opening starts from the model's fields and no sentences.
const { busy } = modal
const shell = ref<InstanceType<typeof SettingsDialog> | null>(null)
const editing = ref<CatalogEntry | null>(null)
const form = ref<ModelForm>(modelForm(null))
const outcome = ref<Outcome | null>(null)

/** The providers to choose from, the one the model names kept when config/ai.php does not name it. */
const choices = computed(() => {
  const named = props.providers.map((provider) => ({ value: provider.name, label: provider.set ? provider.name : `${provider.name} (${SETTINGS.noKey})` }))

  return named.some((choice) => choice.value === form.value.provider)
    ? named
    : [{ value: form.value.provider, label: form.value.provider === '' ? SETTINGS.unknownProvider : form.value.provider }, ...named]
})

// The highest temperature is drawn where the SDK does not decide it; where it does, its place says what the SDK sends.
const rule = computed(() => temperatureRule(editing.value, form.value))
const temperatureDrawn = computed(() => !rule.value.decides)
// A number set here that the save takes away while the SDK decides, said under the SDK's sentence.
const goes = computed(() => {
  const number = takenAway(editing.value, form.value)

  return number === null ? null : SETTINGS.takenAway(highestText({ temperature: number }))
})
const temperatureBad = computed(() => temperatureDrawn.value && highestOf(form.value.temperature) === undefined)
// The server's refusals of the temperature are said under the field while it is drawn, else among those of no field.
const temperatureRefused = computed(() => (temperatureDrawn.value ? (outcome.value?.fields.temperature ?? []) : []))
const temperatureFaults = computed(() => (temperatureRefused.value.length > 0 ? temperatureRefused.value : temperatureBad.value ? [SETTINGS.temperatureHelp] : []))

const lines = computed(() =>
  outcome.value === null ? [] : problemLines(Object.fromEntries(Object.entries(outcome.value.fields).filter(([field]) => field !== 'temperature' || !temperatureDrawn.value))),
)
const said = computed(() =>
  outcome.value === null ? [] : lines.value.length > 0 ? lines.value : outcome.value.alert === null || temperatureRefused.value.length > 0 ? [] : [outcome.value.alert],
)
const invalid = (field: string) => (outcome.value?.fields[field] !== undefined ? 'true' : undefined)

async function open(model: CatalogEntry | null = null): Promise<void> {
  editing.value = model
  const provider = props.providers.find((one) => one.default)?.name ?? props.providers[0]?.name ?? ''
  form.value = modelForm(model, provider)
  outcome.value = null
  // The id when a model is added; its provider when one is edited, whose id is not changed.
  await modal.show(() => document.getElementById(`${ids}-${model === null ? 'model' : 'provider'}`))
}

function typed(field: string): void {
  outcome.value = withoutSaidAt(outcome.value, field)
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  if (temperatureBad.value) {
    temperatureBox()?.focus()

    return
  }

  busy.value = true
  const model = editing.value
  const result = await outcomeOfCall(() =>
    model === null
      ? post('settings/models', { ...addBody(form.value), stamp: props.stamp })
      : patch(modelPath(model.model), { ...changeBody(model, form.value), stamp: props.stamp }),
  )

  busy.value = false

  if (result.saved) {
    modal.close()
    emit('saved', model === null ? SETTINGS.modelAdded(form.value.model.trim()) : SETTINGS.modelSaved(model.model), model === null ? form.value.model.trim() : model.model, form.value.provider, result.stamp)

    return
  }

  outcome.value = result

  if (result.stale) {
    // The page offers "Read them again"; the dialog's fields would be saved over what another saved.
    modal.close()
    emit('stale', result.alert ?? SETTINGS.stale)

    return
  }

  await nextTick()
  // A refusal said only under the temperature's field takes the focus there.
  const refusal = shell.value?.alertBox ?? temperatureBox()
  refusal?.focus()
}

const temperatureBox = (): HTMLElement | null => document.getElementById(`${ids}-temperature`)

defineExpose({ open })

const priceLabel = (key: (typeof PRICE_KEYS)[number]) =>
  key === 'input' ? SETTINGS.input : key === 'output' ? SETTINGS.output : key === 'cache_read' ? SETTINGS.cacheRead : SETTINGS.cacheWrite
</script>

<template>
  <!-- A refusal is said with each sentence after its field's label. -->
  <SettingsDialog
    :id="ids"
    ref="shell"
    :modal="modal"
    :heading="editing === null ? SETTINGS.addModel : SETTINGS.editHeading(editing.model)"
    :lead="editing === null ? SETTINGS.addLead : SETTINGS.editLead"
    :said="said"
    :cancel="SETTINGS.cancel"
    :save="editing === null ? SETTINGS.addTheModel : SETTINGS.saveTheModel"
    @submit="submit"
  >
    <div v-if="editing === null" class="flex min-w-0 flex-col gap-1">
      <label :for="`${ids}-model`" :class="formLabelClass">{{ SETTINGS.modelId }}</label>
      <input
        :id="`${ids}-model`"
        v-model="form.model"
        type="text"
        spellcheck="false"
        autocomplete="off"
        autocapitalize="off"
        :aria-invalid="invalid('model')"
        :class="[inputClass, borderOf(invalid('model') === 'true'), 'font-mono text-[13px]']"
        @input="typed('model')"
      />
    </div>

    <div class="flex min-w-0 flex-col gap-1">
      <label :for="`${ids}-provider`" :class="formLabelClass">Provider</label>
      <select
        v-if="providers.length > 0"
        :id="`${ids}-provider`"
        v-model="form.provider"
        :aria-invalid="invalid('provider')"
        :class="[inputClass, borderOf(invalid('provider') === 'true')]"
        @change="typed('provider')"
      >
        <option v-for="choice in choices" :key="choice.value" :value="choice.value">{{ choice.label }}</option>
      </select>
      <!-- No provider is named in config/ai.php: the name is typed. -->
      <input
        v-else
        :id="`${ids}-provider`"
        v-model="form.provider"
        type="text"
        spellcheck="false"
        autocomplete="off"
        :aria-invalid="invalid('provider')"
        :class="[inputClass, borderOf(invalid('provider') === 'true'), 'font-mono text-[13px]']"
        @input="typed('provider')"
      />
    </div>

    <fieldset :class="bareSetOf('gap-2')" :aria-describedby="`${ids}-prices-help`">
      <legend class="mb-1 p-0 font-semibold">{{ SETTINGS.pricesLegend }}</legend>
      <div class="grid min-w-0 grid-cols-2 gap-x-3 gap-y-2.5">
        <div v-for="key in PRICE_KEYS" :key="key" class="flex min-w-0 flex-col gap-1">
          <label :for="`${ids}-${key}`" class="font-medium">{{ priceLabel(key) }}</label>
          <input
            :id="`${ids}-${key}`"
            v-model="form[key]"
            type="text"
            inputmode="decimal"
            autocomplete="off"
            :aria-invalid="invalid(`prices.${key}`)"
            :class="[inputClass, borderOf(invalid(`prices.${key}`) === 'true')]"
            @input="typed(`prices.${key}`)"
          />
        </div>
      </div>
      <p :id="`${ids}-prices-help`" :class="fieldHelpClass">{{ SETTINGS.pricesHelp }}</p>
    </fieldset>

    <!-- The help is said as the fault of a text that is no number from 0 to 2. -->
    <DialogField
      v-if="temperatureDrawn"
      :id="`${ids}-temperature`"
      v-model="form.temperature"
      :label="SETTINGS.highestTemperature"
      :help="SETTINGS.temperatureHelp"
      :faults="temperatureFaults"
      @update:model-value="typed('temperature')"
    />
    <div v-else class="flex min-w-0 flex-col gap-1">
      <p class="m-0 text-muted">{{ sdkWords(rule) }}</p>
      <p v-if="goes !== null" class="m-0 text-muted">{{ goes }}</p>
    </div>

    <label class="flex min-h-7 cursor-pointer items-start gap-2">
      <input v-model="form.default" type="checkbox" :class="[checkClass, 'mt-0.5']" @change="typed('default')" />
      <span>{{ SETTINGS.makeDefault }}</span>
    </label>
    <label v-if="editing !== null" class="flex min-h-7 cursor-pointer items-start gap-2">
      <input v-model="form.off" type="checkbox" :class="[checkClass, 'mt-0.5']" @change="typed('off')" />
      <span>{{ SETTINGS.turnItOff }}</span>
    </label>
  </SettingsDialog>
</template>
