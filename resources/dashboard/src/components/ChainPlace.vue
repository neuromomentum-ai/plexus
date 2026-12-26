<script setup lang="ts">
import { computed } from 'vue'
import { CHAIN, placeLine, runsOfChain } from '../chain/words'
import type { RunChain } from '../types'
import ChainRunName from './ChainRunName.vue'

/** Where a run stands in its chain, and the way to the list of the chain's runs. `awaitedBy` is the run that waits for this one. */
const props = defineProps<{ chain: RunChain; own: number; awaitedBy?: number | null }>()

const line = computed(() => placeLine(props.chain, props.own, props.awaitedBy ?? null))
</script>

<template>
  <nav :aria-label="CHAIN.heading" class="flex flex-wrap items-center gap-x-4 gap-y-2">
    <span class="text-muted"
      >{{ line.before }}<ChainRunName v-if="line.run !== null" :id="line.run" :chain="chain" />{{ line.middle }}<ChainRunName v-if="line.first !== null" :id="line.first" :chain="chain" />{{ line.after }}</span
    >
    <RouterLink :to="runsOfChain(chain)" class="font-medium text-ink underline">{{ CHAIN.link }}</RouterLink>
  </nav>
</template>
