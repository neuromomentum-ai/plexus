<script setup lang="ts">
import { CONVERSATIONS, runsShown } from '../conversations/page'
import { listBegan, runMeta } from '../conversations/words'
import { plainListOf, wrapClass } from '../style'
import type { RunTurn } from '../types'
import FormSection from './FormSection.vue'
import RunStatus from './RunStatus.vue'

/** The box "Its runs" of a conversation: each run of the turns shown; `more` while older turns are not read. */
defineProps<{ id: string; runs: RunTurn[]; more: boolean }>()
</script>

<template>
  <FormSection :id="id" :heading="CONVERSATIONS.runs" :lead="runsShown(runs.length, more)">
    <ul :aria-labelledby="id" role="list" :class="plainListOf('gap-2.5')">
      <li v-for="run in runs" :key="run.key" :class="wrapClass">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
          <RouterLink :to="`/runs/${run.run_id}`" class="text-ink underline">{{ runMeta(run).label }}</RouterLink>
          <RunStatus :status="run.status" :failure="run.failure" />
          <span class="text-muted">{{ listBegan(run.at) }}</span>
        </div>
        <p v-if="run.asked !== null" class="m-0 line-clamp-2 text-muted">{{ run.asked }}</p>
      </li>
    </ul>
  </FormSection>
</template>
