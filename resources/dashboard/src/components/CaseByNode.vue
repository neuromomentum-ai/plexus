<script setup lang="ts" generic="Row, Node extends { id: string; rows: Row[] }">
import FieldFaults from './FieldFaults.vue'
import FormSection from './FormSection.vue'
import type { CaseFaultProps, CasePartEmits, CasePartProps } from '../cases/partProps'
import { focusAfter, focusControlAfter } from '../navigation'
import { faultAria } from './fields/ids'
import { noteClass } from './fields/style'
import { formButtonClass, linkButtonClass, wrapClass } from '../style'

/**
 * A part of a case's form that gives each of some nodes its rows in order: the node's head, each row under its legend
 * with "Remove", and the button that adds one. The slot draws a row's fields at its `path`. The form is the page's,
 * changed in place; `faults`, `idOf`, `typed` and `moved` are as in CaseFields.
 */
const props = defineProps<CaseFaultProps & Pick<CasePartProps<unknown>, 'note'> & {
  /** The case's key, which every path of the part begins with. */
  part: 'approvals' | 'subflows'
  nodes: Node[]
  words: { heading: string; intro: string; remove: string; removeLabel: (n: number, node: string) => string; add: string }
  /** What stands beside a node's id. */
  typeOf: (node: Node) => string
  legendOf: (n: number, row: Row) => string
  /** A row as "Add" makes it. */
  made: () => Row
}>()

const emit = defineEmits<CasePartEmits>()

defineSlots<{
  default: (row: { row: Row; path: string; errors: string[]; errorId: string; invalid: 'true' | undefined; described: string | undefined }) => unknown
}>()

const pathOf = (node: string, at: number): string => `${props.part}.${node}.${at}`
const errorsOf = (path: string): string[] => props.faults[path] ?? []
const { errorId, invalid, described } = faultAria((path) => props.idOf(path), errorsOf)
/** What the slot draws a row's field by. */
const fieldAt = (path: string) => ({ path, errors: errorsOf(path), errorId: errorId(path), invalid: invalid(path), described: described(path) })
const rowId = (node: string, at: number) => `${props.idOf(pathOf(node, at))}-row`
const partId = (node: string, part: 'node' | 'add') => `${props.idOf(`${props.part}.${node}`)}-${part}`

function add(node: Node): void {
  node.rows.push(props.made())
  emit('typed', props.part)
  focusControlAfter(rowId(node.id, node.rows.length - 1))
}

function remove(node: Node, at: number): void {
  node.rows.splice(at, 1)
  emit('moved', `${props.part}.${node.id}`)
  emit('typed', props.part)
  focusAfter(partId(node.id, 'add'))
}
</script>

<template>
  <FormSection :id="idOf(part)" :heading="words.heading" focusable :described-by="described(part)" :lead="words.intro">
    <template #lead>
      <FieldFaults :id="errorId(part)" :lines="errorsOf(part)" />
    </template>
    <div v-for="node in nodes" :key="node.id" role="group" :aria-labelledby="partId(node.id, 'node')" class="flex min-w-0 flex-col gap-3">
      <div class="flex min-w-0 flex-wrap items-baseline gap-x-2.5 gap-y-1 border-t border-line pt-3">
        <h3 :id="partId(node.id, 'node')" class="m-0 font-mono text-sm font-medium leading-5" :class="wrapClass">{{ node.id }}</h3>
        <span class="text-muted" :class="wrapClass">{{ typeOf(node) }}</span>
      </div>
      <fieldset
        v-for="(row, at) in node.rows"
        :id="rowId(node.id, at)"
        :key="at"
        :class="['m-0 flex min-w-0 flex-col gap-2 border-0 p-0', at > 0 ? 'border-t border-solid border-line pt-3' : '']"
      >
        <legend class="float-left mb-1 w-full p-0 font-semibold">{{ legendOf(at + 1, row) }}</legend>
        <slot :row="row" v-bind="fieldAt(pathOf(node.id, at))" />
        <div>
          <button type="button" :aria-label="words.removeLabel(at + 1, node.id)" :class="linkButtonClass" @click="remove(node, at)">{{ words.remove }}</button>
        </div>
      </fieldset>
      <div>
        <button :id="partId(node.id, 'add')" type="button" :class="formButtonClass" @click="add(node)">{{ words.add }}</button>
      </div>
    </div>
    <p v-if="note !== undefined" :class="[noteClass, 'text-muted']">{{ note }}</p>
  </FormSection>
</template>
