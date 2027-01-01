<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { outcomeOfSend, put } from '../api'
import FlowCrumbs from '../components/FlowCrumbs.vue'
import FieldFaults from '../components/FieldFaults.vue'
import FormSection from '../components/FormSection.vue'
import KeptFields from '../components/KeptFields.vue'
import KeptFoot from '../components/KeptFoot.vue'
import KeptPage from '../components/KeptPage.vue'
import LastFenceChanges from '../components/LastFenceChanges.vue'
import RefusedSummary from '../components/RefusedSummary.vue'
import SideLayout from '../components/SideLayout.vue'
import { fieldHelpClass, borderOf, checkClass, offClass } from '../components/fields/style'
import { useKeptForm } from '../drafts/form'
import { afterReadAgain, FENCES_SHAPE, FENCE_WORDS, fencesOutcome, newLimit, REASONS, toForm, toSettings, type FencesForm, type FencesOutcome, type LimitForm } from '../fences/form'
import { announceFencesSaved, FENCES, fieldSentence, problemPlace, refusalLine, summarySentence } from '../fences/page'
import { currencyOf, REASON_LABELS } from '../fences/words'
import { flowPageTitle, focusDrawn, focusDrawnId, readAgainAfterStale, removeRowInPlace } from '../navigation'
import { useRefusedHeading } from '../refusedHeading'
import { useResource } from '../resource'
import { clone, withoutSaidAt } from '../plain'
import type { Fences, FlowShown } from '../types'
import { ariaDescribedBy, faultAria, pathId } from '../components/fields/ids'
import { accentButton38Class, formButtonClass, formLabelClass, inputClass, frameColumnClass, sectionClass } from '../style'

/**
 * The form of a flow's fences, at `/flows/:slug/fences`: its limits as rows, its budgets, its breaker and time, and its
 * refused words, saved together with the stamp the page read. The server's refusal is said above the form and under
 * each field; a stale save is said with "Read them again". Edits not saved are kept in the browser.
 */
const props = defineProps<{ slug: string }>()

const router = useRouter()
const route = useRoute()
const ids = useId()

const { data, state, reload } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)
const place = computed(() => (state.value === 'ready' && data.value !== null && !data.value.can.fences ? 'forbidden' : state.value))
const name = computed(() => data.value?.flow.name ?? props.slug)
/** The flow whose last changes stand beside the form: none while the page is missing or not allowed. */
const beside = computed(() => (place.value === 'ready' ? data.value : null))

// The title names the flow as the heading does, once it is read; the router titled the page by its slug before that.
watch(name, (named) => {
  if (route.name === 'fences') {
    document.title = flowPageTitle('fences', named)
  }
})

const empty: FencesForm = toForm({})
const read = ref<Fences>({})
const stamp = ref('')
const opened = ref<FencesForm>(clone(empty))
const form = ref<FencesForm>(clone(empty))
const heading = useRefusedHeading()
const outcome = ref<FencesOutcome | null>(null)
const busy = ref(false)

const kept = useKeptForm<FencesForm>({
  place: 'fences',
  shape: FENCES_SHAPE,
  id: () => props.slug,
  state: () => place.value,
  name: () => name.value,
  of: () => name.value,
  to: () => router.resolve({ name: 'fences', params: { slug: props.slug } }).fullPath,
  against: () => stamp.value,
  opened: () => opened.value,
  now: () => form.value,
  put: (held) => (form.value = held),
  question: FENCES.leaveQuestion,
  ids,
})

// The form starts from the fences as read, and again when they are read anew.
watch(
  data,
  (shown) => {
    if (shown === null) {
      return
    }

    read.value = clone(shown.fences.settings)
    stamp.value = shown.fences.stamp
    opened.value = toForm(shown.fences.settings)
    form.value = toForm(shown.fences.settings)
    outcome.value = null
    heading.begun()
    kept.begun()
  },
  { immediate: true },
)

const budgetCurrency = computed(() => currencyOf(data.value?.fences.settings.budget, ''))

/** The id of a field, by the place the server names it: `limits.1.max` is `…-limits-1-max`. */
const idOf = (path: string) => pathId(ids, path)
const errorsOf = (path: string): string[] => outcome.value?.fields[path] ?? []
const { invalid, described } = faultAria(idOf, errorsOf)

const LIMIT_FIELDS = ['name', 'by', 'tag', 'max', 'per_hours'] as const
/** A field's sentences as they stand under it. */
const said = (path: string): string[] => errorsOf(path).map((line) => fieldSentence(path, line))

/** A limit's sentences of no field the row shows (the limit as a whole): said under the row. */
const rowErrors = (at: number): { path: string; line: string }[] =>
  Object.entries(outcome.value?.fields ?? {})
    .filter(([path]) => path.startsWith(`limits.${at}.`) && !(LIMIT_FIELDS as readonly string[]).includes(path.slice(`limits.${at}.`.length)))
    .flatMap(([path, lines]) => lines.map((line) => ({ path, line })))

/**
 * The name of a limit is the field the link of the limit as a whole leads to: it is marked by the row's sentences as
 * well as its own, and described by both.
 */
const rowErrorId = (at: number) => `${idOf(`limits.${at}`)}-row-error`
const nameInvalid = (at: number) => (errorsOf(`limits.${at}.name`).length > 0 || rowErrors(at).length > 0 ? 'true' : undefined)
const nameDescribed = (at: number) =>
  ariaDescribedBy(described(`limits.${at}.name`) ?? '', rowErrors(at).length > 0 ? rowErrorId(at) : '')

/** A field typed in again loses what was said of it. */
function typed(path: string): void {
  outcome.value = withoutSaidAt(outcome.value, path)
}

/** A row added or removed moves the rows after it: what was said of a limit by its place is dropped. */
function rowsMoved(): void {
  if (outcome.value !== null) {
    outcome.value = { ...outcome.value, fields: Object.fromEntries(Object.entries(outcome.value.fields).filter(([path]) => !path.startsWith('limits.'))) }
  }
}

const addButton = ref<HTMLButtonElement | null>(null)

async function addLimit(): Promise<void> {
  form.value.limits.push(newLimit())
  rowsMoved()
  await focusDrawnId(idOf(`limits.${form.value.limits.length - 1}.name`))
}

async function removeLimit(at: number): Promise<void> {
  await removeRowInPlace(form.value.limits, at, rowsMoved, addButton)
}

const removeLabel = (limit: LimitForm, at: number) => (limit.name.trim() === '' ? FENCES.removeUnnamed(at + 1) : FENCES.removeLabel(limit.name))

/** The list: the application's sentences first, then each field's, a link to its field; a field-less one as it is. */
const listed = computed(() => {
  const said = outcome.value

  if (said === null) {
    return []
  }

  return [
    ...said.application.map((line) => ({ kind: 'application' as const, text: line, label: '', target: '' })),
    ...Object.entries(said.fields).flatMap(([path, lines]) =>
      lines.map((line) => {
        const at = problemPlace(path)

        return at === null
          ? { kind: 'plain' as const, text: line, label: '', target: '' }
          : { kind: 'field' as const, text: summarySentence(path, line), label: at.label, target: idOf(at.field) }
      }),
    ),
  ]
})
// What the list held when the answer came: once its last field is typed in again, the alert does not say anew that the
// fences have problems.
const listedAtSave = ref(0)
/** The refusal's own sentence, said above the list when it says more than that the fences have problems. */
const alertLine = computed(() => refusalLine(outcome.value?.alert ?? null, listed.value.length, listedAtSave.value))

const summary = ref<InstanceType<typeof RefusedSummary> | null>(null)

function toField(target: string): void {
  const field = document.getElementById(target)
  field?.scrollIntoView({ block: 'center' })
  field?.focus()
}

const close = () => router.push({ name: 'versions', params: { slug: props.slug } })

async function submit(): Promise<void> {
  if (busy.value || data.value === null) {
    return
  }

  busy.value = true
  const sent = kept.sending()
  const said = await outcomeOfSend(
    () => put<unknown>(`flows/${encodeURIComponent(props.slug)}/fences`, { fences: toSettings(form.value, read.value), stamp: stamp.value }),
    fencesOutcome,
  )

  busy.value = false

  if (said.saved) {
    kept.saved(sent)
    announceFencesSaved(props.slug)
    await close()

    return
  }

  heading.refused(said)
  outcome.value = said
  listedAtSave.value = listed.value.length
  await focusDrawn(summary)
}

/**
 * After a stale save: the fences as they are now, with their stamp, and what was typed offered over them (the watch of
 * the flow starts the form again). A read that fails keeps the form, the stamp and "Read them again", and says so.
 */
const readAgain = (): Promise<void> => kept.readAgain(() => readAgainAfterStale(data, reload, outcome, afterReadAgain))

const gridClass = 'grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,140px),1fr))] items-start gap-x-3 gap-y-2.5'
</script>

<template>
  <div :class="frameColumnClass">
    <div class="flex flex-col gap-1.5">
      <FlowCrumbs :slug="slug" :name="name" :current="FENCES.breadcrumb" />
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ FENCES.formHeading(name) }}</h1>
      <p class="m-0 max-w-[80ch] text-muted">{{ FENCES.formLead }}</p>
    </div>

    <SideLayout shape="form" :side="beside !== null">
      <KeptPage :form="kept" :state="place" :forbidden="FENCE_WORDS.notAllowed" :missing="FENCE_WORDS.gone">
        <form :key="kept.drawn.value" class="m-0 min-w-0" novalidate @submit.prevent="submit">
          <KeptFields :form="kept">
            <!-- What a refused save says, above the form; the focus is moved to it. -->
            <RefusedSummary
              v-if="outcome !== null"
              ref="summary"
              :heading-id="`${ids}-refused`"
              :heading="heading.over(outcome, FENCES.notSaved)"
              :alert="alertLine"
              :intro="FENCES.setThese"
              :listed="listed.length > 0"
              :again="outcome.stale ? FENCES.readAgain : null"
              @read-again="readAgain"
            >
              <li v-for="(item, at) in listed" :key="at" class="[overflow-wrap:anywhere]">
                <template v-if="item.kind === 'application'"><b class="font-semibold">{{ FENCES.applicationSays }}</b> {{ item.text }}</template>
                <template v-else-if="item.kind === 'field'">
                  <a :href="`#${item.target}`" class="text-ink underline" @click.prevent="toField(item.target)">{{ item.label }}</a>: {{ item.text }}
                </template>
                <template v-else>{{ item.text }}</template>
              </li>
            </RefusedSummary>

            <FormSection :id="`${ids}-limits`" :heading="FENCES.limits" :lead="FENCES.limitsHelp">
              <div v-for="(limit, at) in form.limits" :key="at" class="border-t border-line pt-3.5">
                <fieldset class="m-0 min-w-0 border-0 p-0">
                  <legend class="mb-1.5 p-0 font-semibold">{{ FENCES.limit(at + 1) }}</legend>
                  <div :class="gridClass">
                    <div class="col-span-full flex min-w-0 flex-col gap-1 sm:col-span-2">
                      <label :for="idOf(`limits.${at}.name`)" :class="formLabelClass">{{ FENCES.name }}</label>
                      <input
                        :id="idOf(`limits.${at}.name`)"
                        v-model="limit.name"
                        type="text"
                        autocomplete="off"
                        :aria-invalid="nameInvalid(at)"
                        :aria-describedby="nameDescribed(at)"
                        :class="[inputClass, borderOf(nameInvalid(at) === 'true')]"
                        @input="typed(`limits.${at}.name`)"
                      />
                      <FieldFaults :id="`${idOf(`limits.${at}.name`)}-error`" :lines="said(`limits.${at}.name`)" />
                    </div>
                    <div class="flex min-w-0 flex-col gap-1">
                      <label :for="idOf(`limits.${at}.by`)" :class="formLabelClass">{{ FENCES.by }}</label>
                      <select
                        :id="idOf(`limits.${at}.by`)"
                        v-model="limit.by"
                        :aria-invalid="invalid(`limits.${at}.by`)"
                        :aria-describedby="described(`limits.${at}.by`)"
                        :class="[inputClass, borderOf(errorsOf(`limits.${at}.by`).length > 0)]"
                        @change="typed(`limits.${at}.by`)"
                      >
                        <option value="caller">caller</option>
                        <option value="thread">thread</option>
                        <!-- A value read that is neither is kept as read, so that a save does not change it unseen. -->
                        <option v-if="limit.by !== 'caller' && limit.by !== 'thread'" :value="limit.by">{{ limit.by }}</option>
                      </select>
                      <FieldFaults :id="`${idOf(`limits.${at}.by`)}-error`" :lines="said(`limits.${at}.by`)" />
                    </div>
                    <div v-for="field in (['tag', 'max', 'per_hours'] as const)" :key="field" class="flex min-w-0 flex-col gap-1">
                      <label :for="idOf(`limits.${at}.${field}`)" :class="formLabelClass">{{ field === 'tag' ? FENCES.tag : field === 'max' ? FENCES.max : FENCES.perHours }}</label>
                      <input
                        :id="idOf(`limits.${at}.${field}`)"
                        v-model="limit[field]"
                        type="text"
                        autocomplete="off"
                        :inputmode="field === 'tag' ? undefined : 'numeric'"
                        :spellcheck="field === 'tag' ? 'false' : undefined"
                        :aria-invalid="invalid(`limits.${at}.${field}`)"
                        :aria-describedby="described(`limits.${at}.${field}`)"
                        :class="[inputClass, borderOf(errorsOf(`limits.${at}.${field}`).length > 0), field === 'tag' ? 'font-mono text-[13px]' : '']"
                        @input="typed(`limits.${at}.${field}`)"
                      />
                      <FieldFaults :id="`${idOf(`limits.${at}.${field}`)}-error`" :lines="said(`limits.${at}.${field}`)" />
                    </div>
                    <button
                      type="button"
                      :aria-label="removeLabel(limit, at)"
                      class="h-9 cursor-pointer self-end rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink"
                      @click="removeLimit(at)"
                    >
                      {{ FENCES.remove }}
                    </button>
                  </div>
                  <FieldFaults :id="rowErrorId(at)" :lines="rowErrors(at).map((fault) => fieldSentence(fault.path, fault.line))" class="mt-1.5" />
                </fieldset>
              </div>

              <div :class="form.limits.length > 0 ? 'border-t border-line pt-3.5' : ''">
                <button
                  ref="addButton"
                  type="button"
                  :class="formButtonClass"
                  @click="addLimit"
                >
                  {{ FENCES.add }}
                </button>
              </div>
            </FormSection>

            <FormSection :id="`${ids}-budget`" :heading="FENCES.budget">
              <label class="flex min-h-7 cursor-pointer items-start gap-2">
                <input v-model="form.budget.on" type="checkbox" :class="[checkClass, 'mt-0.5']" />
                <span>{{ FENCES.budgetOn }}</span>
              </label>
              <div v-if="form.budget.on" :class="gridClass">
                <div v-for="field in (['day', 'month', 'currency', 'usd_rate'] as const)" :key="field" class="flex min-w-0 flex-col gap-1">
                  <label :for="idOf(`budget.${field}`)" :class="formLabelClass">
                    {{ field === 'day' ? FENCES.day : field === 'month' ? FENCES.month : field === 'currency' ? FENCES.currency : FENCES.usdRate }}
                  </label>
                  <input
                    :id="idOf(`budget.${field}`)"
                    v-model="form.budget[field]"
                    type="text"
                    autocomplete="off"
                    :inputmode="field === 'currency' ? undefined : 'decimal'"
                    :aria-invalid="invalid(`budget.${field}`)"
                    :aria-describedby="described(`budget.${field}`)"
                    :class="[inputClass, borderOf(errorsOf(`budget.${field}`).length > 0)]"
                    @input="typed(`budget.${field}`)"
                  />
                  <FieldFaults :id="`${idOf(`budget.${field}`)}-error`" :lines="said(`budget.${field}`)" />
                </div>
              </div>
              <p v-if="form.budget.on" class="m-0 max-w-[80ch] text-muted">
                <template v-if="data?.fences.spend">{{ FENCES.spentSoFar(data.fences.spend.day, data.fences.spend.month, budgetCurrency, data.fences.spend.partial) }}{{ ' ' }}</template>{{ FENCES.unpriced }}
              </p>
              <div class="flex min-w-0 flex-col gap-1.5 border-t border-line pt-3.5">
                <div class="flex w-full max-w-[320px] min-w-0 flex-col gap-1">
                  <label :for="idOf('chain_budget')" :class="formLabelClass">{{ FENCES.chainBudget }}</label>
                  <input
                    :id="idOf('chain_budget')"
                    v-model="form.chain_budget"
                    type="text"
                    inputmode="decimal"
                    autocomplete="off"
                    :aria-invalid="invalid('chain_budget')"
                    :aria-describedby="described('chain_budget', `${ids}-chain-help`)"
                    :class="[inputClass, borderOf(errorsOf('chain_budget').length > 0)]"
                    @input="typed('chain_budget')"
                  />
                  <FieldFaults :id="`${idOf('chain_budget')}-error`" :lines="said('chain_budget')" />
                </div>
                <p :id="`${ids}-chain-help`" :class="fieldHelpClass">{{ FENCES.chainHelp(data?.fences.chain_default ?? null) }}</p>
              </div>
            </FormSection>

            <FormSection :id="`${ids}-breaker`" :heading="FENCES.breakerAndTime">
              <label class="flex min-h-7 cursor-pointer items-center gap-2">
                <input v-model="form.breaker.on" type="checkbox" :class="checkClass" />
                <span>{{ FENCES.breakerOn }}</span>
              </label>
              <div :class="gridClass">
                <template v-if="form.breaker.on">
                  <div v-for="field in (['failures', 'window_minutes', 'rest_minutes'] as const)" :key="field" class="flex min-w-0 flex-col gap-1">
                    <label :for="idOf(`breaker.${field}`)" :class="formLabelClass">
                      {{ field === 'failures' ? FENCES.failures : field === 'window_minutes' ? FENCES.window : FENCES.rest }}
                    </label>
                    <input
                      :id="idOf(`breaker.${field}`)"
                      v-model="form.breaker[field]"
                      type="text"
                      inputmode="numeric"
                      autocomplete="off"
                      :aria-invalid="invalid(`breaker.${field}`)"
                      :aria-describedby="described(`breaker.${field}`)"
                      :class="[inputClass, borderOf(errorsOf(`breaker.${field}`).length > 0)]"
                      @input="typed(`breaker.${field}`)"
                    />
                    <FieldFaults :id="`${idOf(`breaker.${field}`)}-error`" :lines="said(`breaker.${field}`)" />
                  </div>
                </template>
                <div class="flex min-w-0 flex-col gap-1">
                  <label :for="idOf('time_limit')" :class="formLabelClass">{{ FENCES.time }}</label>
                  <input
                    :id="idOf('time_limit')"
                    v-model="form.time_limit"
                    type="text"
                    inputmode="numeric"
                    autocomplete="off"
                    :aria-invalid="invalid('time_limit')"
                    :aria-describedby="described('time_limit', `${ids}-time-help`)"
                    :class="[inputClass, borderOf(errorsOf('time_limit').length > 0)]"
                    @input="typed('time_limit')"
                  />
                  <FieldFaults :id="`${idOf('time_limit')}-error`" :lines="said('time_limit')" />
                </div>
              </div>
              <p :id="`${ids}-time-help`" :class="fieldHelpClass">{{ FENCES.timeHelp }}</p>
            </FormSection>

            <FormSection :id="`${ids}-words`" :heading="FENCES.refused" :lead="FENCES.wordsHelp">
              <div v-for="reason in REASONS" :key="reason" class="flex min-w-0 flex-col gap-1">
                <label :for="idOf(`refused.${reason}`)" :class="formLabelClass">{{ REASON_LABELS[reason] }}</label>
                <textarea
                  :id="idOf(`refused.${reason}`)"
                  v-model="form.refused[reason]"
                  rows="2"
                  :aria-invalid="invalid(`refused.${reason}`)"
                  :aria-describedby="described(`refused.${reason}`)"
                  :class="['box-border block w-full min-w-0 resize-y rounded-lg border border-solid bg-surface px-2.5 py-2 text-ink', borderOf(errorsOf(`refused.${reason}`).length > 0)]"
                  @input="typed(`refused.${reason}`)"
                ></textarea>
                <FieldFaults :id="`${idOf(`refused.${reason}`)}-error`" :lines="said(`refused.${reason}`)" />
              </div>
            </FormSection>

            <template #foot>
              <div class="flex min-w-0 flex-wrap items-center gap-3">
                <button
                  type="submit"
                  :disabled="kept.waits.value"
                  :aria-disabled="busy ? 'true' : undefined"
                  :class="[accentButton38Class, offClass]"
                >
                  {{ busy ? FENCES.saving : FENCES.save }}
                </button>
                <button type="button" class="box-border flex h-[38px] cursor-pointer items-center rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink" @click="kept.cancel(close)">
                  {{ FENCES.cancel }}
                </button>
                <KeptFoot :form="kept" />
              </div>
            </template>
          </KeptFields>
        </form>
      </KeptPage>
      <template v-if="beside" #side>
        <section :aria-labelledby="`${ids}-last`" :class="sectionClass">
          <LastFenceChanges :id="`${ids}-last`" :level="2" :slug="slug" :changes="beside.fences.changes" :currency="budgetCurrency" />
        </section>
      </template>
    </SideLayout>
  </div>
</template>
