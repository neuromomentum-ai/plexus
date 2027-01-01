<script setup lang="ts">
import { computed } from 'vue'
import { CASES } from '../cases/page'
import FoldSummary from './FoldSummary.vue'
import { groupLine, hashLine, hashShort, judgeLine, type ModelsSaid } from '../cases/words'
import type { CaseSetData } from '../types'
import { isObject } from '../plain'
import { smallHeadingClass } from '../style'

/**
 * "The set": its groups and their shares, the judge (its model and settings, what it is shown, what it is not asked,
 * its instructions folded) and the set's hash, with which set the active version's passing evaluation was made on when that is known.
 * Three columns where each has 300 px, one under that.
 */
const props = defineProps<{ set: CaseSetData; stamp: string | null; active?: { version: number; on_this_set: boolean | null } | null; models?: ModelsSaid | null }>()

const groups = computed(() =>
  Object.entries(isObject(props.set.groups) ? props.set.groups : {}).map(([name, group]) => {
    const line = isObject(group) && typeof group.kind === 'string' && typeof group.threshold === 'number' ? groupLine(name, { kind: group.kind, threshold: group.threshold }) : `${name}, ${JSON.stringify(group)}`

    return { name, rest: line.slice(name.length) }
  }),
)
const judge = computed(() => (isObject(props.set.judge) ? props.set.judge : null))
const instructions = computed(() => (typeof judge.value?.instructions === 'string' ? judge.value.instructions : ''))
const madeOn = computed(() => hashLine(props.active?.version ?? null, props.active?.on_this_set ?? null))

</script>

<template>
  <div class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,300px),1fr))] gap-4">
    <div class="flex min-w-0 flex-col gap-1.5">
      <h3 :class="smallHeadingClass">{{ CASES.groups }}</h3>
      <p v-for="group in groups" :key="group.name" class="m-0 [overflow-wrap:anywhere]"><b class="font-semibold">{{ group.name }}</b>{{ group.rest }}</p>
    </div>
    <div class="flex min-w-0 flex-col gap-1.5">
      <h3 :class="smallHeadingClass">{{ CASES.judge }}</h3>
      <template v-if="judge !== null">
        <p class="m-0 [overflow-wrap:anywhere]">{{ judgeLine(judge, models) }}</p>
        <details v-if="instructions !== ''" class="min-w-0">
          <FoldSummary class="min-h-7 cursor-pointer">{{ CASES.instructions }}</FoldSummary>
          <p class="m-0 whitespace-pre-wrap text-muted [overflow-wrap:anywhere]">{{ instructions }}</p>
        </details>
      </template>
      <p v-else class="m-0 text-muted">{{ CASES.noJudge }}</p>
    </div>
    <div class="flex min-w-0 flex-col gap-1.5">
      <h3 :class="smallHeadingClass">{{ CASES.hash }}</h3>
      <p class="m-0 font-mono text-[13px]">{{ hashShort(stamp) }}</p>
      <p v-if="madeOn !== null" class="m-0 text-muted">{{ madeOn }}</p>
    </div>
  </div>
</template>
