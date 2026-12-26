<script setup lang="ts">
import { SUBFLOWS, type ResultRow, type SubflowsForm } from '../cases/subflows'
import CaseByNode from './CaseByNode.vue'
import FieldFaults from './FieldFaults.vue'
import { borderOf } from './fields/style'
import { faultAria } from './fields/ids'
import { formLabelClass, inputClass } from '../style'

/** What a called flow answers at each sub-flow node, in a case's form: a choice for each call that is not played. */
const props = defineProps<{
  form: SubflowsForm
  faults: Record<string, string[]>
  idOf: (path: string) => string
}>()

const emit = defineEmits<{ typed: [path: string]; moved: [prefix: string] }>()

const errorsOf = (path: string): string[] => props.faults[path] ?? []
const { errorId, invalid, described } = faultAria((path) => props.idOf(path), errorsOf)
const made = (): ResultRow => ({ result: 'refused' })
</script>

<template>
  <CaseByNode
    v-slot="{ row, path }"
    part="subflows"
    :nodes="form.nodes"
    :words="SUBFLOWS"
    :type-of="(node) => SUBFLOWS.type(node.name)"
    :legend-of="(n, row) => SUBFLOWS.legend(n, row.result)"
    :made="made"
    :faults="faults"
    :id-of="idOf"
    @typed="(path) => emit('typed', path)"
    @moved="(prefix) => emit('moved', prefix)"
  >
    <div class="flex min-w-0 flex-col gap-1">
      <label :for="idOf(path)" :class="formLabelClass">{{ SUBFLOWS.result }}</label>
      <select
        :id="idOf(path)"
        v-model="row.result"
        :aria-invalid="invalid(path)"
        :aria-describedby="described(path)"
        :class="[inputClass, 'max-w-[180px]', borderOf(errorsOf(path).length > 0)]"
        @change="emit('typed', path)"
      >
        <option v-for="[value, words] in SUBFLOWS.options" :key="value" :value="value">{{ words }}</option>
      </select>
      <FieldFaults :id="errorId(path)" :lines="errorsOf(path)" />
    </div>
  </CaseByNode>
</template>
