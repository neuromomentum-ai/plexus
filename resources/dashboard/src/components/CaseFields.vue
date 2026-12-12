<script setup lang="ts">
import { nextTick, reactive, ref, toRaw, useId } from 'vue'
import { newCheck, newExample, newTurn, setCheck, turnAsJson, turnAsText, type CaseForm, type CheckForm, type ExampleForm } from '../cases/form'
import type { TryOutcome } from '../cases/outcome'
import { CASES, optionHelp } from '../cases/page'
import CaseApprovals from './CaseApprovals.vue'
import FieldFaults from './FieldFaults.vue'
import { borderOf } from './fields/style'

/**
 * The fields of a case, as G2 draws them: its id and group, its turns, what the person answers when the flow's version
 * asks one, its checks with the options each asks for, and its good and bad examples, each marked by the last try. The
 * form is the page's, changed in place; the page says what the server answered by field (`faults`, by the form's own
 * paths) and the field's id (`idOf`), so its summary leads here.
 * A field typed in again, or a row added, is told to the page (`typed`), and a row removed or a check chosen anew
 * (`moved`), whose places then move.
 */
const props = defineProps<{
  form: CaseForm
  registry: { name: string; requires: string[] }[]
  groups: { name: string; kind: string }[]
  faults: Record<string, string[]>
  tried: TryOutcome | null
  idOf: (path: string) => string
  /** The heading of the first part: "The case" on its own page, "Its first case" beside a set made with it. */
  heading?: string
}>()

const emit = defineEmits<{ typed: [path: string]; moved: [prefix: string] }>()

const ids = useId()

const errorsOf = (path: string): string[] => props.faults[path] ?? []
const invalid = (path: string) => (errorsOf(path).length > 0 ? 'true' : undefined)
const errorId = (path: string) => `${props.idOf(path)}-error`
const described = (path: string, ...others: (string | null | undefined)[]) =>
  [...others, errorsOf(path).length > 0 ? errorId(path) : null].filter((part): part is string => typeof part === 'string' && part !== '').join(' ') || undefined

const requiresOf = (use: string): string[] => props.registry.find((check) => check.name === use)?.requires ?? []
const registered = (use: string): boolean => props.registry.some((check) => check.name === use)

// "Its other options" and "More of the output" stand open when they hold something as read, or once opened or typed in;
// "More of the output as JSON" closes it again, what it holds kept.
const opened = reactive(new WeakSet<object>())
const closed = reactive(new WeakSet<object>())
const isOpen = (row: CheckForm | ExampleForm, text: string) => !closed.has(toRaw(row)) && (text !== '' || opened.has(toRaw(row)))
const open = (row: CheckForm | ExampleForm) => {
  closed.delete(toRaw(row))
  opened.add(toRaw(row))
}

function toggle(row: ExampleForm, text: string): void {
  if (isOpen(row, text)) {
    opened.delete(toRaw(row))
    closed.add(toRaw(row))
  } else {
    open(row)
  }
}

function choose(at: number, use: string): void {
  props.form.checks[at] = setCheck(props.form.checks[at]!, use, requiresOf(use))
  emit('moved', `checks.${at}`)
}

async function focusAfter(path: string): Promise<void> {
  await nextTick()
  document.getElementById(props.idOf(path))?.focus()
}

function addTurn(): void {
  props.form.turns.push(newTurn())
  emit('typed', `turns.${props.form.turns.length - 1}`)
  void focusAfter(`turns.${props.form.turns.length - 1}`)
}

function removeTurn(at: number): void {
  props.form.turns.splice(at, 1)
  emit('moved', 'turns')
  void focusAfter('turns.0')
}

function switchTurn(at: number): void {
  const turn = props.form.turns[at]!
  props.form.turns[at] = turn.asJson ? turnAsText(turn) : turnAsJson(turn)
  emit('typed', `turns.${at}`)
  void focusAfter(`turns.${at}`)
}

const addCheckButton = ref<HTMLButtonElement | null>(null)

function addCheck(): void {
  props.form.checks.push(newCheck())
  emit('typed', `checks.${props.form.checks.length - 1}.use`)
  void focusAfter(`checks.${props.form.checks.length - 1}.use`)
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
  void focusAfter(`${kind}.${props.form[kind].length - 1}`)
}

async function removeExample(kind: 'good' | 'bad', at: number): Promise<void> {
  props.form[kind].splice(at, 1)
  emit('moved', kind)
  await nextTick()
  document.getElementById(`${ids}-add-${kind}`)?.focus()
}

const triedOf = (kind: 'good' | 'bad', at: number) => props.tried?.examples[`${kind}.${at}`] ?? null

const labelClass = 'font-semibold'
const optionLabelClass = 'font-mono text-[13px] font-medium'
const helpClass = 'm-0 min-w-0 text-muted [overflow-wrap:anywhere]'
const inputClass = 'box-border h-9 w-full min-w-0 rounded-lg border border-solid bg-surface px-2.5 text-ink'
const areaClass = 'box-border block w-full min-w-0 resize-y rounded-lg border border-solid bg-surface px-2.5 py-2 text-ink'
const sectionClass = 'flex min-w-0 flex-col gap-3 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4'
const headingClass = 'm-0 text-base font-semibold leading-6'
const buttonClass = 'h-9 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink'
const linkButtonClass = 'cursor-pointer border-0 bg-transparent p-0 text-ink underline'
const rowClass = 'm-0 flex min-w-0 flex-col gap-2 border-0 border-t border-solid border-line p-0 pt-3.5'
const legendClass = 'float-left mb-1 w-full p-0 font-semibold'
const markClass = (does: boolean) => `ml-2 rounded-full border border-solid px-2 text-[13px] font-normal ${does ? 'border-pass text-pass-ink' : 'border-fail text-fail'}`
</script>

<template>
  <section :aria-labelledby="`${ids}-case`" :class="sectionClass">
    <h2 :id="`${ids}-case`" :class="headingClass">{{ heading ?? CASES.theCase }}</h2>
    <div class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,260px),1fr))] items-start gap-x-3 gap-y-2.5">
      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('id')" :class="labelClass">{{ CASES.id }}</label>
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
        <label :for="idOf('group')" :class="labelClass">{{ CASES.groupLabel }}</label>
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
    </div>
    <div v-for="(turn, at) in form.turns" :key="at" class="flex min-w-0 flex-col gap-1">
      <label :for="idOf(`turns.${at}`)" :class="labelClass">{{ CASES.turn(at + 1) }}</label>
      <textarea
        v-if="turn.asJson"
        :id="idOf(`turns.${at}`)"
        v-model="turn.json"
        rows="3"
        spellcheck="false"
        :aria-invalid="invalid(`turns.${at}`)"
        :aria-describedby="described(`turns.${at}`, `${ids}-turn-${at}-help`)"
        :class="[areaClass, borderOf(errorsOf(`turns.${at}`).length > 0), 'font-mono text-[13px]']"
        @input="emit('typed', `turns.${at}`)"
      ></textarea>
      <textarea
        v-else
        :id="idOf(`turns.${at}`)"
        v-model="turn.text"
        rows="2"
        :aria-invalid="invalid(`turns.${at}`)"
        :aria-describedby="described(`turns.${at}`, `${ids}-turn-${at}-help`)"
        :class="[areaClass, borderOf(errorsOf(`turns.${at}`).length > 0)]"
        @input="emit('typed', `turns.${at}`)"
      ></textarea>
      <div class="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-1">
        <p :id="`${ids}-turn-${at}-help`" :class="helpClass">{{ turn.asJson ? CASES.turnJsonHelp : CASES.turnHelp }}</p>
        <button type="button" :class="linkButtonClass" @click="switchTurn(at)">{{ turn.asJson ? CASES.asText : CASES.asJson }}</button>
        <button v-if="form.turns.length > 1" type="button" :aria-label="CASES.removeTurn(at + 1)" :class="linkButtonClass" @click="removeTurn(at)">{{ CASES.remove }}</button>
      </div>
      <FieldFaults :id="errorId(`turns.${at}`)" :lines="errorsOf(`turns.${at}`)" />
    </div>
    <div>
      <button type="button" :class="buttonClass" @click="addTurn">{{ CASES.addTurn }}</button>
    </div>
  </section>

  <CaseApprovals v-if="form.approvals.nodes.length > 0" :form="form.approvals" :faults="faults" :id-of="idOf" @typed="(path) => emit('typed', path)" @moved="(prefix) => emit('moved', prefix)" />

  <section :aria-labelledby="`${ids}-checks`" :class="sectionClass">
    <div class="flex flex-col gap-1">
      <h2 :id="`${ids}-checks`" :class="headingClass">{{ CASES.checks }}</h2>
      <p class="m-0 max-w-[80ch] text-muted">{{ CASES.checksHelp }}</p>
    </div>
    <fieldset v-for="(check, at) in form.checks" :key="at" :class="rowClass">
      <legend :class="legendClass">{{ CASES.check(at + 1) }}</legend>
      <div class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,220px),1fr))] items-start gap-x-3 gap-y-2.5">
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="idOf(`checks.${at}.use`)" :class="labelClass">{{ CASES.checkLabel }}</label>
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
        <div v-for="name in Object.keys(check.fields)" :key="name" class="flex min-w-0 flex-col gap-1">
          <label :for="idOf(`checks.${at}.${name}`)" :class="optionLabelClass">{{ name }}</label>
          <textarea
            :id="idOf(`checks.${at}.${name}`)"
            v-model="check.fields[name]"
            rows="2"
            spellcheck="false"
            :aria-invalid="invalid(`checks.${at}.${name}`)"
            :aria-describedby="described(`checks.${at}.${name}`, `${ids}-check-${at}-${name}-help`)"
            :class="[areaClass, borderOf(errorsOf(`checks.${at}.${name}`).length > 0), 'font-mono text-[13px]']"
            @input="emit('typed', `checks.${at}.${name}`)"
          ></textarea>
          <p :id="`${ids}-check-${at}-${name}-help`" :class="helpClass">{{ optionHelp(name) }}</p>
          <FieldFaults :id="errorId(`checks.${at}.${name}`)" :lines="errorsOf(`checks.${at}.${name}`)" />
        </div>
        <p v-if="check.use !== '' && Object.keys(check.fields).length === 0 && !isOpen(check, check.others)" class="m-0 self-center text-muted">{{ CASES.noOptions }}</p>
      </div>
      <div v-if="isOpen(check, check.others) || errorsOf(`checks.${at}.others`).length > 0" class="flex min-w-0 flex-col gap-1">
        <label :for="idOf(`checks.${at}.others`)" :class="labelClass">{{ CASES.others }}</label>
        <textarea
          :id="idOf(`checks.${at}.others`)"
          v-model="check.others"
          rows="2"
          spellcheck="false"
          :aria-invalid="invalid(`checks.${at}.others`)"
          :aria-describedby="described(`checks.${at}.others`, `${ids}-check-${at}-others-help`)"
          :class="[areaClass, borderOf(errorsOf(`checks.${at}.others`).length > 0), 'font-mono text-[13px]']"
          @input="open(check); emit('typed', `checks.${at}.others`)"
        ></textarea>
        <p :id="`${ids}-check-${at}-others-help`" :class="helpClass">{{ CASES.othersHelp }}</p>
        <FieldFaults :id="errorId(`checks.${at}.others`)" :lines="errorsOf(`checks.${at}.others`)" />
      </div>
      <div>
        <button type="button" :aria-label="CASES.removeCheck(at + 1, check.use)" :class="buttonClass" @click="removeCheck(at)">{{ CASES.remove }}</button>
      </div>
    </fieldset>
    <div :class="form.checks.length > 0 ? 'border-t border-line pt-3.5' : ''">
      <button ref="addCheckButton" type="button" :class="buttonClass" @click="addCheck">{{ CASES.addCheck }}</button>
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
        <label :for="idOf(`${kind}.${at}`)" :class="labelClass">{{ CASES.text }}</label>
        <textarea
          :id="idOf(`${kind}.${at}`)"
          v-model="example.text"
          rows="2"
          :aria-invalid="invalid(`${kind}.${at}`)"
          :aria-describedby="described(`${kind}.${at}`, triedOf(kind, at)?.why ? `${ids}-${kind}-${at}-why` : null)"
          :class="[areaClass, borderOf(errorsOf(`${kind}.${at}`).length > 0)]"
          @input="emit('typed', `${kind}.${at}`)"
        ></textarea>
        <p v-if="triedOf(kind, at)?.why" :id="`${ids}-${kind}-${at}-why`" :class="[helpClass, triedOf(kind, at)!.does ? '' : 'text-fail-ink']">{{ triedOf(kind, at)!.why }}</p>
        <FieldFaults :id="errorId(`${kind}.${at}`)" :lines="errorsOf(`${kind}.${at}`)" />
        <div class="flex min-w-0 flex-wrap items-center gap-x-5 gap-y-2">
          <label class="flex min-h-7 cursor-pointer items-center gap-2">
            <input
              :id="idOf(`${kind}.${at}.fixed`)"
              v-model="example.fixed"
              type="checkbox"
              :aria-invalid="invalid(`${kind}.${at}.fixed`)"
              :aria-describedby="described(`${kind}.${at}.fixed`)"
              class="m-0 size-4 flex-none cursor-pointer accent-ink"
              @change="emit('typed', `${kind}.${at}.fixed`)"
            />
            <span>{{ CASES.fixed }}</span>
          </label>
          <div class="flex min-w-0 items-center gap-2">
            <label :for="idOf(`${kind}.${at}.ended_at`)" class="flex-none">{{ CASES.ended }}</label>
            <input
              :id="idOf(`${kind}.${at}.ended_at`)"
              v-model="example.ended_at"
              type="text"
              autocomplete="off"
              spellcheck="false"
              :aria-invalid="invalid(`${kind}.${at}.ended_at`)"
              :aria-describedby="described(`${kind}.${at}.ended_at`)"
              :class="[inputClass, borderOf(errorsOf(`${kind}.${at}.ended_at`).length > 0), 'w-40 font-mono text-[13px]']"
              @input="emit('typed', `${kind}.${at}.ended_at`)"
            />
          </div>
          <button
            type="button"
            :aria-expanded="isOpen(example, example.more) || errorsOf(`${kind}.${at}.more`).length > 0 ? 'true' : 'false'"
            :aria-controls="`${ids}-${kind}-${at}-more`"
            :class="linkButtonClass"
            @click="toggle(example, example.more)"
          >
            {{ CASES.more }}
          </button>
          <button type="button" :aria-label="CASES.removeExample(kind, at + 1)" :class="[buttonClass, 'h-8']" @click="removeExample(kind, at)">{{ CASES.remove }}</button>
        </div>
        <FieldFaults :id="errorId(`${kind}.${at}.fixed`)" :lines="errorsOf(`${kind}.${at}.fixed`)" />
        <FieldFaults :id="errorId(`${kind}.${at}.ended_at`)" :lines="errorsOf(`${kind}.${at}.ended_at`)" />
        <div v-show="isOpen(example, example.more) || errorsOf(`${kind}.${at}.more`).length > 0" :id="`${ids}-${kind}-${at}-more`" class="flex min-w-0 flex-col gap-1">
          <label :for="idOf(`${kind}.${at}.more`)" :class="labelClass">{{ CASES.moreLabel }}</label>
          <textarea
            :id="idOf(`${kind}.${at}.more`)"
            v-model="example.more"
            rows="2"
            spellcheck="false"
            :aria-invalid="invalid(`${kind}.${at}.more`)"
            :aria-describedby="described(`${kind}.${at}.more`, `${ids}-${kind}-${at}-more-help`)"
            :class="[areaClass, borderOf(errorsOf(`${kind}.${at}.more`).length > 0), 'font-mono text-[13px]']"
            @input="open(example); emit('typed', `${kind}.${at}.more`)"
          ></textarea>
          <p :id="`${ids}-${kind}-${at}-more-help`" :class="helpClass">{{ CASES.moreHelp }}</p>
          <FieldFaults :id="errorId(`${kind}.${at}.more`)" :lines="errorsOf(`${kind}.${at}.more`)" />
        </div>
      </fieldset>
    </template>
    <div class="flex flex-wrap gap-2 border-t border-line pt-3.5">
      <button :id="`${ids}-add-good`" type="button" :class="buttonClass" @click="addExample('good')">{{ CASES.addGood }}</button>
      <button :id="`${ids}-add-bad`" type="button" :class="buttonClass" @click="addExample('bad')">{{ CASES.addBad }}</button>
    </div>
  </section>
</template>
