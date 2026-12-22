<script setup lang="ts">
import { lineIconClass } from '../style'
import { computed, ref } from 'vue'
import { dataNames, lacksNode, nodesOf } from '../cases/graph'
import { newRule, type Rule } from '../cases/form'
import { CASES } from '../cases/page'
import type { Graph } from '../graph/edit'
import { controlOf, errorClass, noteClass, rowButtonClass } from './fields/style'
import ValueRows from './fields/ValueRows.vue'
import NodeSelect from './NodeSelect.vue'
import { removedAt } from '../plain'
import { focusAfter } from '../navigation'
import { reportInvalid } from './fields/faults'
import { pathId } from './fields/ids'

/**
 * The outputs the judge is not asked about, a row a rule: "Outputs whose" a key of the output, "is one of" its values. A key is
 * offered to one rule. The nodes are those of the newest version; a stored key or node it lacks stays, said so.
 */
const props = defineProps<{ id: string; rules: Rule[]; graph: Graph | null; number: number | null }>()
const emit = defineEmits<{ update: [rules: Rule[]]; invalid: [invalid: boolean] }>()

const ENDED = 'ended_at'
const KEYS = computed(() => [{ key: ENDED, words: 'where it ended' }, { key: 'text', words: 'its text' }, ...dataNames(props.graph, null).map((name) => ({ key: name, words: name }))])
const nodes = computed(() => nodesOf(props.graph))

const offeredTo = (rule: Rule): { key: string; words: string }[] => KEYS.value.filter((one) => one.key === rule.of || !props.rules.some((other) => other !== rule && other.of === one.key))
const lacks = (rule: Rule): boolean => !KEYS.value.some((one) => one.key === rule.of)
const free = computed(() => KEYS.value.find((one) => !props.rules.some((rule) => rule.of === one.key)) ?? null)
const sent = (rule: Rule): string[] => rule.values.filter((value) => value !== '')
const bare = (rule: Rule): boolean => sent(rule).length === 0
const slot = (rule: Rule): string => `${props.id}-${rule.key}`
const linkOf = (rule: Rule): string => pathId(props.id, rule.of)

const change = (rule: Rule, next: Partial<Rule>): void => emit('update', props.rules.map((one) => (one === rule ? { ...one, ...next } : one)))

function add(): void {
  if (free.value === null) {
    return
  }

  const rule = newRule(free.value.key)

  emit('update', [...props.rules, rule])
  focusAfter(`${slot(rule)}-of`)
}

function remove(rule: Rule): void {
  emit('update', props.rules.filter((one) => one !== rule))
  focusAfter(`${props.id}-add`)
}

function setNode(rule: Rule, at: number, node: string): void {
  change(rule, { values: rule.values.map((value, place) => (place === at ? node : value)) })
}

function removeNode(rule: Rule, at: number): void {
  change(rule, { values: removedAt(rule.values, at) })
}

const unfinished = computed(() => props.rules.some(bare))
reportInvalid(() => unfinished.value, (invalid) => emit('invalid', invalid))
</script>

<template>
  <div class="flex min-w-0 flex-col gap-3">
    <fieldset v-for="(rule, place) in rules" :id="linkOf(rule)" :key="rule.key" class="m-0 flex min-w-0 flex-col gap-2 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
      <legend class="px-1 text-[13px] font-semibold leading-[18px]">Rule {{ place + 1 }}</legend>
      <div class="flex min-w-0 flex-col gap-1">
        <label :for="`${slot(rule)}-of`" class="text-[12px] font-medium leading-4 text-muted">Outputs whose</label>
        <select :id="`${slot(rule)}-of`" :class="[controlOf('w-auto'), 'max-w-full cursor-pointer border-line-strong']" @change="change(rule, { of: ($event.target as HTMLSelectElement).value })">
          <option v-for="one in offeredTo(rule)" :key="one.key" :value="one.key" :selected="one.key === rule.of">{{ one.words }}</option>
          <optgroup v-if="lacks(rule)" label="Stored in this judge">
            <option :value="rule.of" selected>{{ rule.of }} (not named by {{ number === null ? 'any version' : `version ${number}` }})</option>
          </optgroup>
        </select>
      </div>
      <div v-if="rule.of === ENDED" role="group" :aria-labelledby="`${slot(rule)}-is-label`" class="flex min-w-0 flex-col gap-1.5">
        <span :id="`${slot(rule)}-is-label`" class="text-[12px] font-medium leading-4 text-muted">is one of</span>
        <div v-for="(value, at) in rule.values" :key="at" class="flex min-w-0 flex-col gap-1">
          <div class="flex min-w-0 flex-col items-stretch gap-1.5 sm:flex-row sm:items-center sm:gap-2">
            <div class="min-w-0 sm:w-[200px] sm:flex-none">
              <NodeSelect :id="`${slot(rule)}-node-${at}`" :value="value" :nodes="nodes" none="Choose a node" stored="Stored in this judge" :lacking="CASES.notNodeOf(number)" :aria-label="CASES.ruleNode(at + 1, place + 1)" :aria-describedby="lacksNode(nodes, value) ? `${slot(rule)}-node-${at}-lacks` : undefined" bare @update="setNode(rule, at, $event)" />
            </div>
            <button type="button" :aria-label="`Remove ${value === '' ? 'this node' : value} from rule ${place + 1}`" :class="[rowButtonClass, 'self-start']" @click="removeNode(rule, at)">Remove</button>
          </div>
          <p v-if="lacksNode(nodes, value)" :id="`${slot(rule)}-node-${at}-lacks`" :class="[noteClass, 'text-muted']">{{ CASES.nodeLack(value, number) }}</p>
        </div>
        <div>
          <button :id="`${slot(rule)}-add-node`" type="button" :class="rowButtonClass" @click="change(rule, { values: [...rule.values, ''] })">Add a node</button>
        </div>
      </div>
      <ValueRows v-else :id="`${slot(rule)}-values`" :values="rule.values" label="is one of" :opened="rule.values.length === 0" mono fixed add="Add a value" :named="`rule ${place + 1}`" @update="change(rule, { values: $event })" />
      <p v-if="bare(rule)" :class="errorClass">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" :class="lineIconClass"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
        <span class="min-w-0 [overflow-wrap:anywhere]">Add a value, or remove the rule.</span>
      </p>
      <div>
        <button type="button" :aria-label="`Remove rule ${place + 1}`" :class="rowButtonClass" @click="remove(rule)">Remove</button>
      </div>
    </fieldset>
    <div>
      <button :id="`${id}-add`" type="button" :aria-disabled="free === null ? 'true' : undefined" :class="[rowButtonClass, free === null ? 'cursor-not-allowed text-muted' : '']" @click="add">Add a rule</button>
    </div>
  </div>
</template>
