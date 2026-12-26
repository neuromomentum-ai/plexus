<script setup lang="ts">
import { calledLink } from '../runs/called'
import { nameLink, wrapClass } from '../style'
import type { CalledRun } from '../types'

/** The way to the run a step called, under its node's id. A run no longer stored has no page to lead to. */
defineProps<{ run: CalledRun }>()
</script>

<template>
  <div v-if="run.stored" class="mt-0.5 text-[13px] leading-[18px]" :class="wrapClass">
    <RouterLink :to="calledLink(run).to" :class="nameLink">{{ calledLink(run).text }}</RouterLink>
  </div>
</template>
