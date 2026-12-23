<script setup lang="ts">
import type { GraphNode } from '../../types'
import ValueTextRead from './ValueTextRead.vue'

/** A field of named texts that is read, not edited: each name with its text. */
defineProps<{ label: string; rows: { name: string; text: string }[]; node: GraphNode | null }>()
</script>

<template>
  <dl :aria-label="label" class="m-0 flex flex-col gap-2 text-[13px] leading-[18px]">
    <div v-for="row in rows" :key="row.name" class="flex min-w-0 flex-col gap-0.5">
      <dt class="font-mono font-medium [overflow-wrap:anywhere]">{{ row.name }}</dt>
      <dd class="m-0 min-w-0"><ValueTextRead v-if="node !== null" :text="row.text" :node="node" /></dd>
    </div>
  </dl>
</template>
