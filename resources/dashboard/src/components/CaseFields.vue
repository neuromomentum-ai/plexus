<script setup lang="ts">
import { computed, nextTick, ref, shallowRef, toRaw, useId } from 'vue'
import { anyInvalid, markInvalid } from '../canvas'
import { newCheck, saidOf, setCheck, type CheckForm } from '../cases/checks'
import { newOutput, type OutputForm } from '../cases/examples'
import { filledTurn, newExample, newTurn, turnEdited, turnFaults, turnUnshown, type CaseForm } from '../cases/form'
import { versionLine } from '../cases/graph'
import type { TryOutcome } from '../cases/outcome'
import { CASES } from '../cases/page'
import { focusAfter, focusControlAfter } from '../navigation'
import { alsoGivenParts, type FormState } from '../runInputForm'
import { TIME } from '../schedules/write'
import { KEPT_UNREAD, NOTHING_NAMED } from '../startFields'
import type { Graph } from '../graph/edit'
import type { CheckDetail, InputTakes } from '../types'
import CaseApprovals from './CaseApprovals.vue'
import CheckOptions from './CheckOptions.vue'
import FieldFaults from './FieldFaults.vue'
import FillFromStart from './FillFromStart.vue'
import InputForm from './InputForm.vue'
import OutputParts from './OutputParts.vue'
import StoredOnly from './fields/StoredOnly.vue'
import { borderOf } from './fields/style'
import { keyMaker, removedAt, same } from '../plain'
import { faultAria } from './fields/ids'
import { boxedAreaClass, codeClass, formButtonClass, formLabelClass, headingClass, helpClass, inputClass, linkButtonClass, sectionClass } from '../style'

/**
 * The fields of a case: id and group, turns, the answers the flow's version asks for, checks with their options, and
 * good and bad examples. The form is the page's, changed in place; the page says what the server answered by field
 * (`faults`, `idOf`). `typed` and `moved` tell the page of a field typed, a row added or removed, a check chosen anew.
 * A turn is the form of the fields the newest version names, or a text box where it names none.
 */
const props = defineProps<{
  form: CaseForm
  registry: CheckDetail[]
  /** The newest version's graph and number, which a check's nodes and ports are chosen from; null with no version. */
  graph: Graph | null
  number: number | null
  groups: { name: string; kind: string }[]
  faults: Record<string, string[]>
  tried: TryOutcome | null
  idOf: (path: string) => string
  /** The heading of the first part: "The case" on its own page, "Its first case" beside a set made with it. */
  heading?: string
  /** What the newest version takes: whose fields the turns are, and whether a turn may be filled from an earlier run. */
  takes?: InputTakes | null
  slug: string
}>()

const emit = defineEmits<{ typed: [path: string]; moved: [prefix: string]; invalid: [invalid: boolean] }>()

const ids = useId()

/** The faults said at a place; at a turn, those that name no field its form draws, which stand under their fields. */
const errorsOf = (path: string): string[] => {
  const turn = /^turns\.(\d+)$/.exec(path)

  return turn === null ? (props.faults[path] ?? []) : faultsOfTurn(Number(turn[1])).left
}
const { errorId, invalid, described } = faultAria((path) => props.idOf(path), errorsOf)

const registered = (use: string): boolean => saidOf(props.registry, use) !== null
const asksPort = (use: string): boolean => (saidOf(props.registry, use)?.fields ?? []).some((field) => field.kind === 'port')

/** A check keeps its row, and what the fields of its options hold, while the form replaces it with the check as changed. */
const rowKeys = new WeakMap<object, number>()
const nextRowKey = keyMaker()
function rowKey(check: CheckForm): number {
  const raw = toRaw(check)

  if (!rowKeys.has(raw)) {
    rowKeys.set(raw, nextRowKey())
  }

  return rowKeys.get(raw)!
}

/** The checks and the examples that cannot be sent yet, by row: the form says so while any is. */
const unsendable = shallowRef<ReadonlyMap<string, ReadonlySet<string>>>(new Map())

function mark(part: 'checks' | 'examples', key: string, invalid: boolean): void {
  const before = anyInvalid(unsendable.value)

  unsendable.value = markInvalid(unsendable.value, part, key, invalid)
  if (anyInvalid(unsendable.value) !== before) {
    emit('invalid', !before)
  }
}

const markCheck = (check: CheckForm, invalid: boolean): void => mark('checks', String(rowKey(check)), invalid)

function replaceCheck(at: number, next: CheckForm): void {
  rowKeys.set(toRaw(next), rowKey(props.form.checks[at]!))
  props.form.checks[at] = next
}

function choose(at: number, use: string): void {
  replaceCheck(at, setCheck(props.form.checks[at]!, use))
  emit('moved', `checks.${at}`)
}

/** The options of a check, with the sentences the server said of each, by the option's key. */
function faultsOfCheck(at: number): Record<string, string[]> {
  const prefix = `checks.${at}.`

  return Object.fromEntries(Object.entries(props.faults).filter(([path]) => path.startsWith(prefix) && path !== `${prefix}use`).map(([path, lines]) => [path.slice(prefix.length), lines]))
}

/** The check as its options changed it: each option that differs is said as typed, so what the server said of it goes. */
function changeCheck(at: number, next: CheckForm): void {
  const before = props.form.checks[at]!.options

  replaceCheck(at, next)
  for (const key of new Set([...Object.keys(before), ...Object.keys(next.options)])) {
    if (!same(before[key], next.options[key])) {
      emit('typed', `checks.${at}.${key}`)
    }
  }
}

const focusField = (path: string): void => focusControlAfter(props.idOf(path))

function addTurn(): void {
  props.form.turns.push(newTurn(props.form.fields))
  emit('typed', `turns.${props.form.turns.length - 1}`)
  focusField(`turns.${props.form.turns.length - 1}`)
}

function removeTurn(at: number): void {
  props.form.turns.splice(at, 1)
  emit('moved', 'turns')
  focusField('turns.0')
}

/** Whose fields the turns are, said above them; null where a turn is a text box. */
const whose = computed(() => (props.form.fields !== null && props.takes !== null && props.takes !== undefined ? TIME.fieldsOf(props.takes.version) : null))

/** A turn of a flow started by hand, at a time or by a webhook may be filled from an earlier run; one started at a record or an event, from a firing. */
const fillKind = computed(() => {
  const trigger = props.takes?.trigger ?? ''

  return ['trigger.manual', 'trigger.schedule', 'trigger.webhook'].includes(trigger) ? 'run' : props.form.source !== null && props.form.fields !== null ? 'firing' : null
})

/** Whether the turns are a chat flow's, whose first field is the trigger's own text. */
const chat = computed(() => props.form.fields?.[0]?.chatText === true)

/** The fields a turn's form draws: none for a box, and a chat turn's text stands in its own box. */
const formFields = computed(() => (props.form.fields === null ? [] : chat.value ? props.form.fields.slice(1) : props.form.fields))

/** A turn's refused sentences, parted into the problems its form draws under their fields and the rest. */
function faultsOfTurn(at: number): { problems: Record<string, string[]>; left: string[] } {
  return turnFaults(props.faults[`turns.${at}`] ?? [], formFields.value, props.form.turns[at]?.state ?? {})
}

const chatTextOf = (state: FormState): string => {
  const text = state.text

  return text !== undefined && 'text' in text ? text.text : ''
}

/** The line of a turn's other keys: the keys it is also given that its box or its form does not show; null for none. */
const alsoOf = (at: number) => alsoGivenParts(turnUnshown(props.form.turns[at]!, props.form.fields, props.form.source), props.form.fields === null ? 'box' : 'form')
const moreId = (at: number): string | null => (alsoOf(at) === null ? null : `${ids}-turn-${at}-more`)

function setState(at: number, state: FormState): void {
  props.form.turns[at] = turnEdited(props.form.turns[at]!, state)
  emit('typed', `turns.${at}`)
}

function fill(at: number, input: Record<string, unknown>): void {
  props.form.turns[at] = { ...filledTurn(input, props.form.fields), key: props.form.turns[at]!.key }
  emit('typed', `turns.${at}`)
}

const addCheckButton = ref<HTMLButtonElement | null>(null)

function addCheck(): void {
  props.form.checks.push(newCheck())
  emit('typed', `checks.${props.form.checks.length - 1}.use`)
  focusField(`checks.${props.form.checks.length - 1}.use`)
}

async function removeCheck(at: number): Promise<void> {
  props.form.checks.splice(at, 1)
  emit('moved', 'checks')
  await nextTick()
  addCheckButton.value?.focus()
}

function addExample(kind: 'good' | 'bad'): void {
  props.form[kind].push(newExample())
  emit('typed', `${kind}.${props.form[kind].length - 1}`)
  focusField(`${kind}.${props.form[kind].length - 1}`)
}

async function removeExample(kind: 'good' | 'bad', at: number): Promise<void> {
  props.form[kind].splice(at, 1)
  emit('moved', kind)
  await nextTick()
  document.getElementById(`${ids}-add-${kind}`)?.focus()
}

/** The example as its parts changed it, and the page told that it was typed. */
function changeExample(kind: 'good' | 'bad', at: number, next: Partial<OutputForm>): void {
  props.form[kind][at] = { ...props.form[kind][at]!, ...next }
  emit('typed', `${kind}.${at}`)
}

/** Earlier answers are drawn where one is stored; they are added where the case has more than one turn. */
const showsEarlier = (example: { earlier: OutputForm[] | { stored: unknown } }): boolean => !Array.isArray(example.earlier) || example.earlier.length > 0 || props.form.turns.length > 1

function changeEarlier(kind: 'good' | 'bad', at: number, place: number, next: Partial<OutputForm>): void {
  const earlier = props.form[kind][at]!.earlier

  if (Array.isArray(earlier)) {
    changeExample(kind, at, { earlier: earlier.map((one, index) => (index === place ? { ...one, ...next } : one)) } as Partial<OutputForm>)
  }
}

function addEarlier(kind: 'good' | 'bad', at: number): void {
  const earlier = props.form[kind][at]!.earlier

  if (Array.isArray(earlier)) {
    changeExample(kind, at, { earlier: [...earlier, newOutput()] } as Partial<OutputForm>)
    focusAfter(`${ids}-${kind}-${at}-earlier-${earlier.length}-text`)
  }
}

function removeEarlier(kind: 'good' | 'bad', at: number, place: number): void {
  const earlier = props.form[kind][at]!.earlier

  if (Array.isArray(earlier)) {
    changeExample(kind, at, { earlier: removedAt(earlier, place) } as Partial<OutputForm>)
    focusAfter(`${ids}-${kind}-${at}-add-earlier`)
  }
}

const triedOf = (kind: 'good' | 'bad', at: number) => props.tried?.examples[`${kind}.${at}`] ?? null

const rowClass = 'm-0 flex min-w-0 flex-col gap-2 rounded-lg border border-solid border-line px-3 pb-3 pt-1'
const legendClass = 'px-1 text-[13px] font-semibold leading-[18px]'
const markClass = (does: boolean) => `ml-2 rounded-full border border-solid px-2 text-[13px] font-normal ${does ? 'border-pass text-pass-ink' : 'border-fail text-fail'}`
</script>

<template>
  <section :aria-labelledby="`${ids}-case`" :class="sectionClass">
    <h2 :id="`${ids}-case`" :class="headingClass">{{ heading ?? CASES.theCase }}</h2>
    <div class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,260px),1fr))] items-start gap-x-3 gap-y-2.5">
      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('id')" :class="formLabelClass">{{ CASES.id }}</label>
        <input
          :id="idOf('id')"
          v-model="form.id"
          type="text"
          autocomplete="off"
          spellcheck="false"
          :aria-invalid="invalid('id')"
          :aria-describedby="described('id', `${ids}-id-help`)"
          :class="[inputClass, borderOf(errorsOf('id').length > 0), 'font-mono text-[13px]']"
          @input="emit('typed', 'id')"
        />
        <p :id="`${ids}-id-help`" :class="helpClass">{{ CASES.idHelp }}</p>
        <FieldFaults :id="errorId('id')" :lines="errorsOf('id')" />
      </div>
      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('group')" :class="formLabelClass">{{ CASES.groupLabel }}</label>
        <select
          :id="idOf('group')"
          v-model="form.group"
          :aria-invalid="invalid('group')"
          :aria-describedby="described('group')"
          :class="[inputClass, borderOf(errorsOf('group').length > 0)]"
          @change="emit('typed', 'group')"
        >
          <option v-for="group in groups" :key="group.name" :value="group.name">{{ group.kind === '' ? group.name : `${group.name} (${group.kind})` }}</option>
          <!-- A group read that the set does not hold is kept as read, so that a save does not change it unseen. -->
          <option v-if="!groups.some((group) => group.name === form.group)" :value="form.group">{{ form.group }}</option>
        </select>
        <FieldFaults :id="errorId('group')" :lines="errorsOf('group')" />
      </div>
    </div>
  </section>

  <section :aria-labelledby="`${ids}-turns`" :class="sectionClass">
    <div class="flex flex-col gap-1">
      <h2 :id="`${ids}-turns`" :class="headingClass">{{ CASES.said }}</h2>
      <p class="m-0 max-w-[80ch] text-muted">{{ CASES.saidHelp }}</p>
      <p v-if="whose !== null" class="m-0 max-w-[80ch] text-muted">{{ whose }}</p>
    </div>
    <div v-for="(turn, at) in form.turns" :key="turn.key" class="flex min-w-0 flex-col gap-1">
      <FillFromStart v-if="fillKind !== null" :id="`${ids}-turn-${at}-fill`" :slug="slug" :kind="fillKind" class="mb-2" @fill="fill(at, $event)">
        <p :class="helpClass">{{ CASES.keptInCase }}</p>
      </FillFromStart>
      <!-- The place a fault of the turn links to: the turn's box, or the first control of its form. -->
      <!-- A chat flow's turn is its text first, in the turn's own box, and the fields its trigger names under it. -->
      <div v-if="form.fields !== null && chat" :id="idOf(`turns.${at}`)" class="flex min-w-0 flex-col gap-1">
        <label :for="`${ids}-turn-${at}-text`" :class="formLabelClass">{{ CASES.turn(at + 1) }}</label>
        <textarea
          :id="`${ids}-turn-${at}-text`"
          :value="chatTextOf(turn.state)"
          rows="2"
          :aria-invalid="invalid(`turns.${at}`)"
          :aria-describedby="described(`turns.${at}`, `${ids}-turn-${at}-help`, moreId(at))"
          :class="[boxedAreaClass, borderOf(errorsOf(`turns.${at}`).length > 0)]"
          @input="setState(at, { ...turn.state, text: { text: ($event.target as HTMLTextAreaElement).value } })"
        ></textarea>
        <p :id="`${ids}-turn-${at}-help`" :class="helpClass">{{ CASES.turnHelp }}</p>
        <InputForm
          v-if="form.fields.length > 1"
          :id="`${ids}-turn-${at}`"
          bare
          :fields="form.fields.slice(1)"
          :model-value="turn.state"
          :problems="faultsOfTurn(at).problems"
          class="mt-2"
          @update:model-value="setState(at, $event)"
        />
      </div>
      <div v-else-if="form.fields !== null" :id="idOf(`turns.${at}`)" class="min-w-0">
        <InputForm
          :id="`${ids}-turn-${at}`"
          :heading="CASES.turn(at + 1)"
          :fields="form.fields"
          :model-value="turn.state"
          :problems="faultsOfTurn(at).problems"
          :note="described(`turns.${at}`, moreId(at))"
          @update:model-value="setState(at, $event)"
        />
      </div>
      <!-- Nothing names the fields of the event the flow starts at, or they could not be read: there is no form to fill, and no text the run would be given. -->
      <p v-else-if="form.source !== null" :id="idOf(`turns.${at}`)" class="m-0 min-w-0 rounded-lg border border-line bg-ground px-3 py-2.5 text-[13px] leading-5 [overflow-wrap:anywhere]">
        {{ (form.source.unread ? KEPT_UNREAD : NOTHING_NAMED).before }}<code :class="codeClass">{{ form.source.name }}</code>{{ (form.source.unread ? KEPT_UNREAD : NOTHING_NAMED).after }}
      </p>
      <template v-else>
        <label :for="idOf(`turns.${at}`)" :class="formLabelClass">{{ CASES.turn(at + 1) }}</label>
        <textarea
          :id="idOf(`turns.${at}`)"
          v-model="turn.text"
          rows="2"
          :aria-invalid="invalid(`turns.${at}`)"
          :aria-describedby="described(`turns.${at}`, `${ids}-turn-${at}-help`, moreId(at))"
          :class="[boxedAreaClass, borderOf(errorsOf(`turns.${at}`).length > 0)]"
          @input="emit('typed', `turns.${at}`)"
        ></textarea>
        <p :id="`${ids}-turn-${at}-help`" :class="helpClass">{{ CASES.turnHelp }}</p>
      </template>
      <p v-if="moreId(at) !== null" :id="moreId(at)!" :class="helpClass">
        <template v-for="(part, place) in alsoOf(at)" :key="place"><code v-if="part.code" :class="codeClass">{{ part.text }}</code><template v-else>{{ part.text }}</template></template>
      </p>
      <FieldFaults :id="errorId(`turns.${at}`)" :lines="errorsOf(`turns.${at}`)" />
      <div v-if="form.turns.length > 1">
        <button type="button" :aria-label="CASES.removeTurn(at + 1)" :class="linkButtonClass" @click="removeTurn(at)">{{ CASES.remove }}</button>
      </div>
    </div>
    <div>
      <button type="button" :class="formButtonClass" @click="addTurn">{{ CASES.addTurn }}</button>
    </div>
  </section>

  <CaseApprovals v-if="form.approvals.nodes.length > 0" :form="form.approvals" :faults="faults" :id-of="idOf" @typed="(path) => emit('typed', path)" @moved="(prefix) => emit('moved', prefix)" />

  <section :aria-labelledby="`${ids}-checks`" :class="sectionClass">
    <div class="flex flex-col gap-1">
      <h2 :id="`${ids}-checks`" :class="headingClass">{{ CASES.checks }}</h2>
      <p class="m-0 max-w-[80ch] text-muted">{{ CASES.checksHelp }}</p>
    </div>
    <fieldset v-for="(check, at) in form.checks" :key="rowKey(check)" :class="rowClass">
      <legend :class="legendClass">{{ CASES.check(at + 1) }}</legend>
      <div class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,220px),1fr))] items-start gap-x-3 gap-y-2.5">
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="idOf(`checks.${at}.use`)" :class="formLabelClass">{{ CASES.checkLabel }}</label>
          <select
            :id="idOf(`checks.${at}.use`)"
            :value="check.use"
            :aria-invalid="invalid(`checks.${at}.use`)"
            :aria-describedby="described(`checks.${at}.use`)"
            :class="[inputClass, borderOf(errorsOf(`checks.${at}.use`).length > 0), 'font-mono text-[13px]']"
            @change="choose(at, ($event.target as HTMLSelectElement).value)"
          >
            <option v-if="check.use === ''" value="" disabled>{{ CASES.chooseCheck }}</option>
            <option v-for="one in registry" :key="one.name" :value="one.name">{{ one.name }}</option>
            <option v-if="check.use !== '' && !registered(check.use)" :value="check.use">{{ CASES.notRegistered(check.use) }}</option>
          </select>
          <FieldFaults :id="errorId(`checks.${at}.use`)" :lines="errorsOf(`checks.${at}.use`)" />
        </div>
      </div>
      <CheckOptions v-if="check.use !== ''" :check="check" :said="saidOf(registry, check.use)" :graph="graph" :number="number" :id="idOf(`checks.${at}`)" :faults="faultsOfCheck(at)" @update="changeCheck(at, $event)" @invalid="markCheck(check, $event)" />
      <p v-if="check.use !== '' && asksPort(check.use)" :class="[helpClass]">{{ versionLine(number) }}</p>
      <div>
        <button type="button" :aria-label="CASES.removeCheck(at + 1, check.use)" :class="formButtonClass" @click="removeCheck(at)">{{ CASES.remove }}</button>
      </div>
    </fieldset>
    <div :class="form.checks.length > 0 ? 'border-t border-line pt-3.5' : ''">
      <button ref="addCheckButton" type="button" :class="formButtonClass" @click="addCheck">{{ CASES.addCheck }}</button>
    </div>
  </section>

  <section :aria-labelledby="`${ids}-examples`" :class="sectionClass">
    <div class="flex flex-col gap-1">
      <h2 :id="`${ids}-examples`" :class="headingClass">{{ CASES.examples }}</h2>
      <p class="m-0 max-w-[80ch] text-muted">{{ CASES.examplesHelp }}</p>
    </div>
    <!-- How the last try went: there from the start, so that a screen reader hears its words when they come. -->
    <div role="status" :class="tried?.line ? 'rounded-lg bg-badge px-3.5 py-2.5' : 'sr-only'">
      <p class="m-0">{{ tried?.line ?? '' }}</p>
    </div>

    <template v-for="kind in (['good', 'bad'] as const)" :key="kind">
      <fieldset v-for="(example, at) in form[kind]" :key="`${kind}-${at}`" :class="rowClass">
        <legend :class="legendClass">
          {{ CASES.example(kind, at + 1) }}
          <span v-if="triedOf(kind, at) !== null" :class="markClass(triedOf(kind, at)!.does)">{{ triedOf(kind, at)!.legend }}</span>
        </legend>
        <label :for="idOf(`${kind}.${at}`)" :class="formLabelClass">{{ CASES.text }}</label>
        <textarea
          :id="idOf(`${kind}.${at}`)"
          v-model="example.text"
          rows="2"
          :aria-invalid="invalid(`${kind}.${at}`)"
          :aria-describedby="described(`${kind}.${at}`, triedOf(kind, at)?.why ? `${ids}-${kind}-${at}-why` : null)"
          :class="[boxedAreaClass, borderOf(errorsOf(`${kind}.${at}`).length > 0)]"
          @input="emit('typed', `${kind}.${at}`)"
        ></textarea>
        <p v-if="triedOf(kind, at)?.why" :id="`${ids}-${kind}-${at}-why`" :class="[helpClass, triedOf(kind, at)!.does ? '' : 'text-fail-ink']">{{ triedOf(kind, at)!.why }}</p>
        <FieldFaults :id="errorId(`${kind}.${at}`)" :lines="errorsOf(`${kind}.${at}`)" />
        <div class="flex min-w-0 flex-wrap items-center gap-x-5 gap-y-2">
          <label class="flex min-h-7 cursor-pointer items-center gap-2">
            <input v-model="example.fixed" type="checkbox" class="m-0 size-4 flex-none cursor-pointer accent-ink" @change="emit('typed', `${kind}.${at}`)" />
            <span>{{ CASES.fixed }}</span>
          </label>
        </div>
        <OutputParts :output="example" :id="`${ids}-${kind}-${at}`" :graph="graph" :number="number" @update="changeExample(kind, at, $event)" @invalid="mark('examples', `${kind}.${at}`, $event)" />
        <StoredOnly v-if="!Array.isArray(example.earlier)" :id="`${ids}-${kind}-${at}-earlier`" :label="CASES.earlier" :value="example.earlier.stored" :problems="[]" :why="CASES.earlierWhy" @restart="changeExample(kind, at, { earlier: [] } as Partial<OutputForm>)" />
        <div v-else-if="showsEarlier(example)" role="group" :aria-labelledby="`${ids}-${kind}-${at}-earlier-heading`" class="flex min-w-0 flex-col gap-2">
          <span :id="`${ids}-${kind}-${at}-earlier-heading`" :class="formLabelClass">{{ CASES.earlier }}</span>
          <p :class="helpClass">{{ CASES.earlierHelp }}</p>
          <fieldset v-for="(output, place) in example.earlier" :key="place" :class="rowClass">
            <legend :class="legendClass">{{ CASES.earlierN(place + 1) }}</legend>
            <label :for="`${ids}-${kind}-${at}-earlier-${place}-text`" :class="formLabelClass">{{ CASES.text }}</label>
            <textarea
              :id="`${ids}-${kind}-${at}-earlier-${place}-text`"
              :value="output.text"
              rows="2"
              :class="[boxedAreaClass, borderOf(false)]"
              @input="changeEarlier(kind, at, place, { text: ($event.target as HTMLTextAreaElement).value })"
            ></textarea>
            <div class="flex min-w-0 flex-wrap items-center gap-x-5 gap-y-2">
              <label class="flex min-h-7 cursor-pointer items-center gap-2">
                <input type="checkbox" :checked="output.fixed" class="m-0 size-4 flex-none cursor-pointer accent-ink" @change="changeEarlier(kind, at, place, { fixed: ($event.target as HTMLInputElement).checked })" />
                <span>{{ CASES.fixed }}</span>
              </label>
              <button type="button" :class="[formButtonClass, 'h-8']" @click="removeEarlier(kind, at, place)">{{ CASES.removeEarlier(place + 1) }}</button>
            </div>
            <OutputParts :output="output" :id="`${ids}-${kind}-${at}-earlier-${place}`" :graph="graph" :number="number" @update="changeEarlier(kind, at, place, $event)" @invalid="mark('examples', `${kind}.${at}.earlier.${place}`, $event)" />
          </fieldset>
          <div v-if="form.turns.length > 1">
            <button :id="`${ids}-${kind}-${at}-add-earlier`" type="button" :class="formButtonClass" @click="addEarlier(kind, at)">{{ CASES.addEarlier }}</button>
          </div>
        </div>
        <div>
          <button type="button" :aria-label="CASES.removeExample(kind, at + 1)" :class="[formButtonClass, 'h-8']" @click="removeExample(kind, at)">{{ CASES.remove }}</button>
        </div>
      </fieldset>
    </template>
    <div class="flex flex-wrap gap-2 border-t border-line pt-3.5">
      <button :id="`${ids}-add-good`" type="button" :class="formButtonClass" @click="addExample('good')">{{ CASES.addGood }}</button>
      <button :id="`${ids}-add-bad`" type="button" :class="formButtonClass" @click="addExample('bad')">{{ CASES.addBad }}</button>
    </div>
    <p :class="[helpClass]">{{ versionLine(number) }}</p>
  </section>
</template>
