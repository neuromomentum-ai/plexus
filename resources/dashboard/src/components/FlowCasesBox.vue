<script setup lang="ts">
import { computed, useId } from 'vue'
import { CASES } from '../cases/page'
import { boxLine, boxWarning, NO_READ } from '../cases/words'
import type { CasesBox } from '../types'
import FlowBoxHead from './FlowBoxHead.vue'
import { flowBoxClass, wayInClass } from '../style'

/**
 * "Its cases" on a flow's page, for every reader: how many cases in how many groups, each played how often. One who may
 * read the set (`exportPlexus` or `casePlexus`) gets the button that opens it, anyone else the permission it needs. It
 * says when a flow has no cases, when a check of the set threw, and when the set cannot be read here.
 */
const props = defineProps<{ box: CasesBox; slug: string }>()

const headingId = useId()
const none = computed(() => props.box.count === 0)
const warning = computed(() => boxWarning(props.box))
</script>

<template>
  <section :aria-labelledby="headingId" :class="flowBoxClass">
    <FlowBoxHead :heading-id="headingId" :heading="CASES.heading" :line="boxLine(box)">
      <!-- The way in, a filled button; under 640 px a row of its own, as wide as the box. -->
      <RouterLink v-if="!none && box.can_read" :to="{ name: 'cases', params: { slug } }" :class="wayInClass">
        {{ CASES.open }}
      </RouterLink>
      <RouterLink v-else-if="none && box.can_change" :to="{ name: 'case-set', params: { slug } }" :class="wayInClass">
        {{ CASES.add }}
      </RouterLink>
    </FlowBoxHead>
    <p v-if="warning !== null" class="m-0 max-w-[80ch] text-warn-ink [overflow-wrap:anywhere]">{{ warning }}</p>
    <p v-if="!none && !box.can_read" class="m-0 max-w-[80ch] text-muted">{{ NO_READ }}</p>
  </section>
</template>
