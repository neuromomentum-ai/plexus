<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { lines, moreLevel, spans } from '../chain/tree'
import { CHAIN, foot, lead, moreWords, runsOfChain, startedWords } from '../chain/words'
import { duration, elapsed, statusWord } from '../format'
import { ROW } from '../rows'
import { reasonWords } from '../runs/failures'
import { RUN_STATUS } from '../runs/names'
import { headingClass, monoClass, runLink, wrapClass } from '../style'
import type { RunChain } from '../types'
import ChainRails from './ChainRails.vue'
import ChainTrack from './ChainTrack.vue'
import RunCost from './RunCost.vue'
import SpentSum from './SpentSum.vue'
import StrongLine from './StrongLine.vue'

/**
 * "Its chain" on a run's page: the chain's runs as a tree, each with a bar on one axis of time where the box is wide, and
 * what the chain has spent. `now` is the server's clock, in milliseconds.
 */
const props = defineProps<{ chain: RunChain; own: number; now: number }>()

const tree = computed(() => lines(props.chain.rows, props.own, props.chain.more > 0))
const axis = computed(() => spans(props.chain.rows, props.now))
const intervals = computed(() => axis.value.ticks.length - 1)
const under = computed(() => foot(props.chain))

/** The row of the runs not shown: the last of all, since the rows of a big chain end with what the page's run started. */
const moreAt = computed(() => moreLevel(tree.value.find((line) => line.own)?.level ?? 0))

/** So many characters of the ticks' words fit on the axis in the narrowest box that shows it. */
const FITS = 32.5

/** A tick's words stand from the first edge to the last; those before the last wait for a wider box where the two would meet. */
const ticks = computed(() =>
  axis.value.ticks.map((ms, at, all) => {
    const words = elapsed(ms)
    const meetsLast = at === intervals.value - 1 && words.length / 2 + elapsed(all.at(-1)!).length + 0.5 > FITS / intervals.value

    return {
      ms,
      words,
      class: [at === 0 ? '' : at === intervals.value ? '-translate-x-full' : '-translate-x-1/2', meetsLast ? 'invisible @min-[1200px]/chain:visible' : ''],
      left: `${(at / intervals.value) * 100}%`,
    }
  }),
)

/** The head of the axis is as wide as a row's track with its right border. It is 0 where it is not shown or not measured. */
const head = ref<HTMLElement | null>(null)
const track = ref(0)
const observer =
  typeof ResizeObserver === 'undefined' ? null : new ResizeObserver((entries) => entries.forEach((entry) => (track.value = entry.contentRect.width - 1)))

onMounted(() => observer?.observe(head.value!))
onBeforeUnmount(() => observer?.disconnect())

const rowClass = 'flex items-stretch px-2.5 @min-[1040px]/chain:px-3.5'
</script>

<template>
  <section aria-labelledby="chain-heading" class="@container/chain rounded-xl border border-line bg-surface">
    <h2 id="chain-heading" :class="headingClass" class="px-4 pb-1 pt-3.5 @min-[1040px]/chain:px-[18px]">{{ CHAIN.heading }}</h2>
    <p class="m-0 px-4 pb-2.5 text-muted @min-[1040px]/chain:px-[18px]">{{ lead(chain) }}</p>

    <!-- Each row says its own status, time and cost. -->
    <div aria-hidden="true" data-part="columns" class="hidden px-[22px] pb-1 text-[13px] leading-[18px] text-muted @min-[1040px]/chain:flex">
      <span class="w-[420px] flex-none">{{ CHAIN.columns.run }}</span>
      <span class="w-[200px] flex-none">{{ CHAIN.columns.status }}</span>
      <span ref="head" class="relative min-w-0 flex-1">
        <span v-for="tick in ticks" :key="tick.ms" class="absolute top-0 whitespace-nowrap" :class="[monoClass, tick.class]" :style="{ left: tick.left }">{{ tick.words }}</span>
      </span>
      <span class="w-[120px] flex-none text-right">{{ CHAIN.columns.cost }}</span>
    </div>

    <!-- One row at both widths: under 1040 px its words stand in two columns, and the boxes around them are not there. -->
    <ul role="list" class="m-0 flex list-none flex-col px-1.5 pb-2.5 @min-[1040px]/chain:px-2">
      <li v-for="{ row, ...line } in tree" :key="row.id" :class="[rowClass, line.own ? 'rounded-[10px] bg-own-tint shadow-[inset_0_0_0_1px_var(--color-own-line)]' : '']">
        <ChainRails :level="line.level" :rails="line.rails" :last="line.last" :parent="line.parent" :status="row.status" :expired="row.expired" />
        <div
          class="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-2.5 gap-y-px py-[9px] pl-2.5 @min-[1040px]/chain:flex @min-[1040px]/chain:items-stretch @min-[1040px]/chain:gap-0 @min-[1040px]/chain:py-0"
          :style="{ '--indent': `${line.level * 24}px` }"
        >
          <div class="contents @min-[1040px]/chain:flex @min-[1040px]/chain:w-[calc(390px_-_var(--indent))] @min-[1040px]/chain:flex-none @min-[1040px]/chain:flex-col @min-[1040px]/chain:gap-px @min-[1040px]/chain:py-[9px] @min-[1040px]/chain:pr-2">
            <div class="contents @min-[1040px]/chain:flex @min-[1040px]/chain:flex-wrap @min-[1040px]/chain:items-baseline @min-[1040px]/chain:gap-x-2.5 @min-[1040px]/chain:gap-y-0.5">
              <span v-if="row.flow" class="col-start-1 row-start-1 font-semibold" :class="wrapClass">{{ row.flow.name }}</span>
              <span class="col-start-1 row-start-2 flex flex-wrap items-baseline gap-x-1.5">
                <span v-if="line.own" class="whitespace-nowrap font-mono text-[12.5px]">Run {{ row.id }}</span>
                <RouterLink v-else :to="`/runs/${row.id}`" class="whitespace-nowrap font-mono text-[12.5px] text-muted underline">Run {{ row.id }}</RouterLink>
                <span :class="line.deeper === null ? 'sr-only' : 'whitespace-nowrap text-[13px] leading-[18px] text-muted'">{{ CHAIN.depth(row.depth) }}</span>
                <span v-if="line.own" class="whitespace-nowrap rounded-full bg-own-badge px-1.5 text-[13px] leading-[18px] text-own-ink">{{ CHAIN.own }}</span>
              </span>
            </div>
            <span class="col-span-2 row-start-4 text-[13px] leading-[18px] text-muted" :class="wrapClass">{{ startedWords(row) }}</span>
          </div>
          <div class="contents @min-[1040px]/chain:flex @min-[1040px]/chain:w-[200px] @min-[1040px]/chain:flex-none @min-[1040px]/chain:flex-col @min-[1040px]/chain:self-center @min-[1040px]/chain:pr-2.5">
            <span class="col-start-2 row-start-1 whitespace-nowrap text-right @min-[1040px]/chain:text-left" :class="row.status === RUN_STATUS.failed && !row.expired ? 'text-fail' : ''">{{ statusWord(row.status, row.expired) }}</span>
            <span v-if="reasonWords(row.status, row.failure, row.expired) !== ''" class="col-span-2 row-start-3 text-[13px] leading-[18px] text-muted" :class="wrapClass">{{ reasonWords(row.status, row.failure, row.expired) }}</span>
          </div>
          <span v-if="row.duration_ms !== null" class="sr-only">{{ duration(row.duration_ms) }}</span>
          <ChainTrack :row="row" :span="axis.of.get(row.id) ?? null" :intervals="intervals" :track="track" />
          <span class="col-start-2 row-start-2 whitespace-nowrap text-right @min-[1040px]/chain:w-[120px] @min-[1040px]/chain:flex-none @min-[1040px]/chain:self-center" :class="row.cost_usd === null ? 'text-muted' : monoClass">
            <RunCost :run="row" :none="ROW.noCost" />
          </span>
        </div>
      </li>
      <li v-if="chain.more > 0" :class="rowClass">
        <ChainRails :level="moreAt" :rails="Array(moreAt - 1).fill(false)" :last="true" :parent="false" status="more" />
        <span class="py-[9px] pl-2.5 text-muted" :class="wrapClass">{{ moreWords(chain.more) }}<RouterLink :to="runsOfChain(chain)" class="font-medium text-ink underline">{{ CHAIN.moreLink }}</RouterLink></span>
      </li>
    </ul>

    <div class="flex flex-col gap-2 border-t border-line px-4 pb-3.5 pt-3 @min-[1040px]/chain:px-[18px]">
      <p v-if="!chain.whole" class="m-0 max-w-[90ch] text-muted">{{ CHAIN.shown }}</p>
      <SpentSum v-if="under.sum" v-bind="under.sum" quiet class="max-w-[420px]" />
      <p v-if="under.whose" class="m-0 max-w-[90ch] text-muted">
        {{ under.soFar }}{{ under.whose.before }}<RouterLink v-if="under.whose.flow" :to="{ name: 'versions', params: { slug: under.whose.flow.slug } }" :class="runLink">{{ under.whose.flow.name }}</RouterLink>{{ under.whose.after }}
      </p>
      <StrongLine v-if="under.line" :line="under.line" class="max-w-[90ch] text-muted" />
    </div>
  </section>
</template>
