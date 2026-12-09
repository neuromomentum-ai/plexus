<script setup lang="ts">
import { computed, useId } from 'vue'
import { REASONS } from '../fences/form'
import { barLabel, FENCES, restingWords, spentOf, whenWho } from '../fences/page'
import { fenceSentences, limitTag, recentLine, tagShown } from '../fences/words'
import type { FlowFences } from '../types'

/**
 * "Its fences" on a flow's page, as F1 draws it and F4 at a phone's width: the limits, the budget with the day's and the
 * month's spend, the breaker and the time, the refused words and the flow's last changes of its settings, for every
 * reader. One whom `fencePlexus` allows is given the way into the form; anyone else is told where they are changed.
 */
const props = defineProps<{ fences: FlowFences; can: boolean; slug: string }>()

const headingId = useId()
const limitsId = useId()
const lastId = useId()

type Rest = Record<string, unknown>
const isObject = (value: unknown): value is Rest => typeof value === 'object' && value !== null && !Array.isArray(value)
const text = (value: unknown): string => (typeof value === 'string' || typeof value === 'number' ? String(value) : '')
/** A value the words cannot say (a fence of another shape than the form writes), as its JSON. */
const asStored = (value: unknown): string => JSON.stringify(value) ?? ''

const settings = computed(() => props.fences.settings)
const said = computed(() => fenceSentences(settings.value))
const lead = computed(() => (props.can ? FENCES.lead : `${FENCES.lead} ${FENCES.console}`))
const budget = computed(() => (isObject(settings.value.budget) ? settings.value.budget : null))
const currency = computed(() => text(budget.value?.currency))
const breaker = computed(() => settings.value.breaker !== undefined)
const resting = computed(() => restingWords(props.fences.resting_until))
const words = computed(() => (isObject(settings.value.refused) ? settings.value.refused : {}))
const anyWords = computed(() => REASONS.some((reason) => text(words.value[reason]) !== ''))

const limits = computed(() =>
  (Array.isArray(settings.value.limits) ? settings.value.limits : []).map((limit, at) => {
    const one: Rest = isObject(limit) ? limit : {}

    // A tag stored empty is a tag: such a limit counts only the runs tagged so, never every run.
    return { name: text(one.name) || asStored(limit), by: text(one.by), tag: limitTag(limit), most: said.value.limits[at] ?? '' }
  }),
)

const bars = computed(() => {
  const spend = props.fences.spend

  if (spend === null || budget.value === null) {
    return []
  }

  const day = spend.partial?.day === true
  const month = spend.partial?.month === true
  const today = spentOf(spend.day, budget.value.day, currency.value, day)
  const thisMonth = spentOf(spend.month, budget.value.month, currency.value, month)

  return [
    { label: FENCES.today, ...today, name: barLabel(today.share, "day's", day) },
    { label: FENCES.thisMonth, ...thisMonth, name: barLabel(thisMonth.share, "month's", month) },
  ]
})

const headingClass = 'm-0 text-sm font-semibold leading-[22px]'
</script>

<template>
  <section :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-4 rounded-xl border border-line bg-surface px-[18px] py-4">
    <div class="flex flex-wrap items-center gap-3">
      <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1">
        <h2 :id="headingId" class="m-0 text-base font-semibold leading-6">{{ FENCES.heading }}</h2>
        <p class="m-0 max-w-[80ch] text-muted">{{ lead }}</p>
      </div>
      <!-- The way into the form, a filled button; under 640 px a row of its own, as wide as the box. -->
      <RouterLink v-if="can" :to="{ name: 'fences', params: { slug } }" class="primary-action h-9 justify-center px-3.5 font-semibold max-sm:w-full">
        {{ FENCES.edit }}
      </RouterLink>
    </div>

    <!-- Settings that no longer validate here: each fault in a line, and where they are set right. -->
    <div v-if="fences.problems.length > 0" class="flex min-w-0 flex-col gap-1 text-warn-ink">
      <p v-for="(problem, at) in fences.problems" :key="at" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]">{{ problem }}</p>
      <p class="m-0 max-w-[80ch]">{{ FENCES.setRight }}</p>
    </div>

    <p v-if="said.none !== null" class="m-0 max-w-[80ch]">{{ said.none }}</p>

    <!-- Two columns where each has 460 px, one under that. -->
    <div v-if="said.none === null || anyWords" class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,460px),1fr))] gap-4">
      <template v-if="said.none === null">
        <div class="flex min-w-0 flex-col gap-2">
          <h3 :id="limitsId" :class="headingClass">{{ FENCES.limits }}</h3>
          <p v-if="limits.length === 0" class="m-0 text-muted">{{ FENCES.noLimit }}</p>
          <template v-else>
            <div class="overflow-x-auto max-sm:hidden">
              <table :aria-labelledby="limitsId" class="w-full min-w-[440px] border-collapse text-left">
                <thead>
                  <tr class="text-muted">
                    <th scope="col" class="py-1.5 pr-3 font-medium">{{ FENCES.name }}</th>
                    <th scope="col" class="px-3 py-1.5 font-medium">{{ FENCES.by }}</th>
                    <th scope="col" class="px-3 py-1.5 font-medium">Of runs</th>
                    <th scope="col" class="py-1.5 pl-3 text-right font-medium">{{ FENCES.max }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(limit, at) in limits" :key="at" class="border-t border-line">
                    <td class="py-[9px] pr-3 font-semibold [overflow-wrap:anywhere]">{{ limit.name }}</td>
                    <td class="px-3 py-[9px]">{{ limit.by }}</td>
                    <td class="px-3 py-[9px] [overflow-wrap:anywhere]">
                      <template v-if="limit.tag !== null">tagged <code class="font-mono text-[13px]">{{ tagShown(limit.tag) }}</code></template>
                      <template v-else>every run</template>
                    </td>
                    <td class="py-[9px] pl-3 text-right">{{ limit.most }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
            <ul :aria-labelledby="limitsId" role="list" class="m-0 flex list-none flex-col gap-2 p-0 sm:hidden">
              <li v-for="(limit, at) in limits" :key="at" class="flex min-w-0 flex-col [overflow-wrap:anywhere]">
                <span class="font-semibold">{{ limit.name }}</span>
                <span class="text-muted">by {{ limit.by }}, {{ limit.tag !== null ? `tagged ${tagShown(limit.tag)}` : 'every run' }}: {{ limit.most }}</span>
              </li>
            </ul>
          </template>
        </div>

        <div class="flex min-w-0 flex-col gap-2">
          <h3 :class="headingClass">{{ FENCES.budget }}</h3>
          <p v-if="budget === null && settings.budget === undefined" class="m-0 text-muted">{{ FENCES.noBudget }}</p>
          <template v-else>
            <p v-if="said.budget !== null" class="m-0">{{ said.budget }}</p>
            <p v-else class="m-0 font-mono text-[13px] [overflow-wrap:anywhere]">{{ asStored(settings.budget) }}</p>
            <div v-for="bar in bars" :key="bar.label" class="flex flex-col gap-1">
              <div class="flex justify-between gap-3">
                <span>{{ bar.label }}</span>
                <span><b class="font-semibold">{{ bar.spent }}</b> of {{ bar.of }}{{ bar.why }}</span>
              </div>
              <div role="img" :aria-label="bar.name" class="h-2 rounded bg-line">
                <div class="h-2 rounded bg-ink" :style="{ width: `${bar.share}%` }"></div>
              </div>
            </div>
            <p class="m-0 text-muted">{{ FENCES.priced }}</p>
          </template>
        </div>

        <div class="flex min-w-0 flex-col gap-2">
          <h3 :class="headingClass">{{ FENCES.breakerAndTime }}</h3>
          <p class="m-0 [overflow-wrap:anywhere]">
            <span v-if="said.breaker !== null">{{ said.breaker }}</span>
            <span v-else-if="breaker" class="font-mono text-[13px]">{{ asStored(settings.breaker) }}</span>
            <span v-else class="text-muted">{{ FENCES.noBreaker }}</span>
            <template v-if="breaker">
              {{ ' ' }}<span class="rounded-full border px-2 text-[13px] whitespace-nowrap" :class="resting.resting ? 'border-warn text-warn-ink' : 'border-pass text-pass-ink'">{{ resting.text }}</span>
            </template>
          </p>
          <p v-if="said.time !== null" class="m-0">{{ said.time }}</p>
          <p v-else-if="settings.time_limit !== undefined" class="m-0 font-mono text-[13px]">{{ asStored(settings.time_limit) }}</p>
          <p v-else class="m-0 text-muted">{{ FENCES.noTime }}</p>
        </div>
      </template>

      <div class="flex min-w-0 flex-col gap-2">
        <h3 :class="headingClass">{{ FENCES.refused }}</h3>
        <dl class="m-0 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-3.5 gap-y-1.5">
          <template v-for="reason in REASONS" :key="reason">
            <dt class="font-mono text-[13px] text-muted">{{ reason }}</dt>
            <dd class="m-0 [overflow-wrap:anywhere]" :class="text(words[reason]) === '' ? 'text-muted' : ''">{{ said.refused[reason] }}</dd>
          </template>
        </dl>
      </div>
    </div>

    <div class="flex min-w-0 flex-col gap-2 border-t border-line pt-3.5">
      <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
        <h3 :id="lastId" :class="[headingClass, 'flex-[1_1_240px]']">{{ FENCES.last }}</h3>
        <RouterLink :to="{ name: 'settings-changes', params: { slug } }" class="text-ink underline">{{ FENCES.all }}</RouterLink>
      </div>
      <p v-if="fences.changes.length === 0" class="m-0 text-muted">{{ FENCES.noChange }}</p>
      <ul v-else :aria-labelledby="lastId" role="list" class="m-0 flex list-none flex-col gap-1.5 p-0">
        <li v-for="change in fences.changes" :key="change.id" class="min-w-0 [overflow-wrap:anywhere]">
          <span class="text-muted">{{ whenWho(change) }}</span> {{ recentLine(change, currency) }}
        </li>
      </ul>
    </div>
  </section>
</template>
