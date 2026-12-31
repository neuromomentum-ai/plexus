<script setup lang="ts" generic="Token extends ListedToken">
import { boxRowClass, monoClass, secondaryButton30Class, wrapLineClass } from '../style'
import { tokenWords } from '../trigger'
import type { ListedToken } from '../tokens'

// A list of tokens of one kind, one markup for all; `line` gives what stands under a name, where it is not a webhook's.
defineProps<{ tokens: Token[]; may: boolean; busy?: boolean; line?: (token: Token) => string }>()
defineEmits<{ remove: [token: Token] }>()
</script>

<template>
  <ul role="list" class="m-0 flex list-none flex-col p-0">
    <li v-for="token in tokens" :key="token.id" :class="boxRowClass">
      <div :class="wrapLineClass">
        <h3 class="m-0 font-mono text-[13px] font-semibold [overflow-wrap:anywhere]">{{ token.name }}</h3>
        <span class="text-muted" :class="monoClass">plx_…{{ token.last_four }}</span>
        <button
          v-if="may"
          type="button"
          :aria-label="`Delete the token ${token.name}`"
          :aria-disabled="busy ? 'true' : undefined"
          :class="`ml-auto ${secondaryButton30Class}`"
          @click="$emit('remove', token)"
        >
          Delete
        </button>
      </div>
      <p class="m-0 [overflow-wrap:anywhere]">{{ (line ?? tokenWords)(token) }}</p>
    </li>
  </ul>
</template>
