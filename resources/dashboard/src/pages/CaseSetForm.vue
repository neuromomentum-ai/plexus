<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { outcomeOfSend, put } from '../api'
import FlowCrumbs from '../components/FlowCrumbs.vue'
import AskedChoice from '../components/AskedChoice.vue'
import CaseFields from '../components/CaseFields.vue'
import FieldFaults from '../components/FieldFaults.vue'
import FilledFromRun from '../components/FilledFromRun.vue'
import JudgeModel from '../components/JudgeModel.vue'
import JudgeRules from '../components/JudgeRules.vue'
import CaseUnreadable from '../components/CaseUnreadable.vue'
import FormSection from '../components/FormSection.vue'
import KeptFields from '../components/KeptFields.vue'
import KeptFoot from '../components/KeptFoot.vue'
import KeptPage from '../components/KeptPage.vue'
import LastCaseChanges from '../components/LastCaseChanges.vue'
import SetCases from '../components/SetCases.vue'
import SideLayout from '../components/SideLayout.vue'
import CaseRefused from '../components/CaseRefused.vue'
import AlsoStored from '../components/fields/AlsoStored.vue'
import StoredOnly from '../components/fields/StoredOnly.vue'
import { alsoStored, ALSO_STORED } from '../components/fields/values'
import { fieldHelpClass, borderOf, checkClass, offClass } from '../components/fields/style'
import { checkPlaces } from '../cases/checks'
import { useRefusedSummary } from '../cases/refused'
import { useCaseNodes } from '../cases/nodes'
import { useNewest } from '../cases/newest'
import { versionLine } from '../cases/graph'
import { firstGroup, JUDGE_MODEL_KEYS, judgeWaits, newCase, newGroup, NO_NODES, setBody, setFaults, toSetForm, tryBody, withoutStored, type CaseForm, type Rule } from '../cases/form'
import { keptSet, resumedSet, SET_SHAPE, type KeptSet, type SetWithFirst } from '../cases/kept'
import { afterReadAgain, CASE_WORDS, forgetSaid, saveOutcome, untried, type SaveOutcome, type TryOutcome } from '../cases/outcome'
import { alertShown, announceCases, CASES, fieldFor, forbiddenWords, idRefusal, mayChange, placed, readableSet, refusedIds, usedBy, waitsUnread } from '../cases/page'
import { choiceFault, filledBy, useRunPage, withChoiceFault } from '../cases/runFill'
import { sendTry, triedAbove } from '../cases/try'
import { savedWords, setLegend } from '../cases/words'
import { useKeptForm } from '../drafts/form'
import { flowPageTitle, focusDrawnId, focusFirstInvalid, readAgainAfterStale, removeRowInPlace } from '../navigation'
import { useRefusedHeading } from '../refusedHeading'
import { useResource } from '../resource'
import { formOfTakes, useKept as useKeptStart } from '../startFields'
import type { CasesAnswer, FlowShown, Registry } from '../types'
import { clone, same } from '../plain'
import { faultAria, pathId } from '../components/fields/ids'
import { actionClass, saveActionClass, boxedAreaClass, formLabelClass, helpClass, inputClass, frameColumnClass, formActionsClass } from '../style'

/**
 * The runs, groups and judge of a flow's case set, at `/flows/:slug/case-set`, saved together with the stamp the page
 * read. A group a case uses cannot be removed or renamed. A flow with no set yet is given its first case with them,
 * since a set is never stored empty. Edits not saved are kept in the browser.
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
const readable = computed(() => readableSet(data.value))
const editable = computed(() => mayChange(data.value))
/** The nodes a first case is asked at, of the active version and of the newest one; null until they are read. */
const nodes = useCaseNodes(flow, flowState, () => editable.value && set.value === null)
const registryRead = useResource<Registry>(() => 'registry')
const newest = useNewest(() => props.slug)
const run = useRunPage('case-set', () => props.slug, () => data.value, () => kept.leave())
const place = computed(() => {
  if (state.value !== 'ready' || data.value === null) {
    return state.value
  }

  if (!data.value.can_change) {
    return 'forbidden'
  }

  return run.away.value ?? (nodes.value === null || newest.state.value === 'loading' || registryRead.state.value === 'loading' ? 'loading' : 'ready')
})
const forbidden = computed(() => forbiddenWords(data.value))
const registry = computed(() => data.value?.checks ?? [])
const judgeFields = computed(() => data.value?.judge_fields ?? [])

const stamp = ref<string | null>(null)
const opened = ref<SetWithFirst>({ set: toSetForm(null), first: null })
const form = ref<SetWithFirst>({ set: toSetForm(null), first: null })
/** The first case the form makes for a flow with no set. */
const made = (): CaseForm => {
  const { fields, source } = formOfTakes(data.value?.takes, keptStart.value ?? [])

  return filledBy(run.read.value, newCase([''], nodes.value ?? NO_NODES, fields, source))
}
const heading = useRefusedHeading()
const outcome = ref<SaveOutcome | null>(null)
const tried = ref<TryOutcome | null>(null)
const busy = ref<'save' | 'try' | null>(null)

// What the flow's newest kept start of the event names, where its trigger is an event's that names nothing; null while it is read.
const keptStart = useKeptStart(() => props.slug, () => data.value?.takes)

/** A check still waits for a port: nothing is sent until it has one. */
const waiting = ref(false)
/** The judge's model block or a rule of it holds what cannot be sent; and whether the judge waits for a model or a value. */
const judgeUnsendable = ref({ model: false, rules: false })

const kept = useKeptForm<KeptSet>({
  place: 'case-set',
  shape: SET_SHAPE,
  id: () => props.slug,
  state: () => (run.away.value !== null || (place.value === 'ready' && waitsUnread(data.value)) ? 'loading' : place.value),
  mayChange: () => editable.value,
  name: () => name.value,
  of: () => name.value,
  to: () => router.resolve({ name: 'case-set', params: { slug: props.slug } }).fullPath,
  against: () => stamp.value,
  opened: () => keptSet(opened.value),
  now: () => keptSet(form.value),
  put: (held) => (form.value = resumedSet(held, opened.value, made())),
  question: CASES.leaveSet,
  ids,
  redrawn: () => {
    waiting.value = false
    judgeUnsendable.value = { model: false, rules: false }
  },
})

// The form starts from the set as read, once what its first case needs is known too, and again when it is read anew.
watch(
  [data, nodes, keptStart, run.read, run.away],
  ([answer, asked, read]) => {
    if (answer === null || asked === null || read === null || run.away.value !== null) {
      return
    }

    stamp.value = answer.stamp
    opened.value = { set: toSetForm(answer.set), first: answer.set === null ? made() : null }
    form.value = clone(opened.value)
    outcome.value = null
    tried.value = null
    heading.begun()
    kept.begun()
  },
  { immediate: true },
)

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

const beside = computed(() => place.value === 'ready' && editable.value)

const idOf = (path: string) => pathId(ids, path)
/** The options each check of the first case draws, and the label its field says for one, by the check's place. */
const { drawn, optionLabel } = checkPlaces(() => form.value.first?.checks ?? [], () => registry.value)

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

  return withChoiceFault({ items: found.items.map((item) => ({ ...item, target: item.target === null ? null : domPath(item.target) })), byField }, fields.value)
})

const errorsOf = (path: string): string[] => said.value.byField[path] ?? []
const { errorId, invalid, described } = faultAria(idOf, errorsOf)

const { forget, moved } = forgetSaid(
  outcome,
  tried,
  (one) => one.fields,
  (one, fields) => ({ ...one, fields }),
)

const mapped = (server: string): string | null => {
  const target = fieldFor(server, drawn)

  return target === null ? null : domPath(target)
}

/** A field typed in again loses what was said of it, and an edit of the first case's turns, checks or examples the last try's marks. */
function typed(path: string): void {
  forget((server) => mapped(server) !== path)
  tried.value = untried(tried.value, path)
}

const addGroupButton = ref<HTMLButtonElement | null>(null)

async function addGroup(): Promise<void> {
  form.value.set.groups.push(newGroup())
  moved('groups')
  await focusDrawnId(idOf(`groups.${form.value.set.groups.length - 1}.name`))
}

async function removeGroup(at: number): Promise<void> {
  await removeRowInPlace(form.value.set.groups, at, () => moved('groups'), addGroupButton)
}

const { summary, summaryBox, toSummary } = useRefusedSummary(
  tried,
  () => said.value.items.length,
  (listed) => (outcome.value === null ? null : { heading: heading.over(outcome.value, CASES.setNotSaved), intro: listed > 0 ? CASES.setThese : null, alert: alertShown(outcome.value.alert, listed), stale: outcome.value.stale }),
)

const blocked = computed(() => (waiting.value && form.value.first !== null) || (form.value.set.judge.on && (judgeUnsendable.value.model || judgeUnsendable.value.rules || judgeWaits(form.value.set.judge).length > 0)))

const formBox = ref<HTMLFormElement | null>(null)

const close = () => router.push({ name: 'cases', params: { slug: props.slug } })

async function save(): Promise<void> {
  if (busy.value !== null || !editable.value) {
    return
  }

  if (blocked.value) {
    focusFirstInvalid(formBox.value, saveButton.value, refusedIds(said.value.byField, idOf))

    return
  }

  const first = form.value.first
  const id = first === null ? null : idRefusal(first.id)
  const own_ = { ...setFaults(form.value.set), ...(id === null ? {} : { id: [id] }), ...choiceFault(first) }

  if (Object.keys(own_).length > 0) {
    tried.value = null
    outcome.value = { saved: false, stamp: null, stale: false, lost: false, alert: CASE_WORDS.setProblems, fields: own_ }
    await toSummary()

    return
  }

  busy.value = 'save'
  const sent = kept.sending()
  const result = await outcomeOfSend(
    () => put(`flows/${encodeURIComponent(props.slug)}/cases-set`, setBody(form.value.set, stamp.value, first ?? undefined)),
    (status, body) => saveOutcome('set', status, body),
  )

  busy.value = null

  if (result.saved) {
    kept.saved(sent)
    announceCases(props.slug, savedWords(first?.id ?? null, 'set'))
    await close()

    return
  }

  heading.refused(result)
  tried.value = null
  outcome.value = result
  await toSummary()
}

/** The first case's part of the form. */
const firstFields = ref<HTMLElement | null>(null)
const saveButton = ref<HTMLButtonElement | null>(null)

/** The first case tried against the groups the form is making with it, since the flow has none stored. */
async function tryFirst(): Promise<void> {
  const first = form.value.first

  if (busy.value !== null || first === null) {
    return
  }

  if (waiting.value) {
    focusFirstInvalid(firstFields.value, saveButton.value, refusedIds(said.value.byField, idOf))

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

const readAgain = (): Promise<void> => kept.readAgain(() => readAgainAfterStale(data, reload, outcome, afterReadAgain))

const buttonClass = 'box-border flex h-9 cursor-pointer items-center justify-center rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink'

const judgeFaults = computed(() => Object.fromEntries(JUDGE_MODEL_KEYS.map((key) => [key, errorsOf(`judge.${key}`)])))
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
  <div :class="frameColumnClass">
    <div class="flex flex-col gap-1.5">
      <FlowCrumbs :slug="slug" :name="name" :section="{ route: 'cases', text: CASES.breadcrumb }" :current="CASES.setBreadcrumb" />
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ CASES.setHeading(name) }}</h1>
      <p class="m-0 max-w-[80ch] text-muted">{{ CASES.setLead }}<template v-if="form.first !== null">{{ ' ' }}{{ CASES.firstLead }}</template></p>
    </div>

    <SideLayout shape="form" :side="beside">
      <KeptPage :form="kept" :state="place" :forbidden="forbidden" :missing="run.missing.value">
        <template v-if="data">
          <!-- A set that cannot be read here: each fault in a line, and why nothing is saved from here. -->
          <CaseUnreadable v-if="!readable" :problems="data.problems" />

          <form v-if="editable" :key="kept.drawn.value" ref="formBox" class="m-0 min-w-0" novalidate @submit.prevent="save">
            <KeptFields :form="kept">
              <FilledFromRun v-if="form.first?.from !== undefined" :from="form.first.from" first />
              <CaseRefused ref="summaryBox" :ids="ids" :summary="summary" :items="said.items" :id-of="idOf" @read-again="readAgain" />

              <FormSection :id="`${ids}-runs-heading`" :heading="CASES.runs">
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
                  <p :id="`${ids}-runs-help`" :class="fieldHelpClass">{{ CASES.runsHelp }}</p>
                  <FieldFaults :id="errorId('runs')" :lines="errorsOf('runs')" />
                </div>
              </FormSection>

              <FormSection :id="`${ids}-groups-heading`" :heading="CASES.groups" :lead="CASES.groupsHelp">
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
                <p :id="`${ids}-threshold-help`" :class="fieldHelpClass">{{ CASES.thresholdHelp }}</p>
                <div class="border-t border-line pt-3.5">
                  <button ref="addGroupButton" type="button" :class="[buttonClass, 'inline-flex']" @click="addGroup">{{ CASES.addGroup }}</button>
                </div>
              </FormSection>

              <FormSection :id="`${ids}-judge-heading`" :heading="CASES.judge">
                <label class="flex min-h-7 cursor-pointer items-center gap-2">
                  <input v-model="form.set.judge.on" type="checkbox" :class="checkClass" />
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
                    <p :id="`${ids}-judge-asked-help`" :class="fieldHelpClass">{{ CASES.askedHelp }}</p>
                    <FieldFaults :id="errorId('judge.asked')" :lines="errorsOf('judge.asked')" />
                  </div>
                  <div :id="idOf('judge.not_asked')" class="flex min-w-0 flex-col gap-1">
                    <span :id="`${ids}-not-asked-label`" :class="formLabelClass">{{ CASES.notAsked }}</span>
                    <p :id="`${ids}-not-asked-help`" :class="fieldHelpClass">{{ CASES.notAskedHelp }}</p>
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
              </FormSection>

              <!-- A flow with no set yet: its first case, saved with the set. -->
              <div v-if="form.first !== null" ref="firstFields" class="contents">
                <CaseFields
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
              </div>

              <template #foot>
                <div :class="formActionsClass">
                  <button v-if="form.first !== null" type="button" :disabled="kept.waits.value" :aria-disabled="busy !== null || waiting ? 'true' : undefined" :class="[actionClass, 'border-line-strong bg-surface text-ink', offClass]" @click="tryFirst">
                    {{ busy === 'try' ? CASES.trying : CASES.try }}
                  </button>
                  <button ref="saveButton" type="submit" :disabled="kept.waits.value" :aria-disabled="busy !== null || blocked ? 'true' : undefined" :class="[actionClass, saveActionClass, offClass]">
                    {{ busy === 'save' ? CASES.saving : CASES.saveSet }}
                  </button>
                  <button type="button" :class="[actionClass, 'border-line-strong bg-surface text-ink']" @click="kept.cancel(close)">{{ CASES.cancel }}</button>
                </div>
                <KeptFoot :form="kept" />
              </template>
            </KeptFields>
          </form>
        </template>
      </KeptPage>

      <template v-if="data !== null" #side>
        <SetCases v-if="set !== null && set.cases.length > 0" :id="`${ids}-beside-cases`" :cases="set.cases" :groups="Object.keys(set.groups).length" />
        <LastCaseChanges :id="`${ids}-beside-last`" :slug="slug" :changes="data.changes" />
      </template>
    </SideLayout>
  </div>
</template>
