<script setup lang="ts">
import { computed } from 'vue'
import { CASES } from '../cases/page'
import { boxLine } from '../cases/words'
import { monoClass, plainListOf, wrapClass } from '../style'
import FormSection from './FormSection.vue'

/** The box "Its cases" of the form of a case set: how many in how many groups, then each case's id and group. */
const props = defineProps<{ id: string; cases: { id: string; group: string }[]; groups: number }>()

const counted = computed(() => boxLine({ count: props.cases.length, groups: props.groups, runs: null }))
</script>

<template>
  <FormSection :id="id" :heading="CASES.heading" :lead="counted">
    <ul :aria-labelledby="id" role="list" :class="plainListOf('gap-1.5')">
      <li v-for="(one, at) in cases" :key="at" :class="wrapClass"><span :class="monoClass">{{ one.id }}</span> <span class="text-muted">{{ one.group }}</span></li>
    </ul>
  </FormSection>
</template>
