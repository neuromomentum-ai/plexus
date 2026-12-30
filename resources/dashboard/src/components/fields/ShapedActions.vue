<script setup lang="ts">
import { computed, ref } from 'vue'
import { pathWords } from '../../format'
import { focusAfter, typedValue } from '../../navigation'
import { emptyQuoted, keyMaker, patched, removedAt } from '../../plain'
import type { Offered } from '../../values/offered'
import {
  ACTION_WORDS,
  actionOf,
  actionsOffered,
  actionWords,
  fieldsOffered,
  JOINS,
  joinWords,
  mayAdd,
  newAction,
  type Action,
  type ActionKind,
} from '../../values/shaped'
import { useFaults } from './faults'
import FieldBox from './FieldBox.vue'
import NumberField from './NumberField.vue'
import {
  borderOf,
  controlClass,
  controlOf,
  fieldSubheadClass,
  groupedClass,
  noteClass,
  shortClass,
  wideButtonClass,
} from './style'
import { provideRowPlaces } from './unsent'
import { rowId } from './values'

/**
 * What is done with a chosen list, an action after another. `at` is what the server's sentences call the value,
 * `problems` those sentences, `problemsId` the element that shows them, and `source` the list as the value list
 * offers it.
 */
const props = defineProps<{
  id: string
  at: string
  then: readonly Action[]
  source: Offered | null
  problems: string[]
  problemsId: string
}>()
const emit = defineEmits<{ update: [then: Action[]]; invalid: [invalid: boolean] }>()

interface Row {
  key: number
  action: Action
  /** A join with a text of your own, also while that text is one of those offered. */
  own: boolean
}

const OWN = 'a text of your own'
const NO_FIELDS = 'The items of this list have no known fields, so a field cannot be chosen.'
const HOW_MANY = { key: 'first', label: 'How many', kind: 'number' } as const

const nextKey = keyMaker()
const rowOf = (action: Action): Row => ({
  key: nextKey(),
  action,
  own: 'join' in action && joinWords(action.join) === null,
})

const rows = ref<Row[]>(props.then.map(rowOf))
const actions = computed(() => rows.value.map((row) => row.action))
const offered = computed(() => rows.value.map((_, at) => actionsOffered(actions.value, at)))
const fields = computed(() => fieldsOffered(props.source))
/** The action under whose choice stands that no field is known, by place; -1 for none. */
const saysNone = computed(() =>
  fields.value === 'none' ? offered.value.findIndex((kinds) => kinds.includes('take')) : -1,
)

const faults = useFaults((invalid) => emit('invalid', invalid))

provideRowPlaces(
  () => `${props.id}--row-`,
  () => rows.value.map((row) => row.key),
)

const boxId = (row: Row, box: string): string => `${rowId(props.id, row.key)}-${box}`
const kindOf = (action: Action): ActionKind => Object.keys(action)[0] as ActionKind

function edit(next: Row[]): void {
  rows.value = next
  emit('update', actions.value)
}

const change = (row: Row, action: Action, own = false): void => edit(patched(rows.value, row.key, { action, own }))

/** Whether a field can be taken: one is offered, or the action is a take already. */
const mayTake = (action: Action): boolean => Array.isArray(fields.value) || 'take' in action

function turn(row: Row, kind: ActionKind): void {
  if (kind === 'take' && !mayTake(row.action)) {
    return
  }

  faults.mark(String(row.key), false)
  change(row, actionOf(kind, fields.value))
}

function joined(row: Row, words: string): void {
  change(row, { join: JOINS.find((join) => join.words === words)?.text ?? '' }, words === OWN)
}

/** The fields a take is offered, with the stored one last where it is not among them. */
function choicesFor(path: string): { path: string; words: string }[] {
  const known = Array.isArray(fields.value) ? fields.value : []

  return known.some((field) => field.path === path) ? known : [...known, { path, words: pathWords(path.split('.')) }]
}

/** Whether the server says that the items have no such field. */
const isRefused = (path: string): boolean =>
  props.problems.some((problem) => problem.startsWith(`${props.at} takes the field ${path}, and the items of `))

/** What a screen reader calls an action's Remove. */
function removeName(action: Action): string {
  const { words, own } = actionWords(action)

  return own === null ? `Remove ${words}` : `Remove ${words} ${emptyQuoted(own)}`
}

function add(): void {
  const row = rowOf(newAction(actionsOffered(actions.value, rows.value.length), fields.value))

  edit([...rows.value, row])
  focusAfter(boxId(row, 'action'))
}

/** The focus goes to the button that adds, or to the last action where nothing can be added. */
function remove(index: number): void {
  faults.mark(String(rows.value[index]!.key), false)
  edit(removedAt(rows.value, index))
  focusAfter(mayAdd(actions.value) ? `${props.id}-add` : boxId(rows.value.at(-1)!, 'action'))
}
</script>

<template>
  <div role="group" :aria-labelledby="`${id}-head`" class="flex min-w-0 flex-col gap-2">
    <div class="flex min-w-0 flex-col gap-1">
      <span :id="`${id}-head`" :class="fieldSubheadClass">Then</span>
      <div v-if="rows.length > 0" :class="groupedClass">
        <div v-for="(row, index) in rows" :key="row.key" class="flex min-w-0 flex-col gap-1">
          <select
            :id="boxId(row, 'action')"
            aria-label="Action"
            :aria-describedby="index === saysNone ? `${id}-none` : undefined"
            :class="[controlClass, borderOf(false), 'cursor-pointer']"
            @change="turn(row, typedValue($event) as ActionKind)"
          >
            <option
              v-for="kind in offered[index]"
              :key="kind"
              :value="kind"
              :selected="kind === kindOf(row.action)"
              :disabled="kind === 'take' && !mayTake(row.action)"
            >{{ ACTION_WORDS[kind] }}</option>
          </select>
          <p v-if="index === saysNone" :id="`${id}-none`" :class="[noteClass, 'text-muted']">{{ NO_FIELDS }}</p>

          <select
            v-if="'take' in row.action"
            :id="boxId(row, 'field')"
            aria-label="Field"
            :aria-invalid="isRefused(row.action.take) ? 'true' : undefined"
            :aria-describedby="isRefused(row.action.take) ? problemsId : undefined"
            :class="[controlClass, borderOf(isRefused(row.action.take)), 'cursor-pointer']"
            @change="change(row, { take: typedValue($event) })"
          >
            <option
              v-for="field in choicesFor(row.action.take)"
              :key="field.path"
              :value="field.path"
              :selected="field.path === row.action.take"
            >{{ field.words }}</option>
          </select>

          <!-- The number follows its action's words, so its label is said and not drawn. -->
          <NumberField
            v-else-if="'first' in row.action"
            :id="boxId(row, 'first')"
            class="[&_label]:sr-only"
            :field="HOW_MANY"
            :value="row.action.first"
            described-by=""
            :min="1"
            short
            whole
            @update="change(row, { first: $event as number })"
            @invalid="faults.mark(String(row.key), $event)"
          />

          <FieldBox v-else-if="'join' in row.action" :id="boxId(row, 'join')" label="With">
            <div class="flex min-w-0 gap-2">
              <select
                :id="boxId(row, 'join')"
                :class="[controlClass, borderOf(false), 'cursor-pointer']"
                @change="joined(row, typedValue($event))"
              >
                <option
                  v-for="join in JOINS"
                  :key="join.words"
                  :value="join.words"
                  :selected="!row.own && join.text === row.action.join"
                >{{ join.words }}</option>
                <option :value="OWN" :selected="row.own">{{ OWN }}</option>
              </select>
              <input
                v-if="row.own"
                :id="boxId(row, 'own')"
                type="text"
                aria-label="Your text"
                :value="row.action.join"
                autocomplete="off"
                :class="[controlOf(shortClass), borderOf(false), 'flex-none']"
                @input="change(row, { join: typedValue($event) }, true)"
              />
            </div>
          </FieldBox>

          <div>
            <button
              type="button"
              :aria-label="removeName(row.action)"
              :class="wideButtonClass"
              @click="remove(index)"
            >Remove</button>
          </div>
        </div>
      </div>
    </div>

    <div v-if="mayAdd(actions)">
      <button :id="`${id}-add`" type="button" :class="wideButtonClass" @click="add">Add an action</button>
    </div>
  </div>
</template>
