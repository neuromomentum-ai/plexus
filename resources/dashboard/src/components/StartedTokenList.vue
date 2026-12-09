<script setup lang="ts">
import { tokenWords } from '../trigger'
import type { ListedToken } from '../types'

// The list of a flow's tokens, as the box draws it awake and asleep: one markup, so the two cannot drift.
defineProps<{ tokens: ListedToken[]; may: boolean; busy?: boolean }>()
defineEmits<{ remove: [token: ListedToken] }>()
</script>

<template>
  <ul role="list" class="m-0 flex list-none flex-col p-0">
    <li v-for="token in tokens" :key="token.id" class="flex min-w-0 flex-col gap-0.5 border-t border-line py-2.5 first:border-t-0 first:pt-1">
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <h3 class="m-0 font-mono text-[13px] font-semibold [overflow-wrap:anywhere]">{{ token.name }}</h3>
        <span class="font-mono text-[13px] text-muted">plx_…{{ token.last_four }}</span>
        <button
          v-if="may"
          type="button"
          :aria-label="`Delete the token ${token.name}`"
          :aria-disabled="busy ? 'true' : undefined"
          class="ml-auto h-[30px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink"
          @click="$emit('remove', token)"
        >
          Delete
        </button>
      </div>
      <p class="m-0 [overflow-wrap:anywhere]">{{ tokenWords(token) }}</p>
    </li>
  </ul>
</template>
