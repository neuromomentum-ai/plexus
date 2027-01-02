<script setup lang="ts">
import { computed, useId } from 'vue'
import { framedListClass, framedRowClass, subheadClass, wrapClass } from '../style'
import { callArguments, callAside, callNote, CALLS, isSilent } from '../tools/words'
import type { StepToolCall } from '../tools/types'
import SmallWarning from './SmallWarning.vue'

/** The tools an agent's step called, in the order called, each with what it was given and what it gave. */
const props = defineProps<{ calls: readonly StepToolCall[] }>()

const heading = useId()
const rows = computed(() => props.calls.map((call) => ({ call, aside: callAside(call), given: callArguments(call.arguments), note: callNote(call), warn: call.failed || call.refused === 'limit' || call.refused === 'unread' || isSilent(call) })))
</script>

<template>
  <section :aria-labelledby="heading" class="flex min-w-0 flex-col gap-1.5">
    <h3 :id="heading" :class="subheadClass">{{ CALLS.heading }}</h3>
    <ol role="list" :class="[framedListClass, 'text-[13px] leading-[18px]']">
      <li v-for="({ call, aside, given, note, warn }, at) in rows" :key="at" :class="framedRowClass">
        <p class="m-0" :class="wrapClass">
          <span class="text-muted">{{ at + 1 }}</span>{{ ' ' }}<code class="font-mono font-medium">{{ call.name }}</code>{{ ' ' }}<span class="inline-block text-muted">{{ aside }}</span>{{ ' ' }}
        </p>
        <p v-if="given !== null" class="m-0 text-muted" :class="wrapClass">{{ given }}{{ ' ' }}</p>
        <SmallWarning v-if="note !== null && warn" lines class="flex min-w-0">
          <span :class="wrapClass">{{ note }}{{ ' ' }}</span>
        </SmallWarning>
        <p v-else-if="note !== null" class="m-0 text-muted" :class="wrapClass">{{ note }}{{ ' ' }}</p>
        <p v-if="call.result !== null && call.result !== ''" class="m-0 line-clamp-3 whitespace-pre-line" :class="wrapClass">{{ call.result }}</p>
      </li>
    </ol>
  </section>
</template>
