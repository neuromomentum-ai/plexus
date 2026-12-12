<script setup lang="ts">
import { computed, useId } from 'vue'
import { answersRead, APPROVALS } from '../cases/approvals'
import { CASES } from '../cases/page'
import type { CaseData } from '../types'

/**
 * A case read-only, for one who may read the set but not change it, and for a case of a set that no longer reads here:
 * its id and group, its turns, what the person answers when it says so, its checks with their options, and its good and
 * bad examples with what else their output holds. The same parts the form shows, in the same order, as text.
 */
const props = defineProps<{ read: CaseData }>()

const ids = useId()

type Rest = Record<string, unknown>
const isObject = (value: unknown): value is Rest => typeof value === 'object' && value !== null && !Array.isArray(value)
const list = (value: unknown): unknown[] => (Array.isArray(value) ? value : [])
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

const checks = computed(() =>
  list(props.read.checks).map((check) => {
    const one: Rest = isObject(check) ? check : {}

    return { use: typeof one.use === 'string' ? one.use : json(check), options: Object.entries(without(one, ['use'])).map(([name, value]) => ({ name, value: shown(value) })) }
  }),
)

function example(output: unknown): { text: string; notes: string[] } {
  if (!isObject(output)) {
    return { text: shown(output), notes: [] }
  }

  const rest = without(output, ['text', 'fixed', 'ended_at'])
  const notes = [
    ...(output.fixed === true ? [CASES.fixed] : []),
    ...(output.ended_at !== undefined && output.ended_at !== null ? [`${CASES.ended} ${shown(output.ended_at)}`] : []),
    ...(Object.keys(rest).length > 0 ? [json(rest)] : []),
  ]

  return { text: shown(output.text ?? ''), notes }
}

const examples = computed(() => (['good', 'bad'] as const).flatMap((kind) => list(props.read[kind]).map((output, at) => ({ kind, at, ...example(output) }))))

const sectionClass = 'flex min-w-0 flex-col gap-3 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4'
const headingClass = 'm-0 text-base font-semibold leading-6'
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
      <p v-if="check.options.length === 0" class="m-0 text-muted">{{ CASES.noOptions }}</p>
      <dl v-else class="m-0 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1">
        <template v-for="option in check.options" :key="option.name">
          <dt class="font-mono text-[13px] text-muted">{{ option.name }}</dt>
          <dd class="m-0 font-mono text-[13px] [overflow-wrap:anywhere]">{{ option.value }}</dd>
        </template>
      </dl>
    </div>
  </section>

  <section :aria-labelledby="`${ids}-examples`" :class="sectionClass">
    <div class="flex flex-col gap-1">
      <h2 :id="`${ids}-examples`" :class="headingClass">{{ CASES.examples }}</h2>
      <p class="m-0 max-w-[80ch] text-muted">{{ CASES.examplesHelp }}</p>
    </div>
    <div v-for="one in examples" :key="`${one.kind}-${one.at}`" :class="itemClass">
      <span class="font-semibold">{{ CASES.example(one.kind, one.at + 1) }}</span>
      <p class="m-0 whitespace-pre-wrap">{{ one.text }}</p>
      <p v-for="(note, at) in one.notes" :key="at" class="m-0 text-muted">{{ note }}</p>
    </div>
  </section>
</template>
