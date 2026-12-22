<script setup lang="ts">
import { computed, useId } from 'vue'
import { answersRead, APPROVALS } from '../cases/approvals'
import { saidOf } from '../cases/checks'
import { exampleForm, type OutputForm } from '../cases/examples'
import { CASES } from '../cases/page'
import type { CaseData, CheckDetail, Field } from '../types'
import AlsoStored from './fields/AlsoStored.vue'
import type { StoredEntry } from './fields/values'
import { isObject, list } from '../plain'
import { headingClass, sectionClass } from '../style'

/**
 * A case read-only, for one who may read the set but not change it, and for a case of a set that cannot be read here:
 * the same parts the form shows, in the same order, as text.
 */
const props = withDefaults(defineProps<{ read: CaseData; checks?: CheckDetail[] }>(), { checks: () => [] })

const ids = useId()

type Rest = Record<string, unknown>
const json = (value: unknown): string => JSON.stringify(value) ?? ''
const shown = (value: unknown): string => (typeof value === 'string' ? value : json(value))
const without = (object: Rest, keys: string[]): Rest => Object.fromEntries(Object.entries(object).filter(([key]) => !keys.includes(key)))

const turns = computed(() =>
  list(props.read.turns).map((turn) => {
    if (!isObject(turn)) {
      return { text: shown(turn), more: '' }
    }

    const rest = without(turn, ['text'])

    return { text: shown(turn.text ?? ''), more: Object.keys(rest).length === 0 ? '' : json(rest) }
  }),
)

const approvals = computed(() => answersRead(props.read.approvals))

/** A stored value as lines: a list of scalars one line each, a yes or no, a text as it is; anything else as stored. */
function linesOf(value: unknown): string[] {
  if (Array.isArray(value) && value.every((one) => typeof one !== 'object' || one === null)) {
    return value.map((one) => linesOf(one)[0] ?? '')
  }

  return [typeof value === 'boolean' ? (value ? CASES.yes : CASES.no) : value === null || value === undefined ? '' : shown(value)]
}

const checks = computed(() =>
  list(props.read.checks).map((check) => {
    const one: Rest = isObject(check) ? check : {}
    const use = typeof one.use === 'string' ? one.use : ''
    const fields: Field[] = saidOf(props.checks, use)?.fields ?? []
    const stored = Object.entries(without(one, ['use']))
    const described = (name: string): boolean => fields.some((field) => field.key === name)

    return {
      use: typeof one.use === 'string' ? one.use : json(check),
      options: stored.filter(([name]) => fields.length === 0 || described(name)).map(([name, value]) => ({ name, label: fields.find((field) => field.key === name)?.label ?? name, lines: linesOf(value) })),
      also: (fields.length === 0 ? [] : stored.filter(([name]) => !described(name))).map(([name, value]): StoredEntry => ({ path: [name], value })),
    }
  }),
)

interface OutputRead {
  text: string
  notes: string[]
  way: string[]
  holds: { name: string; value: string }[]
  also: StoredEntry[]
}

const stepLine = (node: string, port: string): string => (port === '' ? node : `${node}, by ${port}`)

/** A stored way as step lines: steps, or a list of texts as the names; null for any other thing. */
function wayOf(stored: unknown): string[] | null {
  const lines = Array.isArray(stored) ? stored.map((step) => (typeof step === 'string' ? step : isObject(step) && typeof step.node === 'string' ? stepLine(step.node, typeof step.port === 'string' ? step.port : '') : null)) : []

  return Array.isArray(stored) && lines.every((line): line is string => line !== null) ? lines : null
}

function outputRead(output: OutputForm): OutputRead {
  const way = 'stored' in output.route ? wayOf(output.route.stored) : output.route.map((step) => stepLine(step.node, step.port))
  const lost: StoredEntry[] = 'stored' in output.route && way === null ? [{ path: ['route'], value: output.route.stored }] : []

  return {
    text: output.text,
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
      const own = outputRead(form)
      const lost: StoredEntry[] = Array.isArray(form.earlier) ? [] : [{ path: ['earlier'], value: form.earlier.stored }]

      return { kind, at, ...own, also: [...own.also, ...lost], earlier: Array.isArray(form.earlier) ? form.earlier.map(outputRead) : [] }
    }),
  ),
)

const itemClass = 'flex min-w-0 flex-col gap-1 border-t border-line pt-3 [overflow-wrap:anywhere]'
</script>

<template>
  <section :aria-labelledby="`${ids}-case`" :class="sectionClass">
    <h2 :id="`${ids}-case`" :class="headingClass">{{ CASES.theCase }}</h2>
    <dl class="m-0 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1.5">
      <dt class="text-muted">{{ CASES.id }}</dt>
      <dd class="m-0 font-mono text-[13px] [overflow-wrap:anywhere]">{{ read.id }}</dd>
      <dt class="text-muted">{{ CASES.groupLabel }}</dt>
      <dd class="m-0 [overflow-wrap:anywhere]">{{ read.group }}</dd>
    </dl>
  </section>

  <section :aria-labelledby="`${ids}-turns`" :class="sectionClass">
    <h2 :id="`${ids}-turns`" :class="headingClass">{{ CASES.said }}</h2>
    <p v-if="turns.length === 0" class="m-0 text-muted">{{ CASES.noTurn }}</p>
    <div v-for="(turn, at) in turns" :key="at" :class="itemClass">
      <span class="font-semibold">{{ CASES.turn(at + 1) }}</span>
      <p class="m-0 whitespace-pre-wrap">{{ turn.text }}</p>
      <p v-if="turn.more !== ''" class="m-0 font-mono text-[13px] text-muted">{{ turn.more }}</p>
    </div>
  </section>

  <section v-if="approvals.length > 0" :aria-labelledby="`${ids}-approvals`" :class="sectionClass">
    <h2 :id="`${ids}-approvals`" :class="headingClass">{{ APPROVALS.heading }}</h2>
    <div v-for="one in approvals" :key="one.node" :class="itemClass">
      <h3 v-if="one.node !== ''" class="m-0 font-mono text-sm font-medium leading-5">{{ one.node }}</h3>
      <div v-for="(answer, at) in one.answers" :key="at" class="flex min-w-0 flex-col gap-1">
        <span class="font-semibold">{{ answer.legend }}</span>
        <p v-if="answer.note !== ''" class="m-0 whitespace-pre-wrap">{{ answer.note }}</p>
      </div>
      <p v-if="one.other !== ''" class="m-0 font-mono text-[13px] text-muted">{{ one.other }}</p>
    </div>
  </section>

  <section :aria-labelledby="`${ids}-checks`" :class="sectionClass">
    <h2 :id="`${ids}-checks`" :class="headingClass">{{ CASES.checks }}</h2>
    <p v-if="checks.length === 0" class="m-0 text-muted">{{ CASES.noCheck }}</p>
    <div v-for="(check, at) in checks" :key="at" :class="itemClass">
      <span class="font-semibold">{{ CASES.check(at + 1) }}: <code class="font-mono text-[13px] font-medium">{{ check.use }}</code></span>
      <p v-if="check.options.length === 0 && check.also.length === 0" class="m-0 text-muted">{{ CASES.noOptions }}</p>
      <dl v-if="check.options.length > 0" class="m-0 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1">
        <template v-for="option in check.options" :key="option.name">
          <dt class="text-muted">{{ option.label }}</dt>
          <dd class="m-0 flex flex-col [overflow-wrap:anywhere]"><span v-for="(line, row) in option.lines" :key="row">{{ line }}</span></dd>
        </template>
      </dl>
      <AlsoStored v-if="check.also.length > 0" :id="`${ids}-check-${at}-also`" :label="CASES.alsoInCheck" :help="null" :entries="check.also" read-only />
    </div>
  </section>

  <section :aria-labelledby="`${ids}-examples`" :class="sectionClass">
    <div class="flex flex-col gap-1">
      <h2 :id="`${ids}-examples`" :class="headingClass">{{ CASES.examples }}</h2>
      <p class="m-0 max-w-[80ch] text-muted">{{ CASES.examplesHelp }}</p>
    </div>
    <div v-for="one in examples" :key="`${one.kind}-${one.at}`" :class="itemClass">
      <span class="font-semibold">{{ CASES.example(one.kind, one.at + 1) }}</span>
      <template v-for="(part, place) in [one, ...one.earlier]" :key="place">
        <span v-if="place > 0" class="mt-1 font-semibold">{{ CASES.earlierN(place) }}</span>
        <p class="m-0 whitespace-pre-wrap">{{ part.text }}</p>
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
  </section>
</template>
