<script setup lang="ts">
import { computed } from 'vue'
import { shortHash } from '../format'

const props = defineProps<{ hash: string | null }>()
const short = computed(() => shortHash(props.hash))
</script>

<template>
  <!-- Beside the element that holds a version's number, never inside it: that element keeps its name. -->
  <span v-if="short !== ''" class="relative font-mono text-[13px] font-normal text-muted" :title="hash ?? undefined"><span class="sr-only">hash </span>{{ short }}</span>
</template>
