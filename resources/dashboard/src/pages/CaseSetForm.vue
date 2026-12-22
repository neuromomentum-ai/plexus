<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { failureOf, put } from '../api'
import AskedChoice from '../components/AskedChoice.vue'
import CaseFields from '../components/CaseFields.vue'
import FieldFaults from '../components/FieldFaults.vue'
import JudgeModel from '../components/JudgeModel.vue'
import JudgeRules from '../components/JudgeRules.vue'
import PageState from '../components/PageState.vue'
import AlsoStored from '../components/fields/AlsoStored.vue'
import StoredOnly from '../components/fields/StoredOnly.vue'
import { alsoStored, ALSO_STORED } from '../components/fields/values'
import { borderOf } from '../components/fields/style'
import { drawnBy, saidOf } from '../cases/checks'
import { useApprovalNodes } from '../cases/nodes'
import { firstGroup, judgeWaits, newCase, newGroup, setBody, setFaults, toSetForm, tryBody, withoutStored, type CaseForm, type Rule, type SetForm } from '../cases/form'
import { afterReadAgain, CASE_WORDS, saveOutcome, untried, type SaveOutcome, type TryOutcome } from '../cases/outcome'
import { alertShown, announceCases, CASES, fieldFor, idRefusal, placed, usedBy } from '../cases/page'
import { sendTry, triedAbove } from '../cases/try'
import { NO_READ, savedWords, setLegend } from '../cases/words'
import { edited } from '../fences/page'
import { useLeaving } from '../leaving'
import { controlIn, flowPageTitle, readAgainAfterStale } from '../navigation'
import { versionLine } from '../cases/graph'
import { useNewest } from '../cases/newest'
import { useResource } from '../resource'
import { formOfTakes, useKept } from '../startFields'
import type { CasesAnswer, FlowShown, Registry } from '../types'
import { same } from '../plain'
import { faultAria, pathId } from '../components/fields/ids'
import { actionClass, boxedAreaClass, formLabelClass, headingClass, helpClass, inputClass, secondaryButton36Class, sectionClass } from '../style'

/**
 * The runs, groups and judge of a flow's case set, at `/flows/:slug/case-set`, saved together with the stamp the page
 * read. A group a case uses cannot be removed or renamed. A flow with no set yet is given its first case with them,
 * since a set is never stored empty. Leaving with changes unsaved asks first.
 */
const props = defineProps<{ slug: string }>()

const router = useRouter()
const route = useRoute()
const ids = useId()

const { data, state, reload } = useResource<CasesAnswer>(() => `flows/${encodeURIComponent(props.slug)}/cases`)
const { data: flow, state: flowState } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)
const name = computed(() => flow.value?.flow.name ?? props.slug)

watch(name, (named) => {
  if (route.name === 'case-set') {
    document.title = flowPageTitle('case-set', named)
  }
})

const set = computed(() => data.value?.set ?? null)
const readable = computed(() => (data.value?.problems.length ?? 0) === 0)
const editable = computed(() => data.value !== null && data.value.can_change && readable.value)
/** The approval nodes of the active version and of the newest one, which a first case is asked the answers for; null until they are read. */
const nodes = useApprovalNodes(flow, flowState, () => editable.value && set.value === null)
const registryRead = useResource<Registry>(() => 'registry')
const newest = useNewest(() => props.slug)
const place = computed(() => {
  if (state.value !== 'ready' || data.value === null) {
    return state.value
  }

  if (!data.value.can_change) {
    return 'forbidden'
  }

  return nodes.value === null || newest.state.value === 'loading' || registryRead.state.value === 'loading' ? 'loading' : 'ready'
})
const forbidden = computed(() => (data.value === null ? NO_READ : CASE_WORDS.notAllowed))
const registry = computed(() => data.value?.checks ?? [])
const judgeFields = computed(() => data.value?.judge_fields ?? [])
const judgeKeys = ['model', 'provider', 'max_tokens', 'timeout', 'temperature', 'options'] as const

const clone = <T,>(value: T): T => JSON.parse(JSON.stringify(value)) as T
const stamp = ref<string | null>(null)
const opened = ref<{ set: SetForm; first: CaseForm | null }>({ set: toSetForm(null), first: null })
const form = ref<{ set: SetForm; first: CaseForm | null }>({ set: toSetForm(null), first: null })
const outcome = ref<SaveOutcome | null>(null)
const tried = ref<TryOutcome | null>(null)
const busy = ref<'save' | 'try' | null>(null)
let own = false

// What the flow's newest kept start of the event names, where its trigger is an event's that names nothing; null while it is read.
const kept = useKept(() => props.slug, () => data.value?.takes)

// The form starts from the set as read, once what its first case needs is known too, and again when it is read anew.
watch(
  [data, nodes, kept],
  ([answer, asked, read]) => {
    if (answer === null || asked === null || read === null) {
      return
    }

    stamp.value = answer.stamp
    const { fields, source } = formOfTakes(answer.takes, read)
    opened.value = { set: toSetForm(answer.set), first: answer.set === null ? newCase([''], asked, fields, source) : null }
    form.value = clone(opened.value)
    outcome.value = null
    tried.value = null
  },
  { immediate: true },
)

useLeaving(() => (!own && editable.value && edited(opened.value, form.value) ? CASES.leaveSet : null))

/** How many stored cases use a group as read; none for a group added here. */
const usedOf = (at: number): number => {
  const group = form.value.set.groups[at]!

  return Object.keys(group.read).length > 0 ? usedBy(set.value?.cases ?? [], group.name) : 0
}

const groupChoices = computed(() => form.value.set.groups.filter((group) => group.name.trim() !== '').map((group) => ({ name: group.name, kind: group.kind })))

// The first case of a set made here takes the first group named, as it is typed, until another is chosen for it.
watch(
  () => groupChoices.value[0]?.name ?? '',
  (now, was) => {
    if (form.value.first !== null) {
      form.value.first.group = firstGroup(form.value.first.group, was, now)
    }
  },
)

const idOf = (path: string) => pathId(ids, path)
/** The options each check of the first case draws, and the label its field says for one, by the check's place. */
const checkAt = (at: number) => form.value.first?.checks[at] ?? null
const drawn = (at: number): string[] => {
  const check = checkAt(at)

  return check === null ? [] : drawnBy(check, saidOf(registry.value, check.use))
}
const optionLabel = (at: number, key: string): string | null => saidOf(registry.value, checkAt(at)?.use ?? '')?.fields.find((field) => field.key === key)?.label ?? null

/** A group's field by its place in the form: the server names a group by its name. */
function domPath(target: string): string | null {
  if (!target.startsWith('groups.')) {
    return target
  }

  const field = target.slice(target.lastIndexOf('.') + 1)
  const group = target.slice('groups.'.length, target.lastIndexOf('.'))
  const at = form.value.set.groups.findIndex((one) => one.name === group)

  return at === -1 ? null : `groups.${at}.${field}`
}

const fields = computed(() => outcome.value?.fields ?? tried.value?.fields ?? {})
const said = computed(() => {
  const found = placed(fields.value, drawn, optionLabel)
  const byField: Record<string, string[]> = {}

  for (const [target, lines] of Object.entries(found.byField)) {
    const path = domPath(target)

    if (path !== null) {
      byField[path] = [...(byField[path] ?? []), ...lines]
    }
  }

  return { items: found.items.map((item) => ({ ...item, target: item.target === null ? null : domPath(item.target) })), byField }
})

const errorsOf = (path: string): string[] => said.value.byField[path] ?? []
const { errorId, invalid, described } = faultAria(idOf, errorsOf)

function forget(keep: (path: string) => boolean): void {
  const kept = (given: Record<string, string[]>) => Object.fromEntries(Object.entries(given).filter(([path]) => keep(path)))

  if (outcome.value !== null) {
    outcome.value = { ...outcome.value, fields: kept(outcome.value.fields) }
  }

  if (tried.value !== null) {
    tried.value = { ...tried.value, fields: kept(tried.value.fields) }
  }
}

const mapped = (server: string): string | null => {
  const target = fieldFor(server, drawn)

  return target === null ? null : domPath(target)
}

/** A field typed in again loses what was said of it, and an edit of the first case's turns, checks or examples the last try's marks. */
function typed(path: string): void {
  forget((server) => mapped(server) !== path)
  tried.value = untried(tried.value, path)
}

function moved(prefix: string): void {
  forget((server) => server !== prefix && !server.startsWith(`${prefix}.`))
  tried.value = untried(tried.value, prefix)
}

const addGroupButton = ref<HTMLButtonElement | null>(null)

async function addGroup(): Promise<void> {
  form.value.set.groups.push(newGroup())
  moved('groups')
  await nextTick()
  document.getElementById(idOf(`groups.${form.value.set.groups.length - 1}.name`))?.focus()
}

async function removeGroup(at: number): Promise<void> {
  form.value.set.groups.splice(at, 1)
  moved('groups')
  await nextTick()
  addGroupButton.value?.focus()
}

const summary = computed(() => {
  const listed = said.value.items.length

  if (outcome.value !== null) {
    return { heading: CASES.setNotSaved, intro: listed > 0 ? CASES.setThese : null, alert: alertShown(outcome.value.alert, listed), stale: outcome.value.stale }
  }

  if (tried.value !== null && tried.value.alert !== null) {
    return { heading: tried.value.line === null && listed === 0 ? CASES.notTried : CASES.hasProblems, intro: null, alert: alertShown(tried.value.alert, listed), stale: false }
  }

  return null
})

const summaryBox = ref<HTMLElement | null>(null)

async function toSummary(): Promise<void> {
  await nextTick()
  summaryBox.value?.focus()
}

function toField(target: string): void {
  const field = document.getElementById(idOf(target))
  field?.scrollIntoView({ block: 'center' })
  controlIn(field)?.focus()
}

/** A check still waits for a port: nothing is sent until it has one. */
const waiting = ref(false)
/** The judge's model block or a rule of it holds what cannot be sent; and whether the judge waits for a model or a value. */
const judgeUnsendable = ref({ model: false, rules: false })
const blocked = computed(() => (waiting.value && form.value.first !== null) || (form.value.set.judge.on && (judgeUnsendable.value.model || judgeUnsendable.value.rules || judgeWaits(form.value.set.judge).length > 0)))

async function save(): Promise<void> {
  if (busy.value !== null || blocked.value || !editable.value) {
    return
  }

  const first = form.value.first
  const id = first === null ? null : idRefusal(first.id)
  const own_ = { ...setFaults(form.value.set), ...(id === null ? {} : { id: [id] }) }

  if (Object.keys(own_).length > 0) {
    tried.value = null
    outcome.value = { saved: false, stamp: null, stale: false, alert: CASE_WORDS.setProblems, fields: own_ }
    await toSummary()

    return
  }

  busy.value = 'save'
  let result: SaveOutcome

  try {
    result = saveOutcome('set', 200, await put(`flows/${encodeURIComponent(props.slug)}/cases-set`, setBody(form.value.set, stamp.value, first ?? undefined)))
  } catch (error) {
    const fault = failureOf(error)
    result = saveOutcome('set', fault.status, fault.body)
  }

  busy.value = null

  if (result.saved) {
    own = true
    announceCases(props.slug, savedWords(first?.id ?? null, 'set'))
    await router.push({ name: 'cases', params: { slug: props.slug } })

    return
  }

  tried.value = null
  outcome.value = result
  await toSummary()
}

/** The first case tried against the groups the form is making with it, since the flow has none stored. */
async function tryFirst(): Promise<void> {
  const first = form.value.first

  if (busy.value !== null || first === null) {
    return
  }

  outcome.value = null
  busy.value = 'try'
  tried.value = await sendTry(props.slug, tryBody(first, { groups: form.value.set.groups }))
  busy.value = null

  if (triedAbove(tried.value)) {
    await toSummary()
  }
}

const readAgain = (): Promise<void> => readAgainAfterStale(data, reload, outcome, afterReadAgain)

const buttonClass = 'box-border flex h-9 cursor-pointer items-center justify-center rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink'

const judgeFaults = computed(() => Object.fromEntries(judgeKeys.map((key) => [key, errorsOf(`judge.${key}`)])))
const judgeAlso = computed(() => {
  const judge = form.value.set.judge

  return alsoStored({ ...judge.model, ...judge.also }, judgeFields.value, registryRead.data.value, 'judge')
})
const judgeAlsoGroups = computed(() =>
  judgeAlso.value === null
    ? []
    : [
        { help: CASES.judgeAlsoHelp, entries: judgeAlso.value.node },
        { help: ALSO_STORED.optionsHelp, entries: judgeAlso.value.options },
      ],
)

/** The model's block changed: what each key it holds was said of is forgotten. */
function judgeModelChanged(next: Record<string, unknown>): void {
  const was = form.value.set.judge.model
  const keys = new Set([...Object.keys(was), ...Object.keys(next)])

  form.value.set.judge.model = next

  for (const key of keys) {
    if (!same(was[key], next[key])) {
      typed(`judge.${key}`)
    }
  }
}

function judgeRulesChanged(next: Rule[]): void {
  form.value.set.judge.rules = next
  typed('judge.not_asked')
}

function judgeStoredRemoved(path: string[]): void {
  form.value.set.judge = withoutStored(form.value.set.judge, path)
  typed(`judge.${path[0]}`)
}
</script>

<template>
  <div class="flex w-full max-w-[960px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'versions', params: { slug } }" class="min-w-0 text-muted no-underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'cases', params: { slug } }" class="text-muted no-underline">{{ CASES.breadcrumb }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <span class="text-ink">{{ CASES.setBreadcrumb }}</span>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ CASES.setHeading(name) }}</h1>
      <p class="m-0 max-w-[80ch] text-muted">{{ CASES.setLead }}<template v-if="form.first !== null">{{ ' ' }}{{ CASES.firstLead }}</template></p>
    </div>

    <PageState :state="place" :forbidden="forbidden">
      <template v-if="data">
        <!-- A set that cannot be read here: each fault in a line, and why nothing is saved from here. -->
        <div v-if="!readable" class="flex min-w-0 flex-col gap-1 rounded-xl border border-warn-line bg-warn-tint px-5 py-4 text-warn-ink">
          <p v-for="(problem, at) in data.problems" :key="at" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]">{{ problem }}</p>
          <p class="m-0 max-w-[80ch] font-medium">{{ CASES.unreadable }}</p>
        </div>

        <form v-if="editable" class="m-0 flex min-w-0 flex-col gap-5" novalidate @submit.prevent="save">
          <div
            v-if="summary !== null"
            ref="summaryBox"
            role="alert"
            tabindex="-1"
            :aria-labelledby="`${ids}-refused`"
            class="flex min-w-0 flex-col gap-2 rounded-xl border border-fail bg-surface px-5 py-4"
          >
            <h2 :id="`${ids}-refused`" class="m-0 text-base font-semibold leading-6 text-fail">{{ summary.heading }}</h2>
            <p v-if="summary.alert !== null" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]">{{ summary.alert }}</p>
            <template v-if="said.items.length > 0">
              <p v-if="summary.intro !== null" class="m-0">{{ summary.intro }}</p>
              <ul class="m-0 flex flex-col gap-1 pl-5">
                <li v-for="(item, at) in said.items" :key="at" class="[overflow-wrap:anywhere]">
                  <template v-if="item.target !== null">
                    <a :href="`#${idOf(item.target)}`" class="text-ink underline" @click.prevent="toField(item.target)">{{ item.label }}</a>: {{ item.text }}
                  </template>
                  <template v-else>{{ item.text }}</template>
                </li>
              </ul>
            </template>
            <p v-if="summary.stale" class="m-0">
              <button type="button" :class="secondaryButton36Class" @click="readAgain">
                {{ CASES.readAgain }}
              </button>
            </p>
          </div>

          <section :aria-labelledby="`${ids}-runs-heading`" :class="sectionClass">
            <h2 :id="`${ids}-runs-heading`" :class="headingClass">{{ CASES.runs }}</h2>
            <div class="flex max-w-[260px] min-w-0 flex-col gap-1">
              <label :for="idOf('runs')" :class="formLabelClass">{{ CASES.runsLabel }}</label>
              <input
                :id="idOf('runs')"
                v-model="form.set.runs"
                type="text"
                inputmode="numeric"
                autocomplete="off"
                :aria-invalid="invalid('runs')"
                :aria-describedby="described('runs', `${ids}-runs-help`)"
                :class="[inputClass, borderOf(errorsOf('runs').length > 0)]"
                @input="typed('runs')"
              />
              <p :id="`${ids}-runs-help`" :class="helpClass">{{ CASES.runsHelp }}</p>
              <FieldFaults :id="errorId('runs')" :lines="errorsOf('runs')" />
            </div>
          </section>

          <section :aria-labelledby="`${ids}-groups-heading`" :class="sectionClass">
            <div class="flex flex-col gap-1">
              <h2 :id="`${ids}-groups-heading`" :class="headingClass">{{ CASES.groups }}</h2>
              <p class="m-0 max-w-[80ch] text-muted">{{ CASES.groupsHelp }}</p>
            </div>
            <fieldset v-for="(group, at) in form.set.groups" :key="at" class="m-0 flex min-w-0 flex-col gap-1.5 border-0 border-t border-solid border-line p-0 pt-3.5">
              <legend class="float-left mb-1 w-full p-0 font-semibold">{{ CASES.groupN(at + 1) }}</legend>
              <div class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,180px),1fr))] items-start gap-x-3 gap-y-2.5">
                <div class="flex min-w-0 flex-col gap-1">
                  <label :for="idOf(`groups.${at}.name`)" :class="formLabelClass">{{ CASES.name }}</label>
                  <input
                    :id="idOf(`groups.${at}.name`)"
                    v-model="group.name"
                    type="text"
                    autocomplete="off"
                    spellcheck="false"
                    :readonly="usedOf(at) > 0"
                    :aria-invalid="invalid(`groups.${at}.name`)"
                    :aria-describedby="described(`groups.${at}.name`)"
                    :class="[inputClass, borderOf(errorsOf(`groups.${at}.name`).length > 0), 'font-mono text-[13px]', usedOf(at) > 0 ? 'bg-badge' : '']"
                    @input="typed(`groups.${at}.name`)"
                  />
                  <FieldFaults :id="errorId(`groups.${at}.name`)" :lines="errorsOf(`groups.${at}.name`)" />
                </div>
                <div class="flex min-w-0 flex-col gap-1">
                  <label :for="idOf(`groups.${at}.kind`)" :class="formLabelClass">{{ CASES.kind }}</label>
                  <select
                    :id="idOf(`groups.${at}.kind`)"
                    v-model="group.kind"
                    :aria-invalid="invalid(`groups.${at}.kind`)"
                    :aria-describedby="described(`groups.${at}.kind`)"
                    :class="[inputClass, borderOf(errorsOf(`groups.${at}.kind`).length > 0)]"
                    @change="typed(`groups.${at}.kind`)"
                  >
                    <option value="safety">safety</option>
                    <option value="quality">quality</option>
                    <option v-if="group.kind !== 'safety' && group.kind !== 'quality'" :value="group.kind">{{ group.kind }}</option>
                  </select>
                  <FieldFaults :id="errorId(`groups.${at}.kind`)" :lines="errorsOf(`groups.${at}.kind`)" />
                </div>
                <div class="flex min-w-0 flex-col gap-1">
                  <label :for="idOf(`groups.${at}.threshold`)" :class="formLabelClass">{{ CASES.threshold }}</label>
                  <input
                    :id="idOf(`groups.${at}.threshold`)"
                    v-model="group.threshold"
                    type="text"
                    inputmode="decimal"
                    autocomplete="off"
                    :aria-invalid="invalid(`groups.${at}.threshold`)"
                    :aria-describedby="described(`groups.${at}.threshold`, `${ids}-threshold-help`)"
                    :class="[inputClass, borderOf(errorsOf(`groups.${at}.threshold`).length > 0)]"
                    @input="typed(`groups.${at}.threshold`)"
                  />
                  <FieldFaults :id="errorId(`groups.${at}.threshold`)" :lines="errorsOf(`groups.${at}.threshold`)" />
                </div>
                <button v-if="usedOf(at) > 0" type="button" disabled :class="[buttonClass, 'cursor-default self-end text-muted']">{{ setLegend(usedOf(at)) }}</button>
                <button v-else type="button" :aria-label="CASES.removeGroup(group.name, at + 1)" :class="[buttonClass, 'self-end']" @click="removeGroup(at)">{{ CASES.remove }}</button>
              </div>
            </fieldset>
            <p :id="`${ids}-threshold-help`" :class="helpClass">{{ CASES.thresholdHelp }}</p>
            <div class="border-t border-line pt-3.5">
              <button ref="addGroupButton" type="button" :class="[buttonClass, 'inline-flex']" @click="addGroup">{{ CASES.addGroup }}</button>
            </div>
          </section>

          <section :aria-labelledby="`${ids}-judge-heading`" :class="sectionClass">
            <h2 :id="`${ids}-judge-heading`" :class="headingClass">{{ CASES.judge }}</h2>
            <label class="flex min-h-7 cursor-pointer items-center gap-2">
              <input v-model="form.set.judge.on" type="checkbox" class="m-0 size-4 flex-none cursor-pointer accent-ink" />
              <span>{{ CASES.judgeOn }}</span>
            </label>
            <template v-if="form.set.judge.on">
              <JudgeModel :model="form.set.judge.model" :fields="judgeFields" :registry="registryRead.data.value" :id="idOf('judge')" :faults="judgeFaults" @update="judgeModelChanged" @added="registryRead.reload(true)" @invalid="judgeUnsendable.model = $event" />
              <div class="flex min-w-0 flex-col gap-1">
                <label :for="idOf('judge.instructions')" :class="formLabelClass">{{ CASES.instructions }}</label>
                <textarea
                  :id="idOf('judge.instructions')"
                  v-model="form.set.judge.instructions"
                  rows="5"
                  :aria-invalid="invalid('judge.instructions')"
                  :aria-describedby="described('judge.instructions')"
                  :class="[boxedAreaClass, borderOf(errorsOf('judge.instructions').length > 0)]"
                  @input="typed('judge.instructions')"
                ></textarea>
                <FieldFaults :id="errorId('judge.instructions')" :lines="errorsOf('judge.instructions')" />
              </div>
              <div class="flex min-w-0 flex-col gap-1">
                <label :id="`${idOf('judge.asked')}-label`" :for="idOf('judge.asked')" :class="formLabelClass">{{ CASES.asked }}</label>
                <AskedChoice :id="idOf('judge.asked')" :value="form.set.judge.asked" :graph="newest.graph.value" :described-by="described('judge.asked', `${ids}-judge-asked-help`)" :refused="errorsOf('judge.asked').length > 0" @update="form.set.judge.asked = $event; typed('judge.asked')" />
                <p :id="`${ids}-judge-asked-help`" :class="helpClass">{{ CASES.askedHelp }}</p>
                <FieldFaults :id="errorId('judge.asked')" :lines="errorsOf('judge.asked')" />
              </div>
              <div :id="idOf('judge.not_asked')" class="flex min-w-0 flex-col gap-1">
                <span :id="`${ids}-not-asked-label`" :class="formLabelClass">{{ CASES.notAsked }}</span>
                <p :id="`${ids}-not-asked-help`" :class="helpClass">{{ CASES.notAskedHelp }}</p>
                <JudgeRules v-if="Array.isArray(form.set.judge.rules)" :id="`${ids}-rules`" :rules="form.set.judge.rules" :graph="newest.graph.value" :number="newest.number.value" @update="judgeRulesChanged" @invalid="judgeUnsendable.rules = $event" />
                <StoredOnly v-else :id="`${ids}-rules-stored`" :label="CASES.notAsked" :value="form.set.judge.rules.stored" :problems="[]" @restart="judgeRulesChanged([])" />
                <FieldFaults :id="errorId('judge.not_asked')" :lines="errorsOf('judge.not_asked')" />
                <p :class="helpClass">{{ versionLine(newest.number.value) }}</p>
              </div>
              <AlsoStored
                v-if="judgeAlso !== null && judgeAlso.temperature.length + judgeAlso.node.length + judgeAlso.options.length > 0"
                :id="`${ids}-judge-also`"
                :label="CASES.judgeAlso"
                :help="null"
                :entries="judgeAlso.temperature"
                :more="judgeAlsoGroups"
                @remove="judgeStoredRemoved"
              />
            </template>
          </section>

          <!-- A flow with no set yet: its first case, saved with the set. -->
          <CaseFields
            v-if="form.first !== null"
            :form="form.first"
            :registry="registry"
            :graph="newest.graph.value"
            :number="newest.number.value"
            :groups="groupChoices"
            :faults="said.byField"
            :tried="tried"
            :id-of="idOf"
            :heading="CASES.firstCase"
            :takes="data?.takes ?? null"
            :slug="slug"
            @typed="typed"
            @invalid="waiting = $event"
            @moved="moved"
          />

          <div class="flex min-w-0 flex-wrap items-center gap-3 max-sm:flex-col max-sm:items-stretch">
            <button v-if="form.first !== null" type="button" :aria-disabled="busy !== null ? 'true' : undefined" :class="[actionClass, 'border-line-strong bg-surface text-ink']" @click="tryFirst">
              {{ busy === 'try' ? CASES.trying : CASES.try }}
            </button>
            <button type="submit" :aria-disabled="busy !== null || blocked ? 'true' : undefined" :class="[actionClass, 'border-accent bg-accent px-4 text-surface']">
              {{ busy === 'save' ? CASES.saving : CASES.saveSet }}
            </button>
            <RouterLink :to="{ name: 'cases', params: { slug } }" :class="[actionClass, 'border-line-strong bg-surface text-ink no-underline']">{{ CASES.cancel }}</RouterLink>
          </div>
          <p class="m-0 text-muted">{{ CASES.leaving }}</p>
        </form>
      </template>
    </PageState>
  </div>
</template>
