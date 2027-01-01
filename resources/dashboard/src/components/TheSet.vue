<script setup lang="ts">
import { useModels } from '../cases/models'
import { CASES } from '../cases/page'
import { isObject } from '../plain'
import type { CaseSetData, CasesAnswer } from '../types'
import CaseSetSummary from './CaseSetSummary.vue'
import FormSection from './FormSection.vue'

/** The box "The set" of a flow's cases. The models are read for the judge alone. */
const props = defineProps<{ id: string; set: CaseSetData; stamp: string | null; active?: CasesAnswer['active'] }>()

const models = useModels(() => isObject(props.set.judge))
</script>

<template>
  <FormSection :id="id" :heading="CASES.theSet">
    <CaseSetSummary :set="set" :stamp="stamp" :active="active" :models="models" />
  </FormSection>
</template>
