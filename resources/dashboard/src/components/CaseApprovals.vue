<script setup lang="ts">
import { nextTick } from 'vue'
import { APPROVALS, type ApprovalsForm } from '../cases/approvals'
import FieldFaults from './FieldFaults.vue'
import { borderOf } from './fields/style'

/**
 * What the person answers at each approval node, in a case's form: the node's answers in turn, each a choice and a note.
 * The form is the page's, changed in place; `faults`, `idOf`, `typed` and `moved` are as in CaseFields.
 */
const props = defineProps<{
  form: ApprovalsForm
  faults: Record<string, string[]>
  idOf: (path: string) => string
}>()

const emit = defineEmits<{ typed: [path: string]; moved: [prefix: string] }>()

const pathOf = (node: string, at: number): string => `approvals.${node}.${at}`
const errorsOf = (path: string): string[] => props.faults[path] ?? []
const errorId = (path: string) => `${props.idOf(path)}-error`
const described = (path: string) => (errorsOf(path).length > 0 ? errorId(path) : undefined)
const answerId = (node: string, at: number) => `${props.idOf(pathOf(node, at))}-answer`
const partId = (node: string, part: 'node' | 'add') => `${props.idOf(`approvals.${node}`)}-${part}`

async function focusOn(id: string): Promise<void> {
  await nextTick()
  document.getElementById(id)?.focus()
}

function add(node: ApprovalsForm['nodes'][number]): void {
  node.rows.push({ answer: 'yes', note: '', read: null })
  emit('typed', 'approvals')
  void focusOn(answerId(node.id, node.rows.length - 1))
}

function remove(node: ApprovalsForm['nodes'][number], at: number): void {
  node.rows.splice(at, 1)
  emit('moved', `approvals.${node.id}`)
  emit('typed', 'approvals')
  void focusOn(partId(node.id, 'add'))
}

const labelClass = 'font-semibold'
const inputClass = 'box-border h-9 w-full min-w-0 rounded-lg border border-solid bg-surface px-2.5 text-ink'
const areaClass = 'box-border block w-full min-w-0 resize-y rounded-lg border border-solid bg-surface px-2.5 py-2 text-ink'
const buttonClass = 'h-9 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink'
const linkButtonClass = 'cursor-pointer border-0 bg-transparent p-0 text-ink underline'
</script>

<template>
  <section :aria-labelledby="idOf('approvals')" class="flex min-w-0 flex-col gap-3 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4">
    <div class="flex flex-col gap-1">
      <h2 :id="idOf('approvals')" tabindex="-1" :aria-describedby="described('approvals')" class="m-0 text-base font-semibold leading-6">{{ APPROVALS.heading }}</h2>
      <p class="m-0 max-w-[80ch] text-muted">{{ APPROVALS.intro }}</p>
      <FieldFaults :id="errorId('approvals')" :lines="errorsOf('approvals')" />
    </div>
    <div v-for="node in form.nodes" :key="node.id" role="group" :aria-labelledby="partId(node.id, 'node')" class="flex min-w-0 flex-col gap-3">
      <div class="flex min-w-0 flex-wrap items-baseline gap-x-2.5 gap-y-1 border-t border-line pt-3">
        <h3 :id="partId(node.id, 'node')" class="m-0 min-w-0 font-mono text-sm font-medium leading-5 [overflow-wrap:anywhere]">{{ node.id }}</h3>
        <span class="text-muted">{{ APPROVALS.type }}</span>
      </div>
      <fieldset
        v-for="(row, at) in node.rows"
        :key="at"
        :class="['m-0 flex min-w-0 flex-col gap-2 border-0 p-0', at > 0 ? 'border-t border-solid border-line pt-3' : '']"
      >
        <legend class="float-left mb-1 w-full p-0 font-semibold">{{ APPROVALS.legend(at + 1, row.answer) }}</legend>
        <div class="grid min-w-0 grid-cols-[180px_minmax(0,1fr)] items-start gap-x-3 gap-y-2.5 max-sm:grid-cols-[minmax(0,1fr)]">
          <div class="flex min-w-0 flex-col gap-1">
            <label :for="answerId(node.id, at)" :class="labelClass">{{ APPROVALS.answer }}</label>
            <select :id="answerId(node.id, at)" v-model="row.answer" :class="[inputClass, 'border-line-strong']" @change="emit('typed', pathOf(node.id, at))">
              <option v-for="[value, words] in APPROVALS.options" :key="value" :value="value">{{ words }}</option>
            </select>
          </div>
          <div class="flex min-w-0 flex-col gap-1">
            <label :for="idOf(pathOf(node.id, at))" :class="labelClass">{{ APPROVALS.note }}</label>
            <textarea
              :id="idOf(pathOf(node.id, at))"
              v-model="row.note"
              rows="2"
              :aria-invalid="errorsOf(pathOf(node.id, at)).length > 0 ? 'true' : undefined"
              :aria-describedby="described(pathOf(node.id, at))"
              :class="[areaClass, borderOf(errorsOf(pathOf(node.id, at)).length > 0)]"
              @input="emit('typed', pathOf(node.id, at))"
            ></textarea>
            <FieldFaults :id="errorId(pathOf(node.id, at))" :lines="errorsOf(pathOf(node.id, at))" />
          </div>
        </div>
        <div>
          <button type="button" :aria-label="APPROVALS.removeLabel(at + 1, node.id)" :class="linkButtonClass" @click="remove(node, at)">{{ APPROVALS.remove }}</button>
        </div>
      </fieldset>
      <div>
        <button :id="partId(node.id, 'add')" type="button" :class="buttonClass" @click="add(node)">{{ APPROVALS.add }}</button>
      </div>
    </div>
  </section>
</template>
