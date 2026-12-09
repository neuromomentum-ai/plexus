<script setup lang="ts">
import { computed, useId } from 'vue'
import { CONVERSATIONS } from '../conversations/page'
import { boxLine, keyShown, NO_CONVERSATION, quoted, rowMeta } from '../conversations/words'
import type { ThreadsBox } from '../types'

/**
 * "Its conversations" on a flow's page, after its cases, as I1 draws it: how many threads, how many had a turn refused,
 * the three newest (each its key as a link, when, its turns and what was last said) and the filled button that opens
 * them all. A flow with none says so, with no button.
 */
const props = defineProps<{ box: ThreadsBox; slug: string }>()

const headingId = useId()
const none = computed(() => props.box.count === 0)
</script>

<template>
  <section :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-2.5 rounded-xl border border-line bg-surface px-[18px] py-4">
    <div class="flex flex-wrap items-center gap-3">
      <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1">
        <h2 :id="headingId" class="m-0 text-base font-semibold leading-6">{{ CONVERSATIONS.heading }}</h2>
        <p class="m-0 max-w-[80ch]">{{ none ? NO_CONVERSATION : boxLine(box) }}</p>
      </div>
      <!-- The way in, a filled button; under 640 px a row of its own, as wide as the box. -->
      <RouterLink v-if="!none" :to="{ name: 'conversations', params: { slug } }" class="primary-action h-9 justify-center px-3.5 font-semibold max-sm:w-full">
        {{ CONVERSATIONS.open }}
      </RouterLink>
    </div>
    <ul v-if="!none && box.latest.length > 0" :aria-labelledby="headingId" role="list" class="m-0 flex list-none flex-col p-0">
      <li v-for="row in box.latest" :key="row.id" class="flex min-w-0 flex-wrap gap-x-4 gap-y-1 border-t border-line py-2.5 [overflow-wrap:anywhere]">
        <RouterLink :to="{ name: 'conversation', params: { id: row.id } }" class="min-w-0 font-mono text-[13px] font-medium text-ink">{{ keyShown(row.key, row.id) }}</RouterLink>
        <span class="text-muted">{{ rowMeta(row) }}</span>
        <span v-if="row.last_said" class="min-w-0 flex-[1_1_260px]">{{ quoted(row.last_said) }}</span>
      </li>
    </ul>
  </section>
</template>
