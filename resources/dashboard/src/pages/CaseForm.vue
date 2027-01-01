<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { outcomeOfSend, post, put, remove } from '../api'
import FlowCrumbs from '../components/FlowCrumbs.vue'
import CaseFields from '../components/CaseFields.vue'
import CaseRead from '../components/CaseRead.vue'
import CaseUnreadable from '../components/CaseUnreadable.vue'
import KeptFields from '../components/KeptFields.vue'
import KeptFoot from '../components/KeptFoot.vue'
import KeptPage from '../components/KeptPage.vue'
import LastCaseChanges from '../components/LastCaseChanges.vue'
import SideLayout from '../components/SideLayout.vue'
import TheSet from '../components/TheSet.vue'
import CaseRefused from '../components/CaseRefused.vue'
import FilledFromRun from '../components/FilledFromRun.vue'
import { checkPlaces } from '../cases/checks'
import { useRefusedSummary } from '../cases/refused'
import { useCaseNodes } from '../cases/nodes'
import { useNewest } from '../cases/newest'
import { caseBody, newCase, toForm, tryBody, type CaseForm } from '../cases/form'
import { CASE_SHAPE, keptCase, resumedCase, type KeptCase } from '../cases/kept'
import { afterReadAgain, CASE_WORDS, forgetSaid, saveOutcome, untried, type SaveOutcome, type TryOutcome } from '../cases/outcome'
import { alertShown, announceCases, CASES, fieldFor, forbiddenWords, idRefusal, mayChange, placed, readableSet, refusedIds, waitsUnread } from '../cases/page'
import { choiceFault, filledBy, useRunPage, withChoiceFault } from '../cases/runFill'
import { sendTry, triedAbove } from '../cases/try'
import { confirmDelete, savedWords } from '../cases/words'
import { useKeptForm } from '../drafts/form'
import { focusFirstInvalid, focusHeading } from '../navigation'
import { useRefusedHeading } from '../refusedHeading'
import { useResource } from '../resource'
import { clone, sentence } from '../plain'
import { formOfTakes, useKept as useKeptStart } from '../startFields'
import type { CasesAnswer, FlowShown } from '../types'
import { pathId } from '../components/fields/ids'
import { offClass } from '../components/fields/style'
import { actionClass, saveActionClass, frameColumnClass, formActionsClass } from '../style'

/**
 * A case of a flow at `/flows/:slug/cases/:id`, or the form of a new one at `/flows/:slug/cases/new`. `casePlexus` allows
 * a change; without it, or while the stored set cannot be read here, the case is only read. A save made over another's
 * change is refused by the stamp the page read. Edits not saved are kept in the browser.
 */
const props = defineProps<{ slug: string; id?: string }>()

const router = useRouter()
const ids = useId()

const { data, state, reload } = useResource<CasesAnswer>(() => `flows/${encodeURIComponent(props.slug)}/cases`)
const { data: flow, state: flowState, reload: readFlow } = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)
const name = computed(() => flow.value?.flow.name ?? props.slug)

const isNew = computed(() => props.id === undefined)
const set = computed(() => data.value?.set ?? null)
const found = computed(() => (props.id === undefined ? null : (set.value?.cases.find((one) => one.id === props.id) ?? null)))
const readable = computed(() => readableSet(data.value))
const editable = computed(() => mayChange(data.value) && set.value !== null && (isNew.value || found.value !== null))
/** The nodes the form asks at, of the active version and of the newest one; null until they are read. */
const nodes = useCaseNodes(flow, flowState, () => editable.value)
const newest = useNewest(() => props.slug)
const run = useRunPage('case-new', () => props.slug, () => data.value, () => kept.leave(), () => isNew.value)
const place = computed(() => {
  if (state.value !== 'ready' || data.value === null) {
    return state.value
  }

  if (!isNew.value && found.value === null) {
    return 'missing'
  }

  if (isNew.value && !data.value.can_change) {
    return 'forbidden'
  }

  return run.away.value ?? (nodes.value === null || newest.state.value === 'loading' ? 'loading' : 'ready')
})
const forbidden = computed(() => forbiddenWords(data.value))

const registry = computed(() => data.value?.checks ?? [])
const groups = computed(() => Object.entries(set.value?.groups ?? {}).map(([group, read]) => ({ name: group, kind: typeof read.kind === 'string' ? read.kind : '' })))

const stamp = ref<string | null>(null)
const originalId = ref<string | null>(null)
const opened = ref<CaseForm>(newCase([]))
const form = ref<CaseForm>(newCase([]))
const heading = useRefusedHeading()
const outcome = ref<{ kind: 'save' | 'delete'; said: SaveOutcome } | null>(null)
const tried = ref<TryOutcome | null>(null)
const busy = ref<'save' | 'try' | 'delete' | null>(null)
/** A field of the case still waits: nothing is sent until it is mended. */
const waiting = ref(false)

const kept = useKeptForm<KeptCase>({
  place: 'case',
  shape: CASE_SHAPE,
  id: () => `${props.slug}/${props.id ?? 'new'}`,
  // The edits wait where there is no form to put them in: a new case of a flow with no set, a set that cannot be read.
  state: () => (run.away.value !== null || (place.value === 'ready' && (waitsUnread(data.value) || (isNew.value && set.value === null))) ? 'loading' : place.value),
  mayChange: () => editable.value,
  name: () => sentence(form.value.id) ?? props.id ?? null,
  of: () => name.value,
  to: () => router.resolve(props.id === undefined ? { name: 'case-new', params: { slug: props.slug } } : { name: 'case', params: { slug: props.slug, id: props.id } }).fullPath,
  against: () => stamp.value,
  opened: () => keptCase(opened.value),
  now: () => keptCase(form.value),
  put: (held) => (form.value = resumedCase(held, opened.value)),
  question: CASES.leaveCase,
  ids,
  redrawn: () => (waiting.value = false),
})

// The cases and the flow are being read again: the form stays as it is until both are there.
let again = false

/** What the flow's newest kept start of the event names, where its trigger is an event's that names nothing; null while it is read. */
const keptStart = useKeptStart(() => props.slug, () => data.value?.takes)

/** The form starts from the case as read, once the nodes it asks at and what an event's kept start names are known too. */
function begin(): void {
  if (data.value === null || nodes.value === null || keptStart.value === null || run.away.value !== null) {
    return
  }

  stamp.value = data.value.stamp
  originalId.value = found.value?.id ?? null
  const { fields, source } = formOfTakes(data.value.takes, keptStart.value)
  opened.value = found.value === null ? filledBy(run.read.value, newCase(groups.value.map((group) => group.name), nodes.value, fields, source)) : toForm(found.value, nodes.value, fields, source)
  form.value = clone(opened.value)
  outcome.value = null
  tried.value = null
  heading.begun()
  kept.begun()
}

// It starts again when the cases are read anew or another case is opened here.
watch(
  [data, nodes, () => props.id, keptStart, run.read, run.away],
  ([, , id], [, , before]) => {
    if (!again || id !== before) {
      begin()
    }
  },
  { immediate: true },
)

/** A form filled from a run is drawn while kept edits wait; any other is drawn once they are answered. */
const formDrawn = computed(() => editable.value && (!kept.waits.value || run.read.value !== null))
/** Whether something stands in the form's place for the column to be beside: the form, or the case to be read. */
const beside = computed(() => place.value === 'ready' && (formDrawn.value || found.value !== null))

const idOf = (path: string) => pathId(ids, path)
/** The options each check of the form draws, and the label its field says for one, by the check's place. */
const { drawn, optionLabel } = checkPlaces(() => form.value.checks, () => registry.value)

/** What the server and the form said, by the server's places: the last save's or delete's, else the last try's. */
const fields = computed(() => outcome.value?.said.fields ?? tried.value?.fields ?? {})
const said = computed(() => withChoiceFault(placed(fields.value, drawn, optionLabel), fields.value))

const { forget, moved } = forgetSaid(
  outcome,
  tried,
  (one) => one.said.fields,
  (one, fields) => ({ ...one, said: { ...one.said, fields } }),
)

/**
 * A field typed in again loses what was said of it, and an edit of a turn, a check or an example the last try's marks.
 */
function typed(path: string): void {
  forget((server) => fieldFor(server, drawn) !== path)
  tried.value = untried(tried.value, path)
}

/** The box above the form: what refused the last save, delete or try; null while nothing did. */
const { summary, summaryBox, toSummary } = useRefusedSummary(
  tried,
  () => said.value.items.length,
  (listed) => {
    if (outcome.value === null) {
      return null
    }

    return {
      heading: heading.over(outcome.value.said, outcome.value.kind === 'delete' ? CASES.notDeleted : CASES.notSaved),
      intro: listed > 0 ? CASES.setThese : null,
      alert: alertShown(outcome.value.said.alert, listed),
      stale: outcome.value.said.stale,
    }
  },
)

/** What the form finds itself before a save is sent: the id `new`, and a choice still owed. */
function ownFaults(): Record<string, string[]> {
  const id = idRefusal(form.value.id)

  return { ...(id === null ? {} : { id: [id] }), ...choiceFault(form.value) }
}

const casePath = (id: string) => `flows/${encodeURIComponent(props.slug)}/cases/${encodeURIComponent(id)}`

async function answer(send: () => Promise<unknown>, does: 'save' | 'delete'): Promise<SaveOutcome> {
  const result = await outcomeOfSend(send, (status, body) => saveOutcome('case', status, body, does))

  if (!result.saved) {
    heading.refused(result)
  }

  return result
}

const close = () => router.push({ name: 'cases', params: { slug: props.slug } })

async function done(words: string): Promise<void> {
  announceCases(props.slug, words)
  await close()
}

const formBox = ref<HTMLFormElement | null>(null)
const saveButton = ref<HTMLButtonElement | null>(null)

/** Whether a field still waits, so nothing is sent; the person is taken to it. */
function held(): boolean {
  if (waiting.value) {
    focusFirstInvalid(formBox.value, saveButton.value, refusedIds(said.value.byField, idOf))
  }

  return waiting.value
}

async function save(): Promise<void> {
  if (busy.value !== null || !editable.value) {
    return
  }

  if (held()) {
    return
  }

  const own_ = ownFaults()

  if (Object.keys(own_).length > 0) {
    tried.value = null
    outcome.value = { kind: 'save', said: { saved: false, stamp: null, stale: false, lost: false, alert: CASE_WORDS.caseProblems, fields: own_ } }
    await toSummary()

    return
  }

  busy.value = 'save'
  const sent = kept.sending()
  const body = caseBody(form.value, stamp.value)
  const result = await answer(() => (originalId.value === null ? post(`flows/${encodeURIComponent(props.slug)}/cases`, body) : put(casePath(originalId.value), body)), 'save')
  busy.value = null

  if (result.saved) {
    kept.saved(sent)
    await done(savedWords(form.value.id, 'case'))

    return
  }

  tried.value = null
  outcome.value = { kind: 'save', said: result }
  await toSummary()
}

async function tryChecks(): Promise<void> {
  if (busy.value !== null || !editable.value || held()) {
    return
  }

  outcome.value = null
  busy.value = 'try'
  tried.value = await sendTry(props.slug, tryBody(form.value, { originalId: originalId.value }))
  busy.value = null

  // A try refused is said above the form; one played is said by its line and its marks.
  if (triedAbove(tried.value)) {
    await toSummary()
  }
}

async function deleteCase(): Promise<void> {
  const id = originalId.value

  if (busy.value !== null || !editable.value || id === null || !window.confirm(confirmDelete(id))) {
    return
  }

  busy.value = 'delete'
  const result = await answer(() => remove(casePath(id), { stamp: stamp.value }), 'delete')
  busy.value = null

  if (result.saved) {
    kept.leave()
    await done(savedWords(id, 'deleted'))

    return
  }

  tried.value = null
  outcome.value = { kind: 'delete', said: result }
  await toSummary()
}

/**
 * After a stale save: the cases as they are now, with their stamp, and the flow, whose active version or newest
 * one may be another; nothing typed stays in the form. A read that fails keeps the form, the stamp and "Read them again", and says so.
 */
async function readAgain(): Promise<void> {
  again = true
  // One after the other: a flow read while the cases are not would change the nodes under a form that stays.
  const read = (await reload(true)) && (await readFlow(true))
  again = false

  if (outcome.value !== null) {
    const after = afterReadAgain(outcome.value.said, read)
    outcome.value = after === null ? null : { ...outcome.value, said: after }
  }

  if (read) {
    begin()
    await focusHeading()
  }
}

</script>

<template>
  <div :class="frameColumnClass">
    <div class="flex flex-col gap-1.5">
      <FlowCrumbs :slug="slug" :name="name" :section="{ route: 'cases', text: CASES.breadcrumb }" :current="id ?? CASES.newBreadcrumb" wrap />
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ id === undefined ? CASES.newHeading : CASES.caseHeading(id) }}</h1>
      <!-- Said once the cases are read: until then the page cannot tell which lead is the reader's. -->
      <p v-if="data !== null" class="m-0 max-w-[80ch] text-muted">{{ editable ? CASES.caseLead : CASES.readLead }}</p>
    </div>

    <SideLayout shape="form" :side="beside">
      <KeptPage :form="kept" :state="place" :forbidden="forbidden" :missing="id === undefined ? run.missing.value : CASES.noCase(id)">
        <template v-if="data">
          <!-- A stored set that cannot be read here: each fault in a line, and why nothing is saved from here. -->
          <CaseUnreadable v-if="!readable" :problems="data.problems" />

          <!-- A new case of a flow with no set: the set's runs and groups come first, and the set's own form holds its
               first case. -->
          <p v-if="id === undefined && set === null" class="m-0">
            {{ CASES.noSetYet }}
            <RouterLink :to="{ name: 'case-set', params: { slug } }" class="text-ink underline">{{ CASES.editSet }}</RouterLink>
          </p>

          <!-- A form filled from a run is drawn under the line of the kept edits, not to be typed in until it is answered. -->
          <form v-else-if="formDrawn" :key="kept.drawn.value" ref="formBox" class="m-0 min-w-0" novalidate @submit.prevent="save">
            <KeptFields :form="kept">
              <FilledFromRun v-if="form.from !== undefined" :from="form.from" />
              <CaseRefused ref="summaryBox" :ids="ids" :summary="summary" :items="said.items" :id-of="idOf" @read-again="kept.readAgain(readAgain)" />
              <CaseFields
                :form="form"
                :registry="registry"
                :graph="newest.graph.value"
                :number="newest.number.value"
                :groups="groups"
                :faults="said.byField"
                :tried="tried"
                :id-of="idOf"
                :takes="data.takes ?? null"
                :slug="slug"
                @typed="typed"
                @invalid="waiting = $event"
                @moved="moved"
              />
              <template #foot>
                <div :class="formActionsClass">
                  <button type="button" :disabled="kept.waits.value" :aria-disabled="busy !== null || waiting ? 'true' : undefined" :class="[actionClass, 'border-line-strong bg-surface text-ink', offClass]" @click="tryChecks">
                    {{ busy === 'try' ? CASES.trying : CASES.try }}
                  </button>
                  <button ref="saveButton" type="submit" :disabled="kept.waits.value" :aria-disabled="busy !== null || waiting ? 'true' : undefined" :class="[actionClass, saveActionClass, offClass]">
                    {{ busy === 'save' ? CASES.saving : CASES.save }}
                  </button>
                  <button type="button" :class="[actionClass, 'border-line-strong bg-surface text-ink']" @click="kept.cancel(close)">{{ CASES.cancel }}</button>
                  <button
                    v-if="originalId !== null"
                    type="button"
                    :aria-disabled="busy !== null ? 'true' : undefined"
                    :class="[actionClass, 'border-fail bg-surface text-fail sm:ml-auto']"
                    @click="deleteCase"
                  >
                    {{ CASES.delete }}
                  </button>
                </div>
                <KeptFoot :form="kept" />
              </template>
            </KeptFields>
          </form>

          <CaseRead v-else-if="found !== null" :read="found" :checks="registry" />
        </template>
      </KeptPage>

      <template v-if="data !== null" #side>
        <TheSet v-if="set !== null" :id="`${ids}-beside-set`" :set="set" :stamp="data.stamp" :active="data.active" />
        <LastCaseChanges :id="`${ids}-beside-last`" :slug="slug" :changes="data.changes" />
      </template>
    </SideLayout>
  </div>
</template>
