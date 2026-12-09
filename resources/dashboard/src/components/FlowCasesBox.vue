<script setup lang="ts">
import { computed, useId } from 'vue'
import { CASES } from '../cases/page'
import { boxLine, boxWarning, NO_READ } from '../cases/words'
import type { CasesBox } from '../types'

/**
 * "Its cases" on a flow's page, after its fences, for every reader: how many cases in how many groups, each played how
 * often. One who may read the set (`exportPlexus` or `casePlexus`) is given the filled button that opens it; anyone else
 * the sentence of the permission it needs. A flow with no cases says it cannot be evaluated, and one who may change its
 * cases is led to start the set, whose runs and groups come first. A check of the set that threw is said here as the
 * cases' page says it, and a set that no longer reads here for another reason says so.
 */
const props = defineProps<{ box: CasesBox; slug: string }>()

const headingId = useId()
const none = computed(() => props.box.count === 0)
const warning = computed(() => boxWarning(props.box))
</script>

<template>
  <section :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-2.5 rounded-xl border border-line bg-surface px-[18px] py-4">
    <div class="flex flex-wrap items-center gap-3">
      <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1">
        <h2 :id="headingId" class="m-0 text-base font-semibold leading-6">{{ CASES.heading }}</h2>
        <p class="m-0 max-w-[80ch]">{{ boxLine(box) }}</p>
      </div>
      <!-- The way in, a filled button; under 640 px a row of its own, as wide as the box. -->
      <RouterLink v-if="!none && box.can_read" :to="{ name: 'cases', params: { slug } }" class="primary-action h-9 justify-center px-3.5 font-semibold max-sm:w-full">
        {{ CASES.open }}
      </RouterLink>
      <RouterLink v-else-if="none && box.can_change" :to="{ name: 'case-set', params: { slug } }" class="primary-action h-9 justify-center px-3.5 font-semibold max-sm:w-full">
        {{ CASES.add }}
      </RouterLink>
    </div>
    <p v-if="warning !== null" class="m-0 max-w-[80ch] text-warn-ink [overflow-wrap:anywhere]">{{ warning }}</p>
    <p v-if="!none && !box.can_read" class="m-0 max-w-[80ch] text-muted">{{ NO_READ }}</p>
  </section>
</template>
