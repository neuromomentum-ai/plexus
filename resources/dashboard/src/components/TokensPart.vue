<script setup lang="ts" generic="Token extends ListedToken">
import { ref } from 'vue'
import { secondaryButtonClass, spreadRowOf } from '../style'
import { type ListedToken, TOKEN } from '../tokens'
import { NO_TOKEN } from '../trigger'
import StartedTokenList from './StartedTokenList.vue'

/**
 * The part of a box that holds its tokens: the heading with "Make a token" where one `makes` them, the list or the
 * sentence that there is none, and the line `foot`. `line` words what stands under a name, as in the list.
 */
defineProps<{
  tokens: Token[]
  may: boolean
  makes: boolean
  busy?: boolean
  line?: (token: Token) => string
  foot: string
  /** The sentence that there is no token is muted. */
  quiet?: boolean
}>()
defineEmits<{ make: []; remove: [token: Token] }>()

const makeButton = ref<HTMLButtonElement | null>(null)

// The button that makes a token, null while there is none.
defineExpose({ makeButton })
</script>

<template>
  <div class="mt-1" :class="spreadRowOf('gap-y-2')">
    <p class="m-0 font-semibold">Tokens</p>
    <button v-if="makes" ref="makeButton" type="button" :class="secondaryButtonClass" @click="$emit('make')">{{ TOKEN.make }}</button>
  </div>
  <p v-if="tokens.length === 0" class="m-0" :class="quiet ? 'text-muted' : undefined">{{ NO_TOKEN }}</p>
  <StartedTokenList v-else :tokens="tokens" :may="may" :busy="busy" :line="line" @remove="(token) => $emit('remove', token)" />
  <p class="m-0 max-w-[80ch] text-muted">{{ foot }}</p>
</template>
