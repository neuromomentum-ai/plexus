<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { patch, put, remove } from '../api'
import AddModel from '../components/AddModel.vue'
import AddressRows from '../components/AddressRows.vue'
import FieldFaults from '../components/FieldFaults.vue'
import KeptFoot from '../components/KeptFoot.vue'
import KeptPage from '../components/KeptPage.vue'
import { borderOf } from '../components/fields/style'
import { useKeptForm } from '../drafts/form'
import { spoken } from '../format'
import { focusDrawn, focusDrawnId, focusFell, focusFirstInvalid, focusHeading } from '../navigation'
import { useResource } from '../resource'
import { keepsFocus } from '../rows'
import {
  ADDRESS_KEYS,
  backLabel,
  bytesWords,
  CEILING,
  highestText,
  KEEPING,
  keptValues,
  LABELS,
  LIMITS,
  modelBackLabel,
  modelPath,
  modelSource,
  offersBack,
  offInConfig,
  outcomeOfCall,
  priceText,
  providerModelsWords,
  SETTINGS,
  SETTINGS_SHAPE,
  spentWords,
  toForm,
  usedByLine,
  usedByWords,
  valueSource,
  valuesToSend,
  valueText,
  wiringWords,
  type KeptValues,
  type Outcome,
  type ValuesForm,
} from '../settings/page'
import type { CatalogEntry, PlexusSettings, SettingKey } from '../types'
import { withoutSaidAt } from '../plain'
import { ariaInvalid, faultAria, pathId } from '../components/fields/ids'
import { accentButton38Class, formLabelClass, headingClass, monoClass } from '../style'

/**
 * The application's settings, at `/settings`. The values are saved with the stamp the page read; each catalog action
 * is saved at once. A stale save is said with "Read them again". Edits not saved are kept in the browser. Without the
 * configurePlexus gate, and while kept edits wait for an answer, the page only reads.
 */
const ids = useId()
const router = useRouter()
const { data, state, reload } = useResource<PlexusSettings>(() => 'settings')

const mayChange = computed(() => data.value !== null && data.value.can.configure && data.value.migrated)

const blank: ValuesForm = { max_prompt_bytes: '', max_steps: '', 'evaluations.monthly_limit_usd': '', retention_days: '', abandoned_minutes: '', 'digest.to': '', 'waits.to': '', 'waits.shown_characters': '' }
const opened = ref<ValuesForm>({ ...blank })
const form = ref<ValuesForm>({ ...blank })
const back = ref<Partial<Record<SettingKey, boolean>>>({})
const outcome = ref<Outcome | null>(null)
const said = ref('')
const busy = ref(false)
let fresh = true
/** The address lists that hold a row not yet an address: the save waits for them. */
const refusing = ref<Partial<Record<SettingKey, boolean>>>({})

/** The stamp the edits stand on: that of the reading they were begun on, and of the person's own writes since. */
const standsOn = ref('')

const kept = useKeptForm<KeptValues>({
  place: 'settings',
  shape: SETTINGS_SHAPE,
  id: () => 'settings',
  state: () => state.value,
  mayChange: () => mayChange.value,
  name: () => SETTINGS.heading,
  of: () => null,
  to: () => router.resolve({ name: 'settings' }).fullPath,
  against: () => standsOn.value,
  opened: () => keptValues(opened.value, opened.value, {}),
  now: () => keptValues(form.value, opened.value, back.value),
  put: (held) => {
    // Over the values as read now: one that nobody typed may have changed since.
    form.value = { ...form.value, ...held.values, ...Object.fromEntries(held.back.map((key) => [key, configText(key)])) }
    back.value = Object.fromEntries(held.back.map((key) => [key, true]))
  },
  question: SETTINGS.leaveQuestion,
  ids,
  redrawn: () => (refusing.value = {}),
  stays: true,
})
// With no edit, whatever is read is what the next one stands on.
watch(
  () => (kept.held.value === null ? data.value?.stamp : undefined),
  (stamp) => {
    if (stamp !== undefined) {
      standsOn.value = stamp
    }
  },
  { immediate: true, flush: 'sync' },
)

const editable = computed(() => mayChange.value && !kept.waits.value)

/**
 * The fields start from the values as read. Read again after a save or an action of the catalog, a field not typed in
 * follows the value read and one typed in is kept; after "Read them again", every field starts anew.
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

    if (fresh) {
      fresh = false
      kept.begun()
    }
  },
  // At once, so that what a read sets is in the fields when the read's caller goes on.
  { immediate: true, flush: 'sync' },
)

const configText = (key: SettingKey): string => valueText(key, data.value!.values[key].config)
const idOf = (key: SettingKey) => pathId(ids, key)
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
          : ADDRESS_KEYS.includes(key)
            ? [key === 'digest.to' ? SETTINGS.digestHelp : SETTINGS.waitsHelp]
            : key === 'waits.shown_characters'
              ? [SETTINGS.shownHelp]
              : []

  return spoken([back.value[key] === true ? SETTINGS.backOnSave : '', ...help])
}
const { described: describedAt } = faultAria(idOf, errorsOf)
const described = (key: SettingKey) => describedAt(key, helpOf(key) === '' ? null : `${idOf(key)}-help`)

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

  outcome.value = withoutSaidAt(outcome.value, key)
}

async function goBack(key: SettingKey): Promise<void> {
  back.value = { ...back.value, [key]: true }
  form.value[key] = configText(key)
  await focusDrawnId(idOf(key))
}

const unsendable = computed(() => Object.values(refusing.value).some(Boolean))

const alertBox = ref<HTMLElement | null>(null)
const formBox = ref<HTMLFormElement | null>(null)
const saveButton = ref<HTMLButtonElement | null>(null)
/** A refusal's sentences of no field the page shows (the stamp, a key it does not know): said in the alert. */
const unplaced = computed(() =>
  Object.entries(outcome.value?.fields ?? {})
    .filter(([key]) => !([...LIMITS, ...KEEPING] as string[]).includes(key))
    .flatMap(([, lines]) => lines),
)

/**
 * Reads again after a write of the person's own, answered with `stamp`. The edits stand on that write where the reading
 * has the same stamp; with another, somebody else saved in between, and the edits go on standing on what they stood on.
 */
async function readWritten(stamp: string | undefined): Promise<void> {
  const stood = standsOn.value === data.value?.stamp
  await reload(true)

  if (stood && stamp !== undefined && data.value?.stamp === stamp) {
    standsOn.value = stamp
    kept.kept.restamp()
  }
}

async function save(): Promise<void> {
  if (busy.value || data.value === null || !editable.value) {
    return
  }

  if (unsendable.value) {
    focusFirstInvalid(formBox.value, saveButton.value)

    return
  }

  busy.value = true
  said.value = ''
  const sent = { kept: kept.sending(), form: { ...form.value }, back: { ...back.value } }
  const result = await outcomeOfCall(() => put('settings', { stamp: data.value!.stamp, values: valuesToSend(data.value!.values, form.value, back.value) }))

  busy.value = false

  if (result.saved) {
    kept.saved(sent.kept)
    // What was sent is stored: what was typed since is all that is left of the edits.
    opened.value = sent.form
    back.value = Object.fromEntries(Object.entries(back.value).filter(([key]) => sent.back[key as SettingKey] !== true))
    outcome.value = null
    await readWritten(result.stamp)
    await beginAfterSave()
    said.value = SETTINGS.saved

    return
  }

  outcome.value = result
  await focusDrawn(alertBox)
}

/** After a save the form begins again, unless edits were typed since: they stand. */
async function beginAfterSave(): Promise<void> {
  if (kept.held.value !== null) {
    return
  }

  kept.begun()
  await nextTick()

  if (focusFell()) {
    saveButton.value?.focus()
  }
}

/** After a stale save: the page as it is now, its form begun anew. A read that fails says so and keeps the button. */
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
  await focusHeading()
}

// The catalog: each action is saved at once with the stamp the page read, then the page is read again.
const dialog = ref<InstanceType<typeof AddModel> | null>(null)
const modelOutcome = ref<Outcome | null>(null)
const modelSaid = ref('')
const modelBusy = ref(false)
const modelAlert = ref<HTMLElement | null>(null)

async function modelDone(words: string, stamp: string | undefined): Promise<void> {
  modelOutcome.value = null
  await readWritten(stamp)
  modelSaid.value = words
}

async function modelRefused(result: Outcome): Promise<void> {
  modelSaid.value = ''
  modelOutcome.value = result
  await focusDrawn(modelAlert)
}

async function act(model: CatalogEntry, action: 'on' | 'back' | 'remove'): Promise<void> {
  if (modelBusy.value || data.value === null || !editable.value) {
    return
  }

  modelBusy.value = true
  modelSaid.value = ''
  const path = modelPath(model.model)
  const stamp = data.value.stamp
  const result = await outcomeOfCall(() => action === 'remove' ? remove(path, { stamp }) : patch(path, action === 'on' ? { off: false, stamp } : { back: true, stamp }))

  modelBusy.value = false

  if (result.saved) {
    await modelDone(action === 'remove' ? SETTINGS.modelRemoved(model.model) : action === 'back' ? SETTINGS.modelBack(model.model) : SETTINGS.modelSaved(model.model), result.stamp)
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

    <KeptPage :form="kept" :state="state">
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
            <!-- From md, a table; narrower, a line for each provider. -->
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
            <button v-if="modelOutcome.stale" type="button" :class="buttonClass" @click="kept.readAgain(readAgain)">{{ SETTINGS.readAgain }}</button>
          </div>

          <p v-if="data.models.length === 0" class="m-0 text-muted">{{ SETTINGS.noModel }}</p>
          <div v-else v-bind="keepsFocus" role="group" :aria-labelledby="`${ids}-models`">
            <!-- From lg, a table; narrower, a list. -->
            <table class="w-full border-collapse text-left max-lg:hidden">
              <thead>
                <tr>
                  <th scope="col" :class="headClass">{{ SETTINGS.modelHead }}</th>
                  <th scope="col" :class="headClass">{{ SETTINGS.providerHead }}</th>
                  <th scope="col" :class="[headClass, 'text-right']">{{ SETTINGS.input }}</th>
                  <th scope="col" :class="[headClass, 'text-right']">{{ SETTINGS.output }}</th>
                  <th scope="col" :class="[headClass, 'text-right']">{{ SETTINGS.cacheRead }}</th>
                  <th scope="col" :class="[headClass, 'text-right']">{{ SETTINGS.highestTemperature }}</th>
                  <th scope="col" :class="headClass">{{ SETTINGS.fromHead }}</th>
                  <th scope="col" :class="headClass">{{ SETTINGS.usedByHead }}</th>
                  <th v-if="editable" scope="col" :class="headClass"><span class="sr-only">{{ SETTINGS.actions }}</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="model in data.models" :key="model.model" class="border-t border-line" :class="model.off ? 'text-muted' : ''">
                  <td :class="[cellClass, '[overflow-wrap:anywhere]']">
                    <span :class="[monoClass, model.off ? '' : 'font-semibold']">{{ model.model }}</span>
                    <span v-if="model.default" :class="[defaultChip, 'ml-1.5']">{{ SETTINGS.isDefault }}</span>
                    <span v-if="model.off" class="ml-1.5">{{ SETTINGS.turnedOff }}</span>
                  </td>
                  <td :class="[cellClass, 'font-mono text-[13px]']">{{ model.provider ?? SETTINGS.unknownProvider }}</td>
                  <td :class="[cellClass, 'text-right tabular-nums']">{{ priced(model, 'input') }}</td>
                  <td :class="[cellClass, 'text-right tabular-nums']">{{ priced(model, 'output') }}</td>
                  <td :class="[cellClass, 'text-right tabular-nums']">{{ priced(model, 'cache_read') }}</td>
                  <td :class="[cellClass, 'text-right tabular-nums']">{{ highestText(model) }}</td>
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
                  <span :class="[monoClass, model.off ? '' : 'font-semibold']">{{ model.model }}</span>
                  <span v-if="model.default" :class="[defaultChip, 'ml-1.5']">{{ SETTINGS.isDefault }}</span>
                  <span v-if="model.off" class="ml-1.5">{{ SETTINGS.turnedOff }}</span>
                </span>
                <span class="text-muted [overflow-wrap:anywhere]">{{ model.provider ?? SETTINGS.unknownProvider }} · {{ priceLine(model) }} · {{ SETTINGS.highestTemperature }} {{ highestText(model) }} · {{ usedByLine(model.used_by) }}</span>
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
          </div>
          <p class="m-0 text-muted">{{ SETTINGS.modelsFoot }}</p>
        </section>

        <form ref="formBox" class="m-0 flex min-w-0 flex-col gap-5 max-sm:gap-4" novalidate @submit.prevent="save">
          <section v-for="part in [{ title: SETTINGS.limits, keys: LIMITS, id: 'limits' }, { title: SETTINGS.keeping, keys: KEEPING, id: 'keeping' }]" :key="part.id" :aria-labelledby="`${ids}-${part.id}`" :class="sectionClass">
            <h2 :id="`${ids}-${part.id}`" :class="headingClass">{{ part.title }}</h2>
            <div class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,320px),1fr))] gap-x-6 gap-y-4">
              <div v-for="key in part.keys" :key="key" class="flex min-w-0 flex-col gap-1">
                <span v-if="ADDRESS_KEYS.includes(key)" class="flex flex-wrap items-center gap-2">
                  <span :class="formLabelClass">{{ LABELS[key] }}</span>
                  <span class="flex flex-wrap items-center gap-2">
                    <span :class="sourceOf(key).here ? hereChip : configChip">{{ sourceOf(key).text }}</span>
                    <button v-if="editable && data.values[key].from === 'here' && back[key] !== true" type="button" :class="backClass" @click="goBack(key)">
                      {{ backLabel(key, data.values[key].config) }}
                    </button>
                  </span>
                </span>
                <label v-else :for="idOf(key)" :class="formLabelClass">{{ LABELS[key] }}</label>
                <div class="flex min-w-0 flex-wrap items-center gap-2 max-sm:flex-col max-sm:items-stretch">
                  <AddressRows
                    v-if="ADDRESS_KEYS.includes(key)"
                    :key="kept.drawn.value"
                    :id="idOf(key)"
                    :label="LABELS[key]"
                    :value="form[key]"
                    :read-only="!editable"
                    :put-back="back[key] === true"
                    :aria-describedby="described(key)"
                    class="w-full min-w-0"
                    @update="form[key] = $event; typed(key)"
                    @invalid="refusing[key] = $event"
                  />
                  <input
                    v-else
                    :id="idOf(key)"
                    v-model="form[key]"
                    type="text"
                    :readonly="!editable"
                    :inputmode="key === CEILING ? 'decimal' : 'numeric'"
                    autocomplete="off"
                    :aria-invalid="ariaInvalid(errorsOf(key))"
                    :aria-describedby="described(key)"
                    :class="[inputClass, borderOf(errorsOf(key).length > 0), 'sm:w-40', editable ? 'bg-surface' : 'bg-badge']"
                    @input="typed(key)"
                  />
                  <span v-if="!ADDRESS_KEYS.includes(key)" class="flex flex-wrap items-center gap-2">
                    <span :class="sourceOf(key).here ? hereChip : configChip">{{ sourceOf(key).text }}</span>
                    <button v-if="editable && data.values[key].from === 'here' && back[key] !== true" type="button" :class="backClass" @click="goBack(key)">
                      {{ backLabel(key, data.values[key].config) }}
                    </button>
                  </span>
                </div>
                <p v-if="helpOf(key) !== ''" :id="`${idOf(key)}-help`" class="m-0 max-w-[80ch] text-muted [overflow-wrap:anywhere]">{{ helpOf(key) }}</p>
                <FieldFaults :id="`${idOf(key)}-error`" :lines="errorsOf(key)" />
              </div>
            </div>
          </section>

          <template v-if="editable">
            <div v-if="outcome !== null" ref="alertBox" role="alert" tabindex="-1" :class="refusalClass">
              <p class="m-0 [overflow-wrap:anywhere]">{{ outcome.alert }}</p>
              <p v-for="(line, at) in unplaced" :key="at" class="m-0 [overflow-wrap:anywhere]">{{ line }}</p>
              <button v-if="outcome.stale" type="button" :class="buttonClass" @click="kept.readAgain(readAgain)">{{ SETTINGS.readAgain }}</button>
            </div>
            <div class="flex min-w-0 flex-wrap items-center gap-2.5">
              <button
                ref="saveButton"
                type="submit"
                :aria-disabled="busy || unsendable ? 'true' : undefined"
                :class="accentButton38Class"
              >
                {{ busy ? SETTINGS.saving : SETTINGS.save }}
              </button>
              <span class="min-w-0 text-muted">{{ SETTINGS.saveNote }}</span>
            </div>
            <KeptFoot :form="kept" />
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

        <AddModel v-if="mayChange" ref="dialog" :providers="data.providers" :stamp="data.stamp" @saved="(words, _model, _provider, stamp) => modelDone(words, stamp)" @stale="stale" />
      </template>
    </KeptPage>
  </div>
</template>
