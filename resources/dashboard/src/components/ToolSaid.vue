<script setup lang="ts">
import { computed } from 'vue'
import { toolSaid } from '../tools/words'
import type { ToolDetail } from '../tools/types'
import { fieldHelpClass, typeSentenceClass } from './fields/style'

/** What the tool chosen for a step does, and its limits where it has any, under the choice of it. */
const props = defineProps<{ tool: Pick<ToolDetail, 'description' | 'limits'> }>()

const said = computed(() => toolSaid(props.tool))
</script>

<template>
  <p v-if="said.does !== null" :class="fieldHelpClass">{{ said.does }}</p>
  <p v-if="said.limits !== null" :class="typeSentenceClass">{{ said.limits }}</p>
</template>
