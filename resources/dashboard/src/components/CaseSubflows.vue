<script setup lang="ts">
import { SUBFLOWS, type ResultRow, type SubflowsForm } from '../cases/subflows'
import type { CasePartEmits, CasePartProps } from '../cases/partProps'
import CaseByNode from './CaseByNode.vue'
import FieldFaults from './FieldFaults.vue'
import { borderOf } from './fields/style'
import { formLabelClass, inputClass } from '../style'

/** What a called flow answers at each sub-flow node, in a case's form: a choice for each call that is not played. */
defineProps<CasePartProps<SubflowsForm>>()

const emit = defineEmits<CasePartEmits>()

const made = (): ResultRow => ({ result: 'refused' })
</script>

<template>
  <CaseByNode
    v-slot="{ row, path, errors, errorId, invalid, described }"
    part="subflows"
    :nodes="form.nodes"
    :words="SUBFLOWS"
    :type-of="(node) => SUBFLOWS.type(node.name)"
    :legend-of="(n, row) => SUBFLOWS.legend(n, row.result)"
    :made="made"
    :faults="faults"
    :id-of="idOf"
    :note="note"
    @typed="(path) => emit('typed', path)"
    @moved="(prefix) => emit('moved', prefix)"
  >
    <div class="flex min-w-0 flex-col gap-1">
      <label :for="idOf(path)" :class="formLabelClass">{{ SUBFLOWS.result }}</label>
      <select
        :id="idOf(path)"
        v-model="row.result"
        :aria-invalid="invalid"
        :aria-describedby="described"
        :class="[inputClass, 'max-w-[180px]', borderOf(errors.length > 0)]"
        @change="emit('typed', path)"
      >
        <option v-for="[value, words] in SUBFLOWS.options" :key="value" :value="value">{{ words }}</option>
      </select>
      <FieldFaults :id="errorId" :lines="errors" />
    </div>
  </CaseByNode>
</template>
