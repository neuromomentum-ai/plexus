<script setup lang="ts">
import { computed } from 'vue'
import type { GraphNode } from '../../types'
import { typeInSentence } from './inputFields'
import { noteClass } from './style'

/** What a named value of a step gives, as the check says it; nothing where it says none, or any value. */
const props = defineProps<{ node: GraphNode | null; name: string }>()

const given = computed(() => props.node?.gives?.find((row) => row.path === props.name && row.added !== true))
const words = computed(() =>
  given.value === undefined || (given.value.type === 'any' && given.value.list !== true)
    ? null
    : typeInSentence(given.value.type, given.value.list),
)
</script>

<template>
  <p v-if="words !== null" :class="[noteClass, 'text-muted']">Gives {{ words }}.</p>
</template>
