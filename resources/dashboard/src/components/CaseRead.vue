<script setup lang="ts">
import { computed, useId } from 'vue'
import { answersRead, APPROVALS } from '../cases/approvals'
import { saidOf } from '../cases/checks'
import { exampleForm, type OutputForm } from '../cases/examples'
import { CASES } from '../cases/page'
import { resultsRead, SUBFLOWS } from '../cases/subflows'
import { givesNothing, inputOf, NO_TEXT } from '../cases/words'
import type { CaseData, CheckDetail, Field } from '../types'
import FormSection from './FormSection.vue'
import AlsoStored from './fields/AlsoStored.vue'
import ValueView from './ValueView.vue'
import { readWords, type StoredEntry } from './fields/values'
import { isObject, jsonOf, list, shown, without } from '../plain'
import { monoNameClass, wrapClass } from '../style'

/**
 * A case read-only, for one who may read the set but not change it, and for a case of a set that cannot be read here:
 * the same parts the form shows, in the same order, as text.
 */
const props = withDefaults(defineProps<{ read: CaseData; checks?: CheckDetail[] }>(), { checks: () => [] })

const ids = useId()

type Rest = Record<string, unknown>

const turns = computed(() =>
  list(props.read.turns).map((turn) => {
    const rest = isObject(turn) ? without(turn, ['text']) : {}

    // A turn that gives nothing has no value: the sentence stands in its place.
    const nothing = givesNothing(turn)

    // The viewer takes the text as it is stored.
    return { text: nothing ? null : isObject(turn) ? turn.text : turn, empty: nothing ? NO_TEXT : undefined, other: Object.keys(rest).length === 0 ? null : rest }
  }),
)

const approvals = computed(() => answersRead(props.read.approvals))
const subflows = computed(() => resultsRead(props.read.subflows))

/** A stored value as lines: a list of scalars one line each, a yes or no, a text as it is; an empty list and an empty text said so; anything else as stored. */
function linesOf(value: unknown): string[] {
  if (value === null || value === '' || (Array.isArray(value) && value.length === 0)) {
    return [readWords(value)]
  }

  if (Array.isArray(value) && value.every((one) => typeof one !== 'object' || one === null)) {
    return value.map((one) => linesOf(one)[0]!)
  }

  return [typeof value === 'boolean' ? (value ? CASES.yes : CASES.no) : shown(value)]
}

const checks = computed(() =>
  list(props.read.checks).map((check) => {
    const one: Rest = isObject(check) ? check : {}
    const use = typeof one.use === 'string' ? one.use : null
    const fields: Field[] = saidOf(props.checks, use ?? '')?.fields ?? []
    const stored = Object.entries(without(one, ['use']))
    const described = (name: string): boolean => fields.some((field) => field.key === name)

    return {
      use: use ?? jsonOf(check),
      options: stored.filter(([name]) => fields.length === 0 || described(name)).map(([name, value]) => ({ name, label: fields.find((field) => field.key === name)?.label ?? name, lines: linesOf(value) })),
      also: (fields.length === 0 ? [] : stored.filter(([name]) => !described(name))).map(([name, value]): StoredEntry => ({ path: [name], value })),
    }
  }),
)

interface OutputRead {
  /** As stored, for the viewer. */
  text: unknown
  notes: string[]
  way: string[]
  holds: { name: string; value: string }[]
  also: StoredEntry[]
}

const stepLine = (node: string, port: string): string => (port === '' ? node : `${node}, by ${port}`)

/** A stored step as a line: a node's name, or a node and its port; null for one that holds anything more. */
function lineOf(step: unknown): string | null {
  if (typeof step === 'string') {
    return step
  }

  const { node, port = '', ...more } = isObject(step) ? step : {}

  return typeof node === 'string' && typeof port === 'string' && Object.keys(more).length === 0 ? stepLine(node, port) : null
}

/** A stored way as step lines; null for a thing the lines cannot say whole. */
function wayOf(stored: unknown): string[] | null {
  const lines = list(stored).map(lineOf)

  return Array.isArray(stored) && lines.every((line): line is string => line !== null) ? lines : null
}

function outputRead(output: OutputForm, text: unknown): OutputRead {
  const way = 'stored' in output.route ? wayOf(output.route.stored) : output.route.map((step) => stepLine(step.node, step.port))
  const lost: StoredEntry[] = 'stored' in output.route && way === null ? [{ path: ['route'], value: output.route.stored }] : []

  return {
    text,
    notes: [...(output.fixed ? [CASES.fixed] : []), ...(output.ended_at !== '' ? [`${CASES.ended} ${output.ended_at}`] : [])],
    way: way ?? [],
    holds: output.holds.map(({ name, value }) => ({ name, value })),
    also: [...Object.entries(output.also).map(([name, value]): StoredEntry => ({ path: [name], value })), ...lost],
  }
}

const examples = computed(() =>
  (['good', 'bad'] as const).flatMap((kind) =>
    list(props.read[kind]).map((stored, at) => {
      const form = exampleForm(stored)
      const own = outputRead(form, form.shape === 'string' ? form.stored : form.read.text)
      const lost: StoredEntry[] = Array.isArray(form.earlier) ? [] : [{ path: ['earlier'], value: form.earlier.stored }]

      return { kind, at, ...own, also: [...own.also, ...lost], earlier: Array.isArray(form.earlier) ? form.earlier.map((output) => outputRead(output, output.read?.text)) : [] }
    }),
  ),
)

const itemClass = `flex ${wrapClass} flex-col gap-1 border-t border-line pt-3`
</script>

<template>
  <FormSection :id="`${ids}-case`" :heading="CASES.theCase">
    <dl class="m-0 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1.5">
      <dt class="text-muted">{{ CASES.id }}</dt>
      <dd class="m-0 font-mono text-[13px] [overflow-wrap:anywhere]">{{ read.id }}</dd>
      <dt class="text-muted">{{ CASES.groupLabel }}</dt>
      <dd class="m-0 [overflow-wrap:anywhere]">{{ read.group }}</dd>
    </dl>
  </FormSection>

  <FormSection :id="`${ids}-turns`" :heading="CASES.said">
    <p v-if="turns.length === 0" class="m-0 text-muted">{{ CASES.noTurn }}</p>
    <div v-for="(turn, at) in turns" :key="at" :class="itemClass">
      <ValueView :value="turn.text" :label="CASES.turn(at + 1)" :empty="turn.empty">
        <template #name="{ label }"><span class="font-semibold">{{ label }}</span></template>
      </ValueView>
      <ValueView v-if="turn.other !== null" :value="turn.other" :label="inputOf(CASES.turn(at + 1))" />
    </div>
  </FormSection>

  <FormSection v-if="approvals.length > 0" :id="`${ids}-approvals`" :heading="APPROVALS.heading">
    <div v-for="one in approvals" :key="one.node" :class="itemClass">
      <h3 v-if="one.node !== ''" class="m-0 font-mono text-sm font-medium leading-5">{{ one.node }}</h3>
      <div v-for="(answer, at) in one.answers" :key="at" class="flex min-w-0 flex-col gap-1">
        <span class="font-semibold">{{ answer.legend }}</span>
        <p v-if="answer.note !== ''" class="m-0 whitespace-pre-wrap">{{ answer.note }}</p>
      </div>
      <p v-if="one.other !== ''" class="m-0 font-mono text-[13px] text-muted">{{ one.other }}</p>
    </div>
  </FormSection>

  <FormSection v-if="subflows.length > 0" :id="`${ids}-subflows`" :heading="SUBFLOWS.heading">
    <p v-for="one in subflows" :key="one.node" class="m-0" :class="wrapClass">
      <template v-if="one.node !== ''"><code :class="monoNameClass">{{ one.node }}</code>: </template>
      <span v-if="one.other !== ''" class="font-mono text-[13px] text-muted">{{ one.other }}</span>
      <template v-else>{{ one.results.join(', ') }}</template>
    </p>
  </FormSection>

  <FormSection :id="`${ids}-checks`" :heading="CASES.checks">
    <p v-if="checks.length === 0" class="m-0 text-muted">{{ CASES.noCheck }}</p>
    <div v-for="(check, at) in checks" :key="at" :class="itemClass">
      <span class="font-semibold">{{ CASES.check(at + 1) }}: <code :class="monoNameClass">{{ check.use }}</code></span>
      <p v-if="check.options.length === 0 && check.also.length === 0" class="m-0 text-muted">{{ CASES.noOptions }}</p>
      <dl v-if="check.options.length > 0" class="m-0 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1">
        <template v-for="option in check.options" :key="option.name">
          <dt class="text-muted">{{ option.label }}</dt>
          <dd class="m-0 flex flex-col [overflow-wrap:anywhere]"><span v-for="(line, row) in option.lines" :key="row">{{ line }}</span></dd>
        </template>
      </dl>
      <AlsoStored v-if="check.also.length > 0" :id="`${ids}-check-${at}-also`" :label="CASES.alsoInCheck" :help="null" :entries="check.also" read-only />
    </div>
  </FormSection>

  <FormSection :id="`${ids}-examples`" :heading="CASES.examples" :lead="CASES.examplesHelp">
    <div v-for="one in examples" :key="`${one.kind}-${one.at}`" :class="itemClass">
      <template v-for="(part, place) in [one, ...one.earlier]" :key="place">
        <!-- Each example has its earlier answers, so the name read of one says whose it is. -->
        <ValueView :value="part.text" :label="place === 0 ? CASES.example(one.kind, one.at + 1) : `${CASES.earlierN(place)}, ${CASES.example(one.kind, one.at + 1)}`" :class="place > 0 ? 'mt-1' : ''">
          <template #name="{ label }"><span class="font-semibold">{{ place === 0 ? label : CASES.earlierN(place) }}</span></template>
        </ValueView>
        <p v-for="(note, at) in part.notes" :key="at" class="m-0 text-muted">{{ note }}</p>
        <div v-if="part.way.length > 0" class="flex min-w-0 flex-col gap-0.5">
          <span class="font-medium">{{ CASES.way }}</span>
          <ol class="m-0 list-decimal pl-5"><li v-for="(step, at) in part.way" :key="at" class="font-mono text-[13px]">{{ step }}</li></ol>
        </div>
        <div v-if="part.holds.length > 0" class="flex min-w-0 flex-col gap-0.5">
          <span class="font-medium">{{ CASES.holds }}</span>
          <dl class="m-0 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1">
            <template v-for="(held, at) in part.holds" :key="at">
              <dt class="font-mono text-[13px] text-muted">{{ held.name }}</dt>
              <dd class="m-0 whitespace-pre-wrap">{{ held.value }}</dd>
            </template>
          </dl>
        </div>
        <AlsoStored v-if="part.also.length > 0" :id="`${ids}-${one.kind}-${one.at}-${place}-also`" :label="CASES.alsoExample" :help="null" :entries="part.also" read-only />
        <span v-if="place === 0 && one.earlier.length > 0" class="mt-1 font-medium">{{ CASES.earlier }}</span>
      </template>
    </div>
  </FormSection>
</template>
