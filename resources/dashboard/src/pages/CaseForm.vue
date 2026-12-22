<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { failureOf, post, put, remove } from '../api'
import CaseFields from '../components/CaseFields.vue'
import CaseRead from '../components/CaseRead.vue'
import PageState from '../components/PageState.vue'
import { drawnBy, saidOf } from '../cases/checks'
import { useApprovalNodes } from '../cases/nodes'
import { caseBody, newCase, toForm, tryBody, type CaseForm } from '../cases/form'
import { afterReadAgain, CASE_WORDS, saveOutcome, untried, type SaveOutcome, type TryOutcome } from '../cases/outcome'
import { alertShown, announceCases, CASES, fieldFor, idRefusal, placed } from '../cases/page'
import { sendTry, triedAbove } from '../cases/try'
import { confirmDelete, NO_READ, savedWords } from '../cases/words'
import { edited } from '../fences/page'
import { useLeaving } from '../leaving'
import { controlIn, focusFirstInvalid, focusHeading } from '../navigation'
import { useNewest } from '../cases/newest'
import { useResource } from '../resource'
import { formOfTakes, useKept } from '../startFields'
import type { CasesAnswer, FlowShown, Registry } from '../types'
import { pathId } from '../components/fields/ids'
import { actionClass, secondaryButton36Class } from '../style'

/**
 * A case of a flow at `/flows/:slug/cases/:id`, and the form of a new one at `/flows/:slug/cases/new`. `casePlexus`
 * allows a change; anyone else who may read the set only reads the case, as does everyone while the stored set cannot
 * be read here. A save sends the stamp the page read: one made over another's change is refused.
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
const readable = computed(() => (data.value?.problems.length ?? 0) === 0)
const editable = computed(() => data.value !== null && data.value.can_change && readable.value && set.value !== null && (isNew.value || found.value !== null))
/** The approval nodes of the active version and of the newest one, which the form asks the answers for; null until they are read. */
const nodes = useApprovalNodes(flow, flowState, () => editable.value)
const registryRead = useResource<Registry>(() => 'registry')
const newest = useNewest(() => props.slug)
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

  return nodes.value === null || newest.state.value === 'loading' ? 'loading' : 'ready'
})
const forbidden = computed(() => (data.value === null ? NO_READ : CASE_WORDS.notAllowed))

const registry = computed(() => data.value?.checks ?? [])
const groups = computed(() => Object.entries(set.value?.groups ?? {}).map(([group, read]) => ({ name: group, kind: typeof read.kind === 'string' ? read.kind : '' })))

const clone = <T,>(value: T): T => JSON.parse(JSON.stringify(value)) as T
const stamp = ref<string | null>(null)
const originalId = ref<string | null>(null)
const opened = ref<CaseForm>(newCase([]))
const form = ref<CaseForm>(newCase([]))
const outcome = ref<{ kind: 'save' | 'delete'; said: SaveOutcome } | null>(null)
const tried = ref<TryOutcome | null>(null)
const busy = ref<'save' | 'try' | 'delete' | null>(null)
// The form goes on to the flow's cases after a save or a delete: leaving then asks nothing.
let own = false

// The cases and the flow are being read again: the form stays as it is until both are there.
let again = false

/** What the flow's newest kept start of the event names, where its trigger is an event's that names nothing; null while it is read. */
const kept = useKept(() => props.slug, () => data.value?.takes)

/** The form starts from the case as read, once the approval nodes and what an event's kept start names are known too. */
function begin(): void {
  if (data.value === null || nodes.value === null || kept.value === null) {
    return
  }

  stamp.value = data.value.stamp
  originalId.value = found.value?.id ?? null
  const { fields, source } = formOfTakes(data.value.takes, kept.value)
  opened.value = found.value === null ? newCase(groups.value.map((group) => group.name), nodes.value, fields, source) : toForm(found.value, nodes.value, fields, source)
  form.value = clone(opened.value)
  outcome.value = null
  tried.value = null
}

// It starts again when the cases are read anew or another case is opened here.
watch(
  [data, nodes, () => props.id, kept],
  ([, , id], [, , before]) => {
    if (!again || id !== before) {
      begin()
    }
  },
  { immediate: true },
)

useLeaving(() => (!own && editable.value && edited(opened.value, form.value) ? CASES.leaveCase : null))

const idOf = (path: string) => pathId(ids, path)
/** The options each check of the form draws, and the label its field says for one, by the check's place. */
const checkAt = (at: number) => form.value.checks[at] ?? null
const drawn = (at: number): string[] => {
  const check = checkAt(at)

  return check === null ? [] : drawnBy(check, saidOf(registry.value, check.use))
}
const optionLabel = (at: number, key: string): string | null => saidOf(registry.value, checkAt(at)?.use ?? '')?.fields.find((field) => field.key === key)?.label ?? null

/** What the server and the form said, by the server's places: the last save's or delete's, else the last try's. */
const fields = computed(() => outcome.value?.said.fields ?? tried.value?.fields ?? {})
const said = computed(() => placed(fields.value, drawn, optionLabel))

function forget(keep: (path: string) => boolean): void {
  const kept = (given: Record<string, string[]>) => Object.fromEntries(Object.entries(given).filter(([path]) => keep(path)))

  if (outcome.value !== null) {
    outcome.value = { ...outcome.value, said: { ...outcome.value.said, fields: kept(outcome.value.said.fields) } }
  }

  if (tried.value !== null) {
    tried.value = { ...tried.value, fields: kept(tried.value.fields) }
  }
}

/**
 * A field typed in again loses what was said of it, and an edit of a turn, a check or an example the last try's marks.
 */
function typed(path: string): void {
  forget((server) => fieldFor(server, drawn) !== path)
  tried.value = untried(tried.value, path)
}

/**
 * A row removed moves the rows after it: what was said of them by their place is dropped, and the last try's marks too.
 */
function moved(prefix: string): void {
  forget((server) => server !== prefix && !server.startsWith(`${prefix}.`))
  tried.value = untried(tried.value, prefix)
}

/** The box above the form: what refused the last save, delete or try; null while nothing did. */
const summary = computed(() => {
  const listed = said.value.items.length

  if (outcome.value !== null) {
    return {
      heading: outcome.value.kind === 'delete' ? CASES.notDeleted : CASES.notSaved,
      intro: listed > 0 ? CASES.setThese : null,
      alert: alertShown(outcome.value.said.alert, listed),
      stale: outcome.value.said.stale,
    }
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

/** What the form finds itself before a save is sent: the id `new`. */
function ownFaults(): Record<string, string[]> {
  const id = idRefusal(form.value.id)

  return id === null ? {} : { id: [id] }
}

const casePath = (id: string) => `flows/${encodeURIComponent(props.slug)}/cases/${encodeURIComponent(id)}`

async function answer(send: () => Promise<unknown>): Promise<SaveOutcome> {
  try {
    return saveOutcome('case', 200, await send())
  } catch (error) {
    const fault = failureOf(error)
    return saveOutcome('case', fault.status, fault.body)
  }
}

async function done(words: string): Promise<void> {
  own = true
  announceCases(props.slug, words)
  await router.push({ name: 'cases', params: { slug: props.slug } })
}

/** A field of the case still waits: nothing is sent until it is mended. */
const waiting = ref(false)
const formBox = ref<HTMLFormElement | null>(null)
const saveButton = ref<HTMLButtonElement | null>(null)

async function save(): Promise<void> {
  if (busy.value !== null || !editable.value) {
    return
  }

  if (waiting.value) {
    focusFirstInvalid(formBox.value, saveButton.value)

    return
  }

  const own_ = ownFaults()

  if (Object.keys(own_).length > 0) {
    tried.value = null
    outcome.value = { kind: 'save', said: { saved: false, stamp: null, stale: false, alert: CASE_WORDS.caseProblems, fields: own_ } }
    await toSummary()

    return
  }

  busy.value = 'save'
  const body = caseBody(form.value, stamp.value)
  const result = await answer(() => (originalId.value === null ? post(`flows/${encodeURIComponent(props.slug)}/cases`, body) : put(casePath(originalId.value), body)))
  busy.value = null

  if (result.saved) {
    await done(savedWords(form.value.id, 'case'))

    return
  }

  tried.value = null
  outcome.value = { kind: 'save', said: result }
  await toSummary()
}

async function tryChecks(): Promise<void> {
  if (busy.value !== null || !editable.value) {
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
  const result = await answer(() => remove(casePath(id), { stamp: stamp.value }))
  busy.value = null

  if (result.saved) {
    await done(savedWords(id, 'deleted'))

    return
  }

  tried.value = null
  outcome.value = { kind: 'delete', said: result }
  await toSummary()
}

/**
 * After a stale save: the cases as they are now, with their stamp, and the flow, whose active version or newest
 * one may be another; nothing typed is kept. A read that fails keeps the form, the stamp and "Read them again", and says so.
 */
async function readAgain(): Promise<void> {
  if (again) {
    return
  }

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
  <!-- The form keeps to 960 px from the frame's left edge, as the fences' form keeps to a measure of its own. -->
  <div class="flex w-full max-w-[960px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'versions', params: { slug } }" class="min-w-0 text-muted no-underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'cases', params: { slug } }" class="text-muted no-underline">{{ CASES.breadcrumb }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <span class="min-w-0 text-ink [overflow-wrap:anywhere]">{{ id ?? CASES.newBreadcrumb }}</span>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere]">{{ id === undefined ? CASES.newHeading : CASES.caseHeading(id) }}</h1>
      <!-- Said once the cases are read: until then the page cannot tell which lead is the reader's. -->
      <p v-if="data !== null" class="m-0 max-w-[80ch] text-muted">{{ editable ? CASES.caseLead : CASES.readLead }}</p>
    </div>

    <PageState :state="place" :forbidden="forbidden" :missing="id === undefined ? null : CASES.noCase(id)">
      <template v-if="data">
        <!-- A stored set that cannot be read here: each fault in a line, and why nothing is saved from here. -->
        <div v-if="!readable" class="flex min-w-0 flex-col gap-1 rounded-xl border border-warn-line bg-warn-tint px-5 py-4 text-warn-ink">
          <p v-for="(problem, at) in data.problems" :key="at" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]">{{ problem }}</p>
          <p class="m-0 max-w-[80ch] font-medium">{{ CASES.unreadable }}</p>
        </div>

        <!-- A new case of a flow with no set: the set's runs and groups come first, and the set's own form holds its
             first case. -->
        <p v-if="id === undefined && set === null" class="m-0">
          {{ CASES.noSetYet }}
          <RouterLink :to="{ name: 'case-set', params: { slug } }" class="text-ink underline">{{ CASES.editSet }}</RouterLink>
        </p>

        <form v-else-if="editable" ref="formBox" class="m-0 flex min-w-0 flex-col gap-5" novalidate @submit.prevent="save">
          <!-- What refused a save, a delete or a try, above the form; the focus is moved to it. -->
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

          <div class="flex min-w-0 flex-wrap items-center gap-3 max-sm:flex-col max-sm:items-stretch">
            <button type="button" :aria-disabled="busy !== null ? 'true' : undefined" :class="[actionClass, 'border-line-strong bg-surface text-ink']" @click="tryChecks">
              {{ busy === 'try' ? CASES.trying : CASES.try }}
            </button>
            <button ref="saveButton" type="submit" :aria-disabled="busy !== null || waiting ? 'true' : undefined" :class="[actionClass, 'border-accent bg-accent px-4 text-surface']">
              {{ busy === 'save' ? CASES.saving : CASES.save }}
            </button>
            <RouterLink :to="{ name: 'cases', params: { slug } }" :class="[actionClass, 'border-line-strong bg-surface text-ink no-underline']">{{ CASES.cancel }}</RouterLink>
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
          <p class="m-0 text-muted">{{ CASES.leaving }}</p>
        </form>

        <CaseRead v-else-if="found !== null" :read="found" :checks="registry" />
      </template>
    </PageState>
  </div>
</template>
