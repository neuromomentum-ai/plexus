<script setup lang="ts">
import { emptyQuoted } from '../../plain'
import type { GraphNode } from '../../types'
import { plainWords } from '../../values/cases'
import { actionWords, type ShapedRow } from '../../values/shaped'
import GivenEntryRead from './GivenEntryRead.vue'
import NamedList from './NamedList.vue'
import ShapedGives from './ShapedGives.vue'

/** A Transform's values, read only: under each name its value, its actions in words and what it gives. */
defineProps<{ label: string; rows: readonly ShapedRow[]; node: GraphNode }>()
</script>

<template>
  <NamedList v-slot="{ row }" :label="label" :rows="rows">
    <div class="flex min-w-0 flex-col gap-0.5 [overflow-wrap:anywhere]">
      <GivenEntryRead v-if="typeof row.from === 'string'" :entry="row.from" :node="node" inherit />
      <span v-else-if="'value' in row.from" class="whitespace-pre-wrap" :class="{ 'font-mono': row.from.value === '' }">{{
        emptyQuoted(plainWords(row.from.value))
      }}</span>
      <GivenEntryRead v-else-if="row.from.path !== ''" :entry="row.from" :node="node" inherit />
      <template v-for="({ words, own }, index) in (row.then ?? []).map(actionWords)" :key="index">
        <span
          >{{ words }}<template v-if="own !== null"
            >{{ ' ' }}<span class="whitespace-pre-wrap font-mono">{{ emptyQuoted(own) }}</span></template
          ></span
        >
      </template>
      <ShapedGives :node="node" :name="row.name" />
    </div>
  </NamedList>
</template>
