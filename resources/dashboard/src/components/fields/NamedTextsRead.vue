<script setup lang="ts">
import type { GraphNode } from '../../types'
import NamedList from './NamedList.vue'
import ValueTextRead from './ValueTextRead.vue'

/** A field of named texts that is read, not edited: each name with its text. */
defineProps<{ label: string; rows: { name: string; text: string }[]; node: GraphNode | null }>()
</script>

<template>
  <NamedList :label="label" :rows="rows">
    <template #default="{ row }"><ValueTextRead v-if="node !== null" :text="row.text" :node="node" /></template>
  </NamedList>
</template>
