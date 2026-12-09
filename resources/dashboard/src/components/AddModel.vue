<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { ApiError, patch, post } from '../api'
import { addBody, changeBody, modelForm, modelPath, outcomeOf, PRICE_KEYS, problemLines, SETTINGS, type ModelForm, type Outcome } from '../settings/page'
import type { CatalogEntry, ProviderStatus } from '../types'
import { borderOf } from './fields/style'

/**
 * The dialog of a model of the catalog, J2: "Add a model" with its id, provider, four prices and whether it is the default
 * for new nodes; opened with a model, the same fields of that model to change, and whether it is turned off. It sends
 * the stamp the page read; the server says what is wrong, listed above the buttons after each field's label, and the
 * fields it names are marked. While the request is in flight the dialog cannot be closed. A save closes it and tells the
 * page, which reads the settings again.
 */
const props = defineProps<{ providers: ProviderStatus[]; stamp: string }>()
const emit = defineEmits<{ saved: [words: string]; stale: [sentence: string] }>()

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
// The dialog's contents exist only while it is open, so each opening starts from the model's fields and no sentences.
const shown = ref(false)
const editing = ref<CatalogEntry | null>(null)
const form = ref<ModelForm>(modelForm(null))
const outcome = ref<Outcome | null>(null)
const busy = ref(false)
let opener: Element | null = null

/** The providers to choose from, the one the model names kept when config/ai.php does not name it. */
const choices = computed(() => {
  const named = props.providers.map((provider) => ({ value: provider.name, label: provider.set ? provider.name : `${provider.name} (${SETTINGS.noKey})` }))

  return named.some((choice) => choice.value === form.value.provider)
    ? named
    : [{ value: form.value.provider, label: form.value.provider === '' ? SETTINGS.unknownProvider : form.value.provider }, ...named]
})

const lines = computed(() => (outcome.value === null ? [] : problemLines(outcome.value.fields)))
const said = computed(() => (outcome.value === null ? [] : lines.value.length > 0 ? lines.value : outcome.value.alert === null ? [] : [outcome.value.alert]))
const invalid = (field: string) => (outcome.value?.fields[field] !== undefined ? 'true' : undefined)

async function open(model: CatalogEntry | null = null): Promise<void> {
  opener = document.activeElement
  editing.value = model
  const provider = props.providers.find((one) => one.default)?.name ?? props.providers[0]?.name ?? ''
  form.value = modelForm(model, provider)
  outcome.value = null
  busy.value = false
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  // The id when a model is added; its provider when one is edited, whose id is not changed.
  document.getElementById(`${ids}-${model === null ? 'model' : 'provider'}`)?.focus()
}

function typed(field: string): void {
  if (outcome.value !== null && outcome.value.fields[field] !== undefined) {
    const fields = { ...outcome.value.fields }
    delete fields[field]
    outcome.value = { ...outcome.value, fields }
  }
}

function cancel(event: Event): void {
  // Escape while the request is in flight: the answer decides what happens next.
  if (busy.value) {
    event.preventDefault()
  }
}

function closed(): void {
  if (dialog.value?.open === true) {
    return
  }

  if (busy.value) {
    dialog.value?.showModal()

    return
  }

  shown.value = false

  if (opener instanceof HTMLElement && opener.isConnected) {
    opener.focus()
  }

  opener = null
}

function dismiss(): void {
  if (!busy.value) {
    dialog.value?.close()
  }
}

async function submit(): Promise<void> {
  if (busy.value) {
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
    result = error instanceof ApiError ? outcomeOf(error.status, error.body) : outcomeOf(0, null)
  }

  busy.value = false

  if (result.saved) {
    dialog.value?.close()
    emit('saved', model === null ? SETTINGS.modelAdded(form.value.model.trim()) : SETTINGS.modelSaved(model.model))

    return
  }

  outcome.value = result

  if (result.stale) {
    // The page offers "Read them again"; the dialog's fields would be saved over what another saved.
    dialog.value?.close()
    emit('stale', result.alert ?? SETTINGS.stale)

    return
  }

  await nextTick()
  alertBox.value?.focus()
}

defineExpose({ open })

const labelClass = 'font-semibold'
const inputClass = 'box-border h-9 w-full min-w-0 rounded-lg border border-solid bg-surface px-2.5 text-ink'
const priceLabel = (key: (typeof PRICE_KEYS)[number]) =>
  key === 'input' ? SETTINGS.input : key === 'output' ? SETTINGS.output : key === 'cache_read' ? SETTINGS.cacheRead : SETTINGS.cacheWrite
</script>

<template>
  <dialog
    ref="dialog"
    class="m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),512px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.45)]"
    :aria-labelledby="`${ids}-heading`"
    @cancel="cancel"
    @close="closed"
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
