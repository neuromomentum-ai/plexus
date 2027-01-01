<script setup lang="ts">
import { CASES, caseLines } from '../cases/page'
import { sectionClass } from '../style'
import type { CaseChange } from '../types'
import LastChanges from './LastChanges.vue'

/** The box "Its last changes" of a flow's cases: the latest changes of them and the way to all. */
defineProps<{ id: string; slug: string; changes: CaseChange[] }>()
</script>

<template>
  <section :aria-labelledby="id" :class="sectionClass">
    <LastChanges
      :id="id"
      :level="2"
      :all="{ to: { name: 'case-changes', params: { slug } }, text: CASES.all }"
      :none="CASES.noChange"
      :lines="caseLines(changes)"
    />
  </section>
</template>
