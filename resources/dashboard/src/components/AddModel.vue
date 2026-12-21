<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { failureOf, patch, post } from '../api'
import {
  addBody,
  changeBody,
  highestOf,
  highestText,
  modelForm,
  modelPath,
  outcomeOf,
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
import { borderOf, errorClass, shortClass } from './fields/style'
import { DIALOG_CLASS, useModal } from './modal'

/**
 * The dialog of a model of the catalog: "Add a model", or a model's fields to change, whether it is turned off and its
 * highest temperature. It sends the stamp the page read. The server's problems are listed above the buttons, a
 * temperature's under its field. It stays open while a request is in flight. A save closes it; the page reads again.
 */
const props = defineProps<{ providers: ProviderStatus[]; stamp: string }>()
/** `saved` says what was done, the model's id and its provider. */
const emit = defineEmits<{ saved: [words: string, model: string, provider: string]; stale: [sentence: string] }>()

const ids = useId()
const modal = useModal()
// The dialog's contents exist only while it is open, so each opening starts from the model's fields and no sentences.
const { dialog, shown, busy, dismiss } = modal
const alertBox = ref<HTMLElement | null>(null)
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
  if (outcome.value !== null && outcome.value.fields[field] !== undefined) {
    const fields = { ...outcome.value.fields }
    delete fields[field]
    outcome.value = { ...outcome.value, fields }
  }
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
  let result: Outcome

  try {
    await (model === null
      ? post('settings/models', { ...addBody(form.value), stamp: props.stamp })
      : patch(modelPath(model.model), { ...changeBody(model, form.value), stamp: props.stamp }))
    result = outcomeOf(200, null)
  } catch (error) {
    const fault = failureOf(error)
    result = outcomeOf(fault.status, fault.body)
  }

  busy.value = false

  if (result.saved) {
    modal.close()
    emit('saved', model === null ? SETTINGS.modelAdded(form.value.model.trim()) : SETTINGS.modelSaved(model.model), model === null ? form.value.model.trim() : model.model, form.value.provider)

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
  const refusal = alertBox.value ?? temperatureBox()
  refusal?.focus()
}

const temperatureBox = (): HTMLElement | null => document.getElementById(`${ids}-temperature`)

defineExpose({ open })

const labelClass = 'font-semibold'
const inputOf = (width: string): string => `box-border h-9 ${width} min-w-0 rounded-lg border border-solid bg-surface px-2.5 text-ink`
const inputClass = inputOf('w-full')
const priceLabel = (key: (typeof PRICE_KEYS)[number]) =>
  key === 'input' ? SETTINGS.input : key === 'output' ? SETTINGS.output : key === 'cache_read' ? SETTINGS.cacheRead : SETTINGS.cacheWrite
</script>

<template>
  <dialog
    ref="dialog"
    :class="[DIALOG_CLASS, 'w-[min(calc(100vw-2rem),512px)]']"
    :aria-labelledby="`${ids}-heading`"
    @cancel="modal.cancel"
    @close="modal.closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-6 max-sm:p-4" novalidate @submit.prevent="submit">
      <div class="flex flex-col gap-1">
        <h2 :id="`${ids}-heading`" class="m-0 text-lg font-bold leading-[26px] [overflow-wrap:anywhere]">{{ editing === null ? SETTINGS.addModel : SETTINGS.editHeading(editing.model) }}</h2>
        <p class="m-0 text-muted">{{ editing === null ? SETTINGS.addLead : SETTINGS.editLead }}</p>
      </div>

      <div v-if="editing === null" class="flex min-w-0 flex-col gap-1">
        <label :for="`${ids}-model`" :class="labelClass">{{ SETTINGS.modelId }}</label>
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
        <label :for="`${ids}-provider`" :class="labelClass">Provider</label>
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

      <fieldset class="m-0 flex min-w-0 flex-col gap-2 border-0 p-0" :aria-describedby="`${ids}-prices-help`">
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
        <p :id="`${ids}-prices-help`" class="m-0 text-muted">{{ SETTINGS.pricesHelp }}</p>
      </fieldset>

      <div v-if="temperatureDrawn" class="flex min-w-0 flex-col gap-1">
        <label :for="`${ids}-temperature`" :class="labelClass">{{ SETTINGS.highestTemperature }}</label>
        <input
          :id="`${ids}-temperature`"
          v-model="form.temperature"
          type="text"
          inputmode="decimal"
          autocomplete="off"
          :aria-invalid="temperatureFaults.length > 0 ? 'true' : undefined"
          :aria-describedby="`${ids}-temperature-help`"
          :class="[inputOf(shortClass), borderOf(temperatureFaults.length > 0)]"
          @input="typed('temperature')"
        />
        <p v-if="temperatureFaults.length === 0" :id="`${ids}-temperature-help`" class="m-0 text-muted">{{ SETTINGS.temperatureHelp }}</p>
        <!-- The help said as the fault of a text that is no number from 0 to 2, or the server's refusal in its place. -->
        <div v-else :id="`${ids}-temperature-help`" class="flex min-w-0 flex-col gap-1">
          <p v-for="(line, at) in temperatureFaults" :key="at" :class="errorClass">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
          </p>
        </div>
      </div>
      <div v-else class="flex min-w-0 flex-col gap-1">
        <p class="m-0 text-muted">{{ sdkWords(rule) }}</p>
        <p v-if="goes !== null" class="m-0 text-muted">{{ goes }}</p>
      </div>

      <label class="flex min-h-7 cursor-pointer items-start gap-2">
        <input v-model="form.default" type="checkbox" class="m-0 mt-0.5 size-4 flex-none cursor-pointer accent-ink" @change="typed('default')" />
        <span>{{ SETTINGS.makeDefault }}</span>
      </label>
      <label v-if="editing !== null" class="flex min-h-7 cursor-pointer items-start gap-2">
        <input v-model="form.off" type="checkbox" class="m-0 mt-0.5 size-4 flex-none cursor-pointer accent-ink" @change="typed('off')" />
        <span>{{ SETTINGS.turnItOff }}</span>
      </label>

      <!-- The refusal, each sentence after its field's label; focus is moved to it. -->
      <div v-if="said.length > 0" ref="alertBox" role="alert" tabindex="-1" class="flex min-w-0 flex-col gap-1 rounded-lg bg-fail-tint px-3 py-2.5 text-fail-ink">
        <p v-for="(line, at) in said" :key="at" class="m-0 [overflow-wrap:anywhere]">{{ line }}</p>
      </div>

      <div class="flex flex-wrap justify-end gap-2.5">
        <button
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-[38px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink"
          @click="dismiss"
        >
          {{ SETTINGS.cancel }}
        </button>
        <button type="submit" :aria-disabled="busy ? 'true' : undefined" class="h-[38px] cursor-pointer rounded-lg border border-solid border-accent bg-accent px-4 font-semibold text-surface">
          {{ editing === null ? SETTINGS.addTheModel : SETTINGS.saveTheModel }}
        </button>
      </div>
    </form>
  </dialog>
</template>
