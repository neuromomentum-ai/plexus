<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { ApiError, patch, put, remove } from '../api'
import AddModel from '../components/AddModel.vue'
import PageState from '../components/PageState.vue'
import { borderOf, errorClass } from '../components/fields/style'
import { useLeaving } from '../leaving'
import { focusHeading } from '../navigation'
import { useResource } from '../resource'
import {
  backLabel,
  bytesWords,
  CEILING,
  KEEPING,
  LABELS,
  LIMITS,
  modelBackLabel,
  modelPath,
  modelSource,
  offersBack,
  offInConfig,
  outcomeOf,
  priceText,
  providerModelsWords,
  SETTINGS,
  spentWords,
  toForm,
  usedByWords,
  valueSource,
  valuesToSend,
  valueText,
  wiringWords,
  type Outcome,
  type ValuesForm,
} from '../settings/page'
import type { CatalogEntry, PlexusSettings, SettingKey } from '../types'

/**
 * The application's settings, J1, at `/settings`: its providers and their keys (read only), the catalog of models with
 * their prices, the limits, keeping and mail, and the wiring (read only). The values are saved together with the stamp
 * the page read; each action of the catalog is saved at once. A save made by another meanwhile is said with "Read them
 * again", which reads the page anew and keeps nothing typed; a save that succeeds reads it anew too. One whom the
 * configurePlexus gate does not allow, and every reader while the settings' tables are missing, reads it all and
 * changes nothing. Below `lg` the catalog is a list and below `md` the providers are lines, as J4 draws the phone.
 */
const ids = useId()
const { data, state, reload } = useResource<PlexusSettings>(() => 'settings')

const editable = computed(() => data.value !== null && data.value.can.configure && data.value.migrated)

const blank: ValuesForm = { max_prompt_bytes: '', max_steps: '', 'evaluations.monthly_limit_usd': '', retention_days: '', abandoned_minutes: '', 'digest.to': '' }
const opened = ref<ValuesForm>({ ...blank })
const form = ref<ValuesForm>({ ...blank })
const back = ref<Partial<Record<SettingKey, boolean>>>({})
const outcome = ref<Outcome | null>(null)
const said = ref('')
const busy = ref(false)
let fresh = true

/**
 * The fields start from the values as read. Read again after an action of the catalog, a field not typed in follows the
 * value read and one typed in is kept; read again after a save or "Read them again", every field starts anew.
 */
watch(
  data,
  (shown) => {
    if (shown === null) {
      return
    }

    const next = toForm(shown.values)

    if (fresh) {
      form.value = next
      back.value = {}
      outcome.value = null
    } else {
      for (const key of [...LIMITS, ...KEEPING]) {
        if (form.value[key] === opened.value[key] && back.value[key] !== true) {
          form.value[key] = next[key]
        }
      }
    }

    opened.value = { ...next }
    fresh = false
  },
  // At once, so that what a read sets is in the fields when the read's caller goes on.
  { immediate: true, flush: 'sync' },
)

const edited = computed(() => Object.values(back.value).some(Boolean) || JSON.stringify(form.value) !== JSON.stringify(opened.value))

useLeaving(() => (editable.value && edited.value && !busy.value ? SETTINGS.leaveQuestion : null))

const idOf = (key: SettingKey) => `${ids}-${key.replace(/\./g, '-')}`
const errorsOf = (key: SettingKey): string[] => outcome.value?.fields[key] ?? []
const helpOf = (key: SettingKey): string => {
  const shown = data.value?.values[key]

  if (shown === undefined) {
    return ''
  }

  const help =
    key === 'max_prompt_bytes'
      ? [bytesWords(shown.value) === '' ? '' : `${bytesWords(shown.value)}.`, SETTINGS.bytesHelp]
      : key === CEILING
        ? [shown.spent === undefined ? '' : spentWords(shown.spent), SETTINGS.ceilingHelp]
        : key === 'retention_days'
          ? [SETTINGS.retentionHelp]
          : key === 'digest.to'
            ? [SETTINGS.digestHelp]
            : []

  return [back.value[key] === true ? SETTINGS.backOnSave : '', ...help].filter((part) => part !== '').join(' ')
}
const described = (key: SettingKey) => [helpOf(key) === '' ? '' : `${idOf(key)}-help`, errorsOf(key).length > 0 ? `${idOf(key)}-error` : ''].filter((part) => part !== '').join(' ') || undefined

/** Where the field's value comes from, as its chip says it now: going back says config, an empty field the config turns off says so. */
function sourceOf(key: SettingKey): { text: string; here: boolean } {
  const shown = data.value!.values[key]

  if (back.value[key] === true) {
    return { text: shown.config === null ? SETTINGS.offInConfig : 'config', here: false }
  }

  return offInConfig(shown) ? { text: SETTINGS.offInConfig, here: false } : { text: valueSource(shown), here: shown.from === 'here' }
}

function typed(key: SettingKey): void {
  if (back.value[key] === true) {
    back.value = { ...back.value, [key]: false }
  }

  if (outcome.value !== null && outcome.value.fields[key] !== undefined) {
    const fields = { ...outcome.value.fields }
    delete fields[key]
    outcome.value = { ...outcome.value, fields }
  }
}

async function goBack(key: SettingKey): Promise<void> {
  const config = data.value!.values[key].config
  back.value = { ...back.value, [key]: true }
  form.value[key] = valueText(key, config)
  await nextTick()
  document.getElementById(idOf(key))?.focus()
}

const alertBox = ref<HTMLElement | null>(null)
/** A refusal's sentences of no field the page shows (the stamp, a key it does not know): said in the alert. */
const unplaced = computed(() =>
  Object.entries(outcome.value?.fields ?? {})
    .filter(([key]) => !([...LIMITS, ...KEEPING] as string[]).includes(key))
    .flatMap(([, lines]) => lines),
)

async function save(): Promise<void> {
  if (busy.value || data.value === null || !editable.value) {
    return
  }

  busy.value = true
  said.value = ''
  let result: Outcome

  try {
    await put('settings', { stamp: data.value.stamp, values: valuesToSend(data.value.values, form.value, back.value) })
    result = outcomeOf(200, null)
  } catch (error) {
    result = error instanceof ApiError ? outcomeOf(error.status, error.body) : outcomeOf(0, null)
  }

  busy.value = false

  if (result.saved) {
    fresh = true
    outcome.value = null
    await reload(true)
    said.value = SETTINGS.saved

    return
  }

  outcome.value = result
  await nextTick()
  alertBox.value?.focus()
}

/** After a stale save: the page as it is now, and nothing typed kept. A read that fails says so and keeps the button. */
async function readAgain(): Promise<void> {
  const before = data.value
  fresh = true
  await reload(true)

  if (data.value === before) {
    fresh = false
    outcome.value = outcome.value === null ? null : { ...outcome.value, alert: SETTINGS.rereadFailed }
    modelOutcome.value = modelOutcome.value === null ? null : { ...modelOutcome.value, alert: SETTINGS.rereadFailed }

    return
  }

  outcome.value = null
  modelOutcome.value = null
  said.value = ''
  modelSaid.value = ''
  const main = document.querySelector('main')

  if (main !== null) {
    await focusHeading(main)
  }
}

// The catalog: each action is saved at once with the stamp the page read, then the page is read again.
const dialog = ref<InstanceType<typeof AddModel> | null>(null)
const modelOutcome = ref<Outcome | null>(null)
const modelSaid = ref('')
const modelBusy = ref(false)
const modelAlert = ref<HTMLElement | null>(null)

async function modelDone(words: string): Promise<void> {
  modelOutcome.value = null
  await reload(true)
  modelSaid.value = words
}

async function modelRefused(result: Outcome): Promise<void> {
  modelSaid.value = ''
  modelOutcome.value = result
  await nextTick()
  modelAlert.value?.focus()
}

async function act(model: CatalogEntry, action: 'on' | 'back' | 'remove'): Promise<void> {
  if (modelBusy.value || data.value === null || !editable.value) {
    return
  }

  modelBusy.value = true
  modelSaid.value = ''
  const path = modelPath(model.model)
  const stamp = data.value.stamp
  let result: Outcome

  try {
    await (action === 'remove' ? remove(path, { stamp }) : patch(path, action === 'on' ? { off: false, stamp } : { back: true, stamp }))
    result = outcomeOf(200, null)
  } catch (error) {
    result = error instanceof ApiError ? outcomeOf(error.status, error.body) : outcomeOf(0, null)
  }

  modelBusy.value = false

  if (result.saved) {
    await modelDone(action === 'remove' ? SETTINGS.modelRemoved(model.model) : action === 'back' ? SETTINGS.modelBack(model.model) : SETTINGS.modelSaved(model.model))
  } else {
    await modelRefused(result)
  }
}

const stale = (sentence: string) => modelRefused({ saved: false, stale: true, alert: sentence, fields: {} })

const wiring = computed(() => (data.value === null ? null : wiringWords(data.value.wiring)))
const priced = (model: CatalogEntry, key: 'input' | 'output' | 'cache_read') => (model.prices === null ? SETTINGS.noPrice : priceText(model.prices[key]))
const priceLine = (model: CatalogEntry) => (model.prices === null ? SETTINGS.noPrice : `${priceText(model.prices.input)} in / ${priceText(model.prices.output)} out`)

const sectionBase = 'flex min-w-0 flex-col gap-3 rounded-xl border border-line px-6 py-5 max-sm:px-4 max-sm:py-4'
const sectionClass = `${sectionBase} bg-surface`
const headingClass = 'm-0 text-base font-semibold leading-6'
const leadClass = 'm-0 max-w-[80ch] text-muted'
const chipClass = 'inline-flex h-[22px] items-center whitespace-nowrap rounded-full px-2 text-[12px] font-medium'
const configChip = `${chipClass} bg-badge text-muted`
const hereChip = `${chipClass} bg-fail-tint text-fail-ink`
const plexusChip = `${chipClass} border border-dashed border-line-strong bg-badge text-muted`
const defaultChip = `${chipClass} bg-ink text-surface`
const modelChip = (model: CatalogEntry) => (model.added || model.from === 'here' ? hereChip : model.from === 'config' ? configChip : plexusChip)
const buttonClass = 'box-border h-8 cursor-pointer whitespace-nowrap rounded-lg border border-solid border-line-strong bg-surface px-3 font-semibold text-ink max-lg:h-9'
// The button back to the config names the config's value, which may be long (the digest's addresses): it wraps.
const backClass = 'box-border min-h-8 max-w-full cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 py-1 text-left font-semibold text-ink [overflow-wrap:anywhere] max-lg:min-h-9'
const cellClass = 'px-3 py-2 align-middle first:pl-0 last:pr-0'
const headClass = `${cellClass} font-medium text-muted`
const inputClass = 'box-border h-9 w-full min-w-0 rounded-lg border border-solid px-2.5 text-ink max-sm:h-10'
const refusalClass = 'flex min-w-0 flex-col items-start gap-2 rounded-lg bg-fail-tint px-3 py-2.5 text-fail-ink'
</script>

<template>
  <div class="flex w-full max-w-[1120px] min-w-0 flex-col gap-5 max-sm:gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3 max-sm:flex-col max-sm:items-start max-sm:gap-2">
      <div class="flex min-w-0 flex-col gap-1.5">
        <h1 class="m-0 text-2xl font-bold leading-8 max-sm:text-[22px] max-sm:leading-[30px]">{{ SETTINGS.heading }}</h1>
        <p class="m-0 max-w-[80ch] text-muted max-sm:hidden">
          What this application runs with. A value set here is used instead of the one in <span class="font-mono text-[13px]">config/plexus.php</span> from the next run on, with no new version; "Back to config" uses the file's again. Keys and the application's own wiring stay in its files.
        </p>
      </div>
      <RouterLink
        :to="{ name: 'settings-history' }"
        class="box-border flex h-9 flex-none items-center rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink no-underline max-sm:px-3"
      >
        {{ SETTINGS.changes }}
      </RouterLink>
    </div>

    <PageState :state="state">
      <template v-if="data">
        <p v-if="!data.migrated" class="m-0 rounded-lg bg-fail-tint px-3 py-2.5 text-fail-ink">{{ SETTINGS.unmigrated }}</p>
        <p v-else-if="!data.can.configure" class="m-0 text-muted">{{ SETTINGS.readOnly }}</p>

        <section :aria-labelledby="`${ids}-providers`" :class="sectionClass">
          <div class="flex flex-col gap-1">
            <h2 :id="`${ids}-providers`" :class="headingClass">{{ SETTINGS.providers }}</h2>
            <p :class="[leadClass, 'max-sm:hidden']">
              From <span class="font-mono text-[13px]">config/ai.php</span>. A key is read from the application's environment and never shown or kept here: only whether it is set, and its last four characters.
            </p>
          </div>
          <p v-if="data.providers.length === 0" class="m-0 text-muted">{{ SETTINGS.noProvider }}</p>
          <template v-else>
            <!-- From md, a table; narrower, a line for each provider, as J4 draws it. -->
            <table class="w-full border-collapse text-left max-md:hidden">
              <thead>
                <tr>
                  <th scope="col" :class="headClass">{{ SETTINGS.providerHead }}</th>
                  <th scope="col" :class="headClass">{{ SETTINGS.keyHead }}</th>
                  <th scope="col" :class="headClass">{{ SETTINGS.modelsInCatalog }}</th>
                  <th scope="col" :class="headClass"><span class="sr-only">{{ SETTINGS.defaultProvider }}</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="provider in data.providers" :key="provider.name" class="border-t border-line">
                  <td :class="[cellClass, 'font-mono text-[13px] font-semibold [overflow-wrap:anywhere]']">{{ provider.name }}</td>
                  <td :class="cellClass">
                    <span class="font-semibold" :class="provider.set ? 'text-pass-ink' : 'text-fail-ink'">{{ provider.set ? SETTINGS.set : SETTINGS.notSet }}</span>
                    <template v-if="provider.set && provider.last4 !== null">{{ ' ' }}<span class="font-mono text-[13px] text-muted">…{{ provider.last4 }}</span></template>
                  </td>
                  <td :class="cellClass">{{ providerModelsWords(provider, data.models) }}</td>
                  <td :class="[cellClass, 'text-muted']">{{ provider.default ? SETTINGS.defaultProvider : '' }}</td>
                </tr>
              </tbody>
            </table>
            <ul role="list" class="m-0 flex list-none flex-col gap-1.5 p-0 md:hidden">
              <li v-for="provider in data.providers" :key="provider.name" class="[overflow-wrap:anywhere]">
                <span class="font-mono text-[13px] font-semibold">{{ provider.name }}</span> · key
                <span class="font-semibold" :class="provider.set ? 'text-pass-ink' : 'text-fail-ink'">{{ provider.set ? 'set' : 'not set' }}</span>
                <template v-if="provider.set && provider.last4 !== null">{{ ' ' }}<span class="font-mono text-[13px] text-muted">…{{ provider.last4 }}</span></template>
                <template v-if="provider.default"><span class="text-muted"> · {{ SETTINGS.defaultProvider.toLowerCase() }}</span></template>
              </li>
            </ul>
          </template>
        </section>

        <section :aria-labelledby="`${ids}-models`" :class="sectionClass">
          <div class="flex flex-wrap items-end justify-between gap-3 max-sm:flex-col max-sm:items-start">
            <div class="flex min-w-0 flex-col gap-1">
              <h2 :id="`${ids}-models`" :class="headingClass">{{ SETTINGS.models }}</h2>
              <p :class="[leadClass, 'max-sm:hidden']">{{ SETTINGS.modelsLead }}</p>
            </div>
            <button
              v-if="editable"
              type="button"
              class="box-border h-9 flex-none cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3.5 font-semibold text-surface max-sm:px-3"
              @click="dialog?.open()"
            >
              {{ SETTINGS.addModel }}
            </button>
          </div>

          <!-- What an action of the catalog came to: said, and a refusal with its sentence and "Read them again" when stale. -->
          <p role="status" class="m-0 font-medium text-pass-ink [overflow-wrap:anywhere]" :class="modelSaid === '' ? 'sr-only' : ''">{{ modelSaid }}</p>
          <div v-if="modelOutcome !== null" ref="modelAlert" role="alert" tabindex="-1" :class="refusalClass">
            <p class="m-0 [overflow-wrap:anywhere]">{{ modelOutcome.alert }}</p>
            <button v-if="modelOutcome.stale" type="button" :class="buttonClass" @click="readAgain">{{ SETTINGS.readAgain }}</button>
          </div>

          <p v-if="data.models.length === 0" class="m-0 text-muted">{{ SETTINGS.noModel }}</p>
          <template v-else>
            <!-- From lg, a table; narrower, a list, as J4 draws the phone. -->
            <table class="w-full border-collapse text-left max-lg:hidden">
              <thead>
                <tr>
                  <th scope="col" :class="headClass">{{ SETTINGS.modelHead }}</th>
                  <th scope="col" :class="headClass">{{ SETTINGS.providerHead }}</th>
                  <th scope="col" :class="[headClass, 'text-right']">{{ SETTINGS.input }}</th>
                  <th scope="col" :class="[headClass, 'text-right']">{{ SETTINGS.output }}</th>
                  <th scope="col" :class="[headClass, 'text-right']">{{ SETTINGS.cacheRead }}</th>
                  <th scope="col" :class="headClass">{{ SETTINGS.fromHead }}</th>
                  <th scope="col" :class="headClass">{{ SETTINGS.usedByHead }}</th>
                  <th v-if="editable" scope="col" :class="headClass"><span class="sr-only">{{ SETTINGS.actions }}</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="model in data.models" :key="model.model" class="border-t border-line" :class="model.off ? 'text-muted' : ''">
                  <td :class="[cellClass, '[overflow-wrap:anywhere]']">
                    <span class="font-mono text-[13px]" :class="model.off ? '' : 'font-semibold'">{{ model.model }}</span>
                    <span v-if="model.default" :class="[defaultChip, 'ml-1.5']">{{ SETTINGS.isDefault }}</span>
                    <span v-if="model.off" class="ml-1.5">{{ SETTINGS.turnedOff }}</span>
                  </td>
                  <td :class="[cellClass, 'font-mono text-[13px]']">{{ model.provider ?? SETTINGS.unknownProvider }}</td>
                  <td :class="[cellClass, 'text-right tabular-nums']">{{ priced(model, 'input') }}</td>
                  <td :class="[cellClass, 'text-right tabular-nums']">{{ priced(model, 'output') }}</td>
                  <td :class="[cellClass, 'text-right tabular-nums']">{{ priced(model, 'cache_read') }}</td>
                  <td :class="cellClass"><span :class="modelChip(model)">{{ modelSource(model) }}</span></td>
                  <td :class="cellClass">{{ usedByWords(model.used_by) }}</td>
                  <td v-if="editable" :class="[cellClass, 'text-right']">
                    <span class="inline-flex flex-wrap justify-end gap-1.5">
                      <button v-if="model.off" type="button" :class="buttonClass" :aria-label="`${SETTINGS.turnOn} ${model.model}`" @click="act(model, 'on')">{{ SETTINGS.turnOn }}</button>
                      <template v-else>
                        <button type="button" :class="buttonClass" :aria-label="`${SETTINGS.edit} ${model.model}`" @click="dialog?.open(model)">{{ SETTINGS.edit }}</button>
                        <button v-if="model.added" type="button" :class="buttonClass" :aria-label="`${SETTINGS.remove} ${model.model}`" @click="act(model, 'remove')">{{ SETTINGS.remove }}</button>
                        <button v-else-if="offersBack(model)" type="button" :class="buttonClass" :aria-label="`${modelBackLabel(model)}: ${model.model}`" @click="act(model, 'back')">{{ modelBackLabel(model) }}</button>
                      </template>
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
            <ul role="list" class="m-0 flex list-none flex-col p-0 lg:hidden">
              <li v-for="model in data.models" :key="model.model" class="flex min-w-0 flex-col gap-1 border-t border-line py-2.5" :class="model.off ? 'text-muted' : ''">
                <span class="[overflow-wrap:anywhere]">
                  <span class="font-mono text-[13px]" :class="model.off ? '' : 'font-semibold'">{{ model.model }}</span>
                  <span v-if="model.default" :class="[defaultChip, 'ml-1.5']">{{ SETTINGS.isDefault }}</span>
                  <span v-if="model.off" class="ml-1.5">{{ SETTINGS.turnedOff }}</span>
                </span>
                <span class="text-muted [overflow-wrap:anywhere]">{{ model.provider ?? SETTINGS.unknownProvider }} · {{ priceLine(model) }} · {{ usedByWords(model.used_by) }}</span>
                <span class="flex flex-wrap items-center gap-2">
                  <span :class="modelChip(model)">{{ modelSource(model) }}</span>
                  <template v-if="editable">
                    <button v-if="model.off" type="button" :class="buttonClass" :aria-label="`${SETTINGS.turnOn} ${model.model}`" @click="act(model, 'on')">{{ SETTINGS.turnOn }}</button>
                    <template v-else>
                      <button type="button" :class="buttonClass" :aria-label="`${SETTINGS.edit} ${model.model}`" @click="dialog?.open(model)">{{ SETTINGS.edit }}</button>
                      <button v-if="model.added" type="button" :class="buttonClass" :aria-label="`${SETTINGS.remove} ${model.model}`" @click="act(model, 'remove')">{{ SETTINGS.remove }}</button>
                      <button v-else-if="offersBack(model)" type="button" :class="buttonClass" :aria-label="`${modelBackLabel(model)}: ${model.model}`" @click="act(model, 'back')">{{ modelBackLabel(model) }}</button>
                    </template>
                  </template>
                </span>
              </li>
            </ul>
          </template>
          <p class="m-0 text-muted">{{ SETTINGS.modelsFoot }}</p>
        </section>

        <form class="m-0 flex min-w-0 flex-col gap-5 max-sm:gap-4" novalidate @submit.prevent="save">
          <section v-for="part in [{ title: SETTINGS.limits, keys: LIMITS, id: 'limits' }, { title: SETTINGS.keeping, keys: KEEPING, id: 'keeping' }]" :key="part.id" :aria-labelledby="`${ids}-${part.id}`" :class="sectionClass">
            <h2 :id="`${ids}-${part.id}`" :class="headingClass">{{ part.title }}</h2>
            <div class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,320px),1fr))] gap-x-6 gap-y-4">
              <div v-for="key in part.keys" :key="key" class="flex min-w-0 flex-col gap-1">
                <label :for="idOf(key)" class="font-semibold">{{ LABELS[key] }}</label>
                <div class="flex min-w-0 flex-wrap items-center gap-2 max-sm:flex-col max-sm:items-stretch">
                  <input
                    :id="idOf(key)"
                    v-model="form[key]"
                    type="text"
                    :readonly="!editable"
                    :inputmode="key === 'digest.to' ? 'email' : key === CEILING ? 'decimal' : 'numeric'"
                    :spellcheck="key === 'digest.to' ? 'false' : undefined"
                    autocomplete="off"
                    :aria-invalid="errorsOf(key).length > 0 ? 'true' : undefined"
                    :aria-describedby="described(key)"
                    :class="[inputClass, borderOf(errorsOf(key).length > 0), key === 'digest.to' ? 'sm:w-[260px]' : 'sm:w-40', editable ? 'bg-surface' : 'bg-badge']"
                    @input="typed(key)"
                  />
                  <span class="flex flex-wrap items-center gap-2">
                    <span :class="sourceOf(key).here ? hereChip : configChip">{{ sourceOf(key).text }}</span>
                    <button v-if="editable && data.values[key].from === 'here' && back[key] !== true" type="button" :class="backClass" @click="goBack(key)">
                      {{ backLabel(key, data.values[key].config) }}
                    </button>
                  </span>
                </div>
                <p v-if="helpOf(key) !== ''" :id="`${idOf(key)}-help`" class="m-0 max-w-[80ch] text-muted [overflow-wrap:anywhere]">{{ helpOf(key) }}</p>
                <div v-if="errorsOf(key).length > 0" :id="`${idOf(key)}-error`" class="flex flex-col gap-1">
                  <p v-for="(line, at) in errorsOf(key)" :key="at" :class="errorClass">
                    <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
                    <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
                  </p>
                </div>
              </div>
            </div>
          </section>

          <template v-if="editable">
            <div v-if="outcome !== null" ref="alertBox" role="alert" tabindex="-1" :class="refusalClass">
              <p class="m-0 [overflow-wrap:anywhere]">{{ outcome.alert }}</p>
              <p v-for="(line, at) in unplaced" :key="at" class="m-0 [overflow-wrap:anywhere]">{{ line }}</p>
              <button v-if="outcome.stale" type="button" :class="buttonClass" @click="readAgain">{{ SETTINGS.readAgain }}</button>
            </div>
            <div class="flex min-w-0 flex-wrap items-center gap-2.5">
              <button
                type="submit"
                :aria-disabled="busy ? 'true' : undefined"
                class="h-[38px] cursor-pointer rounded-lg border border-solid border-accent bg-accent px-4 font-semibold text-surface"
              >
                {{ busy ? SETTINGS.saving : SETTINGS.save }}
              </button>
              <span class="min-w-0 text-muted">{{ SETTINGS.saveNote }}</span>
            </div>
          </template>
          <p role="status" class="m-0 font-medium text-pass-ink" :class="said === '' ? 'sr-only' : ''">{{ said }}</p>
        </form>

        <section v-if="wiring" :aria-labelledby="`${ids}-wiring`" :class="[sectionBase, 'bg-ground']">
          <div class="flex flex-col gap-1">
            <h2 :id="`${ids}-wiring`" :class="headingClass">{{ SETTINGS.wiring }}</h2>
            <p :class="leadClass">
              Read only: these are changed in <span class="font-mono text-[13px]">config/plexus.php</span> and its environment, and take effect at the next deploy.
            </p>
          </div>
          <dl class="m-0 grid min-w-0 grid-cols-[max-content_1fr] gap-x-6 gap-y-1.5 max-sm:grid-cols-1 max-sm:gap-y-0.5">
            <dt class="text-muted">{{ SETTINGS.pathHead }}</dt>
            <dd class="m-0 font-mono text-[13px] [overflow-wrap:anywhere] max-sm:mb-1.5">{{ wiring.path }}</dd>
            <dt class="text-muted">{{ SETTINGS.connectionHead }}</dt>
            <dd class="m-0 font-mono text-[13px] [overflow-wrap:anywhere] max-sm:mb-1.5">{{ wiring.connection }}</dd>
            <dt class="text-muted">{{ SETTINGS.queueHead }}</dt>
            <dd class="m-0 font-mono text-[13px] [overflow-wrap:anywhere] max-sm:mb-1.5">{{ wiring.queue }}</dd>
            <dt class="text-muted">{{ SETTINGS.hooksHead }}</dt>
            <dd class="m-0 font-mono text-[13px] [overflow-wrap:anywhere]">{{ wiring.hooks }}</dd>
          </dl>
        </section>

        <AddModel v-if="editable" ref="dialog" :providers="data.providers" :stamp="data.stamp" @saved="modelDone" @stale="stale" />
      </template>
    </PageState>
  </div>
</template>
