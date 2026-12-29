<script setup lang="ts">
import { APPROVALS, type AnswerRow, type ApprovalsForm } from '../cases/approvals'
import type { CasePartEmits, CasePartProps } from '../cases/partProps'
import CaseByNode from './CaseByNode.vue'
import FieldFaults from './FieldFaults.vue'
import { borderOf } from './fields/style'
import { boxedAreaClass, formLabelClass, inputClass } from '../style'

/** What the person answers at each approval node, in a case's form: a choice and a note for each answer. */
const props = defineProps<CasePartProps<ApprovalsForm>>()

const emit = defineEmits<CasePartEmits>()

const answerId = (path: string) => `${props.idOf(path)}-answer`
const made = (): AnswerRow => ({ answer: 'yes', note: '', read: null })
</script>

<template>
  <CaseByNode
    v-slot="{ row, path, errors, errorId, invalid, described }"
    part="approvals"
    :nodes="form.nodes"
    :words="{ ...APPROVALS, intro: APPROVALS.intro(form.nodes) }"
    :type-of="(node) => APPROVALS.type(node.flow)"
    :legend-of="(n, row) => APPROVALS.legend(n, row.answer)"
    :made="made"
    :faults="faults"
    :id-of="idOf"
    :note="note"
    @typed="(path) => emit('typed', path)"
    @moved="(prefix) => emit('moved', prefix)"
  >
    <div class="grid min-w-0 grid-cols-[180px_minmax(0,1fr)] items-start gap-x-3 gap-y-2.5 max-sm:grid-cols-[minmax(0,1fr)]">
      <div class="flex min-w-0 flex-col gap-1">
        <label :for="answerId(path)" :class="formLabelClass">{{ APPROVALS.answer }}</label>
        <select :id="answerId(path)" v-model="row.answer" :class="[inputClass, 'border-line-strong']" @change="emit('typed', path)">
          <option v-for="[value, words] in APPROVALS.options" :key="value" :value="value">{{ words }}</option>
        </select>
      </div>
      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf(path)" :class="formLabelClass">{{ APPROVALS.note }}</label>
        <textarea
          :id="idOf(path)"
          v-model="row.note"
          rows="2"
          :aria-invalid="invalid"
          :aria-describedby="described"
          :class="[boxedAreaClass, borderOf(errors.length > 0)]"
          @input="emit('typed', path)"
        ></textarea>
        <FieldFaults :id="errorId" :lines="errors" />
      </div>
    </div>
  </CaseByNode>
</template>
