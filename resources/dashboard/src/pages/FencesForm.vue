<script setup lang="ts">
import { computed, h, nextTick, ref, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ApiError, put } from '../api'
import PageState from '../components/PageState.vue'
import { borderOf, errorClass } from '../components/fields/style'
import { afterReadAgain, FENCE_WORDS, fencesOutcome, newLimit, REASONS, toForm, toSettings, type FencesForm, type FencesOutcome, type LimitForm } from '../fences/form'
import { announceFencesSaved, edited, FENCES, fieldSentence, problemPlace, refusalLine, summarySentence } from '../fences/page'
import { REASON_LABELS } from '../fences/words'
import { useLeaving } from '../leaving'
import { flowPageTitle, focusHeading } from '../navigation'
import { useResource } from '../resource'
import type { Fences, FlowShown } from '../types'

/**
 * The form of a flow's fences, F2, at `/flows/:slug/fences`: its limits as rows, its budget, its breaker and time, and its
 * refused words, saved together with the stamp the page read. The form judges nothing: a save the server refuses says so
 * above the form, as F3 draws it, and each field's sentence under the field. A save made by another meanwhile is said
 * with "Read them again", which reads the fences anew and keeps nothing typed. One the gate refuses is not drawn the form.
 * Leaving with changes unsaved asks first; a save goes back to the flow's page, which says it was saved.
 */
const props = defineProps<{ slug: string }>()

const router = useRouter()
const route = useRoute()
const ids = useId()

const { data, state, reload } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)
const place = computed(() => (state.value === 'ready' && data.value !== null && !data.value.can.fences ? 'forbidden' : state.value))
const name = computed(() => data.value?.flow.name ?? props.slug)

// The title names the flow as the heading does, once it is read; the router titled the page by its slug before that.
watch(name, (named) => {
  if (route.name === 'fences') {
    document.title = flowPageTitle('fences', named)
  }
})

const clone = <T,>(value: T): T => JSON.parse(JSON.stringify(value)) as T
const empty: FencesForm = toForm({})
const read = ref<Fences>({})
const stamp = ref('')
const opened = ref<FencesForm>(clone(empty))
const form = ref<FencesForm>(clone(empty))
const outcome = ref<FencesOutcome | null>(null)
const busy = ref(false)
// The form goes on to the flow's page after a save: leaving then asks nothing.
let own = false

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
  },
  { immediate: true },
)

useLeaving(() => (!own && edited(opened.value, form.value) ? FENCES.leaveQuestion : null))

const budgetCurrency = computed(() => {
  const budget = data.value?.fences.settings.budget

  return typeof budget?.currency === 'string' ? budget.currency : ''
})

/** The id of a field, by the place the server names it: `limits.1.max` is `…-limits-1-max`. */
const idOf = (path: string) => `${ids}-${path.replace(/\./g, '-')}`
const errorsOf = (path: string): string[] => outcome.value?.fields[path] ?? []
const invalid = (path: string) => (errorsOf(path).length > 0 ? 'true' : undefined)
const described = (path: string, help?: string) => [help ?? '', errorsOf(path).length > 0 ? `${idOf(path)}-error` : ''].filter((part) => part !== '').join(' ') || undefined

const LIMIT_FIELDS = ['name', 'by', 'tag', 'max', 'per_hours'] as const
/** A field's sentences as they stand under it. */
const said = (path: string): string[] => errorsOf(path).map((line) => fieldSentence(path, line))

/** A list of sentences under the field they are of, with the mark that is not the ink alone, as the times' form draws it. */
const Problems = (given: { lines: string[]; id: string }) =>
  given.lines.length === 0
    ? null
    : h(
        'div',
        { id: given.id, class: 'flex flex-col gap-1' },
        given.lines.map((line) =>
          h('p', { class: errorClass }, [
            h('svg', { 'aria-hidden': 'true', width: 14, height: 14, viewBox: '0 0 14 14', class: 'mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]' }, [
              h('path', { d: 'M7 2.5v5M7 10.5v.5' }),
            ]),
            h('span', { class: 'min-w-0 [overflow-wrap:anywhere]' }, line),
          ]),
        ),
      )
Problems.props = ['lines', 'id']

/** A limit's sentences of no field the row shows (the limit as a whole): said under the row. */
const rowErrors = (at: number): { path: string; line: string }[] =>
  Object.entries(outcome.value?.fields ?? {})
    .filter(([path]) => path.startsWith(`limits.${at}.`) && !(LIMIT_FIELDS as readonly string[]).includes(path.slice(`limits.${at}.`.length)))
    .flatMap(([path, lines]) => lines.map((line) => ({ path, line })))

/**
 * The name of a limit is the field F3's link of the limit as a whole leads to: it is marked by the row's sentences as well
 * as its own, and described by both.
 */
const rowErrorId = (at: number) => `${idOf(`limits.${at}`)}-row-error`
const nameInvalid = (at: number) => (errorsOf(`limits.${at}.name`).length > 0 || rowErrors(at).length > 0 ? 'true' : undefined)
const nameDescribed = (at: number) =>
  [described(`limits.${at}.name`) ?? '', rowErrors(at).length > 0 ? rowErrorId(at) : ''].filter((part) => part !== '').join(' ') || undefined

/** A field typed in again loses what was said of it. */
function typed(path: string): void {
  if (outcome.value !== null && outcome.value.fields[path] !== undefined) {
    const fields = { ...outcome.value.fields }
    delete fields[path]
    outcome.value = { ...outcome.value, fields }
  }
}

/** A row added or removed moves the rows after it: what was said of a limit by its place no longer stands. */
function rowsMoved(): void {
  if (outcome.value !== null) {
    outcome.value = { ...outcome.value, fields: Object.fromEntries(Object.entries(outcome.value.fields).filter(([path]) => !path.startsWith('limits.'))) }
  }
}

const addButton = ref<HTMLButtonElement | null>(null)

async function addLimit(): Promise<void> {
  form.value.limits.push(newLimit())
  rowsMoved()
  await nextTick()
  document.getElementById(idOf(`limits.${form.value.limits.length - 1}.name`))?.focus()
}

async function removeLimit(at: number): Promise<void> {
  form.value.limits.splice(at, 1)
  rowsMoved()
  await nextTick()
  addButton.value?.focus()
}

const removeLabel = (limit: LimitForm, at: number) => (limit.name.trim() === '' ? FENCES.removeUnnamed(at + 1) : FENCES.removeLabel(limit.name))

/** F3's list: the application's sentences first, then each field's, a link to its field; a sentence of no field as it is. */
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

const summary = ref<HTMLElement | null>(null)

function toField(target: string): void {
  const field = document.getElementById(target)
  field?.scrollIntoView({ block: 'center' })
  field?.focus()
}

async function submit(): Promise<void> {
  if (busy.value || data.value === null) {
    return
  }

  busy.value = true
  let said: FencesOutcome

  try {
    said = fencesOutcome(200, await put<unknown>(`flows/${encodeURIComponent(props.slug)}/fences`, { fences: toSettings(form.value, read.value), stamp: stamp.value }))
  } catch (error) {
    said = error instanceof ApiError ? fencesOutcome(error.status, error.body) : fencesOutcome(0, null)
  }

  busy.value = false

  if (said.saved) {
    own = true
    announceFencesSaved(props.slug)
    await router.push({ name: 'versions', params: { slug: props.slug } })

    return
  }

  outcome.value = said
  listedAtSave.value = listed.value.length
  await nextTick()
  summary.value?.focus()
}

/**
 * After a stale save: the fences as they are now, with their stamp, and nothing typed kept (the watch of the flow starts
 * the form again). A read that fails keeps the form, the stamp and "Read them again", and says so.
 */
async function readAgain(): Promise<void> {
  const before = data.value
  await reload(true)
  const read = data.value !== before

  if (outcome.value !== null) {
    outcome.value = afterReadAgain(outcome.value, read)
  }

  if (!read) {
    return
  }

  const main = document.querySelector('main')

  if (main !== null) {
    await focusHeading(main)
  }
}

const labelClass = 'font-semibold'
const helpClass = 'm-0 min-w-0 text-muted [overflow-wrap:anywhere]'
const inputClass = 'box-border h-9 w-full min-w-0 rounded-lg border border-solid bg-surface px-2.5 text-ink'
const sectionClass = 'flex min-w-0 flex-col gap-3 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4'
const headingClass = 'm-0 text-base font-semibold leading-6'
const checkClass = 'm-0 size-4 flex-none cursor-pointer accent-ink'
const gridClass = 'grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,140px),1fr))] items-start gap-x-3 gap-y-2.5'
</script>

<template>
  <!-- The form keeps to F2's measure (960 px) from the frame's left edge, as the skills' form keeps to its own. -->
  <div class="flex w-full max-w-[960px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'versions', params: { slug } }" class="min-w-0 text-muted no-underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <span class="text-ink">{{ FENCES.breadcrumb }}</span>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ FENCES.formHeading(name) }}</h1>
      <p class="m-0 max-w-[80ch] text-muted">{{ FENCES.formLead }}</p>
    </div>

    <PageState :state="place" :forbidden="FENCE_WORDS.notAllowed" :missing="FENCE_WORDS.gone">
      <form class="m-0 flex min-w-0 flex-col gap-5" novalidate @submit.prevent="submit">
        <!-- F3: what a refused save says, above the form; the focus is moved to it. -->
        <div
          v-if="outcome !== null"
          ref="summary"
          role="alert"
          tabindex="-1"
          :aria-labelledby="`${ids}-refused`"
          class="flex min-w-0 flex-col gap-2 rounded-xl border border-fail bg-surface px-5 py-4"
        >
          <h2 :id="`${ids}-refused`" class="m-0 text-base font-semibold leading-6 text-fail">{{ FENCES.notSaved }}</h2>
          <p v-if="alertLine !== null" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]">{{ alertLine }}</p>
          <template v-if="listed.length > 0">
            <p class="m-0">{{ FENCES.setThese }}</p>
            <ul class="m-0 flex flex-col gap-1 pl-5">
              <li v-for="(item, at) in listed" :key="at" class="[overflow-wrap:anywhere]">
                <template v-if="item.kind === 'application'"><b class="font-semibold">{{ FENCES.applicationSays }}</b> {{ item.text }}</template>
                <template v-else-if="item.kind === 'field'">
                  <a :href="`#${item.target}`" class="text-ink underline" @click.prevent="toField(item.target)">{{ item.label }}</a>: {{ item.text }}
                </template>
                <template v-else>{{ item.text }}</template>
              </li>
            </ul>
          </template>
          <p v-if="outcome.stale" class="m-0">
            <button type="button" class="h-9 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-medium text-ink" @click="readAgain">
              {{ FENCES.readAgain }}
            </button>
          </p>
        </div>

        <section :aria-labelledby="`${ids}-limits`" :class="sectionClass">
          <div class="flex flex-col gap-1">
            <h2 :id="`${ids}-limits`" :class="headingClass">{{ FENCES.limits }}</h2>
            <p class="m-0 max-w-[80ch] text-muted">{{ FENCES.limitsHelp }}</p>
          </div>

          <div v-for="(limit, at) in form.limits" :key="at" class="border-t border-line pt-3.5">
            <fieldset class="m-0 min-w-0 border-0 p-0">
              <legend class="mb-1.5 p-0 font-semibold">{{ FENCES.limit(at + 1) }}</legend>
              <div :class="gridClass">
                <div class="col-span-full flex min-w-0 flex-col gap-1 sm:col-span-2">
                  <label :for="idOf(`limits.${at}.name`)" :class="labelClass">{{ FENCES.name }}</label>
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
                  <Problems :id="`${idOf(`limits.${at}.name`)}-error`" :lines="said(`limits.${at}.name`)" />
                </div>
                <div class="flex min-w-0 flex-col gap-1">
                  <label :for="idOf(`limits.${at}.by`)" :class="labelClass">{{ FENCES.by }}</label>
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
                  <Problems :id="`${idOf(`limits.${at}.by`)}-error`" :lines="said(`limits.${at}.by`)" />
                </div>
                <div v-for="field in (['tag', 'max', 'per_hours'] as const)" :key="field" class="flex min-w-0 flex-col gap-1">
                  <label :for="idOf(`limits.${at}.${field}`)" :class="labelClass">{{ field === 'tag' ? FENCES.tag : field === 'max' ? FENCES.max : FENCES.perHours }}</label>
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
                  <Problems :id="`${idOf(`limits.${at}.${field}`)}-error`" :lines="said(`limits.${at}.${field}`)" />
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
              <Problems :id="rowErrorId(at)" :lines="rowErrors(at).map((fault) => fieldSentence(fault.path, fault.line))" class="mt-1.5" />
            </fieldset>
          </div>

          <div :class="form.limits.length > 0 ? 'border-t border-line pt-3.5' : ''">
            <button
              ref="addButton"
              type="button"
              class="h-9 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink"
              @click="addLimit"
            >
              {{ FENCES.add }}
            </button>
          </div>
        </section>

        <section :aria-labelledby="`${ids}-budget`" :class="sectionClass">
          <h2 :id="`${ids}-budget`" :class="headingClass">{{ FENCES.budget }}</h2>
          <label class="flex min-h-7 cursor-pointer items-start gap-2">
            <input v-model="form.budget.on" type="checkbox" :class="[checkClass, 'mt-0.5']" />
            <span>{{ FENCES.budgetOn }}</span>
          </label>
          <div v-if="form.budget.on" :class="gridClass">
            <div v-for="field in (['day', 'month', 'currency', 'usd_rate'] as const)" :key="field" class="flex min-w-0 flex-col gap-1">
              <label :for="idOf(`budget.${field}`)" :class="labelClass">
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
              <Problems :id="`${idOf(`budget.${field}`)}-error`" :lines="said(`budget.${field}`)" />
            </div>
          </div>
          <p v-if="form.budget.on" class="m-0 max-w-[80ch] text-muted">
            <template v-if="data?.fences.spend">{{ FENCES.spentSoFar(data.fences.spend.day, data.fences.spend.month, budgetCurrency, data.fences.spend.partial) }}{{ ' ' }}</template>{{ FENCES.unpriced }}
          </p>
        </section>

        <section :aria-labelledby="`${ids}-breaker`" :class="sectionClass">
          <h2 :id="`${ids}-breaker`" :class="headingClass">{{ FENCES.breakerAndTime }}</h2>
          <label class="flex min-h-7 cursor-pointer items-center gap-2">
            <input v-model="form.breaker.on" type="checkbox" :class="checkClass" />
            <span>{{ FENCES.breakerOn }}</span>
          </label>
          <div :class="gridClass">
            <template v-if="form.breaker.on">
              <div v-for="field in (['failures', 'window_minutes', 'rest_minutes'] as const)" :key="field" class="flex min-w-0 flex-col gap-1">
                <label :for="idOf(`breaker.${field}`)" :class="labelClass">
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
                <Problems :id="`${idOf(`breaker.${field}`)}-error`" :lines="said(`breaker.${field}`)" />
              </div>
            </template>
            <div class="flex min-w-0 flex-col gap-1">
              <label :for="idOf('time_limit')" :class="labelClass">{{ FENCES.time }}</label>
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
              <Problems :id="`${idOf('time_limit')}-error`" :lines="said('time_limit')" />
            </div>
          </div>
          <p :id="`${ids}-time-help`" :class="helpClass">{{ FENCES.timeHelp }}</p>
        </section>

        <section :aria-labelledby="`${ids}-words`" :class="sectionClass">
          <div class="flex flex-col gap-1">
            <h2 :id="`${ids}-words`" :class="headingClass">{{ FENCES.refused }}</h2>
            <p class="m-0 max-w-[80ch] text-muted">{{ FENCES.wordsHelp }}</p>
          </div>
          <div v-for="reason in REASONS" :key="reason" class="flex min-w-0 flex-col gap-1">
            <label :for="idOf(`refused.${reason}`)" :class="labelClass">{{ REASON_LABELS[reason] }}</label>
            <textarea
              :id="idOf(`refused.${reason}`)"
              v-model="form.refused[reason]"
              rows="2"
              :aria-invalid="invalid(`refused.${reason}`)"
              :aria-describedby="described(`refused.${reason}`)"
              :class="['box-border block w-full min-w-0 resize-y rounded-lg border border-solid bg-surface px-2.5 py-2 text-ink', borderOf(errorsOf(`refused.${reason}`).length > 0)]"
              @input="typed(`refused.${reason}`)"
            ></textarea>
            <Problems :id="`${idOf(`refused.${reason}`)}-error`" :lines="said(`refused.${reason}`)" />
          </div>
        </section>

        <div class="flex min-w-0 flex-wrap items-center gap-3">
          <button
            type="submit"
            :aria-disabled="busy ? 'true' : undefined"
            class="h-[38px] cursor-pointer rounded-lg border border-solid border-accent bg-accent px-4 font-semibold text-surface"
          >
            {{ busy ? FENCES.saving : FENCES.save }}
          </button>
          <RouterLink
            :to="{ name: 'versions', params: { slug } }"
            class="box-border flex h-[38px] items-center rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink no-underline"
          >
            {{ FENCES.cancel }}
          </RouterLink>
          <span class="min-w-0 text-muted">{{ FENCES.leaving }}</span>
        </div>
      </form>
    </PageState>
  </div>
</template>
