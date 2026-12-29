<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { sameConfig } from '../../graph/edit'
import type { Field } from '../../types'
import { faults, holdsKeyBesideLabels, listed, moved, soundClass, soundName, storedNames, written, type ClassRow } from './classes'
import { useFaults } from './faults'
import StoredOnly from './StoredOnly.vue'
import { borderOf, controlClass, labelClass, noteClass, wideButtonClass } from './style'
import { keyMaker, patched } from '../../plain'
import { focusAfter, typedValue } from '../../navigation'
import { useStored } from './stored'
import ErrorLine from '../ErrorLine.vue'
import { heldFrom, heldText, rowsWith, useUnsent, untouched } from './unsent'

/**
 * A classify node's classes, a box a class with its labels and what each means. A class nobody changed is written as
 * stored; one rows cannot draw is shown as stored. `renamed` and `named` say which whole names moved to which, before
 * the update they belong to: a label's edge follows it, and a class's route.
 */
const props = defineProps<{
  field: Field
  value: unknown
  id: string
  describedBy: string
  /** Said under the field's label, above the classes. */
  help: string | null
  stops: string[]
  route: string | null
  /** The ports the node's edges leave by, as the canvas holds them: a label of the routing class moves onto none no label holds. */
  taken: string[]
  /** The classes the stored version holds: a row drawn from one of them whose name is not whole is written under it. */
  was?: unknown
}>()
const emit = defineEmits<{
  update: [value: unknown]
  invalid: [invalid: boolean]
  renamed: [renamed: { class: string; moves: { from: string; to: string }[] }]
  named: [named: { from: string; to: string | null }[]]
}>()

type Label = ClassRow['labels'][number]

const MOST = 20

const nextKey = keyMaker()
const rows = ref<ClassRow[]>([])
const { stored, restart } = useStored(false, () => {
  rows.value = []
  given = undefined
  sent = { value: undefined }
  emit('update', undefined)
})
/** The value the rows were drawn from: what they write where nothing changed. */
let given: unknown = undefined
/** What the rows last sent: the same value given back, as a copy too, leaves them as they are. */
let sent: { value: unknown } | null = null
/** The last whole name of each class and each label, by its row's key: the name its route or its edge is on. */
const classLast = new Map<string, string>()
const labelLast = new Map<string, string>()
/** The name the stored version holds for each class and each label drawn, by its row's key. */
let back = storedNames([], undefined, undefined)

function drawFrom(value: unknown): void {
  const read = listed(value)

  given = value
  sent = null
  stored.value = read === null
  rows.value = read ?? []
  classLast.clear()
  labelLast.clear()
  moved(rows.value, classLast, soundClass)
  rows.value.forEach((row) => moved(row.labels, labelLast))
  back = storedNames(rows.value, value, props.was)
}

drawFrom(props.value)

watch(
  () => props.value,
  (now) => {
    if (sent === null || !sameConfig(now, sent.value)) {
      drawFrom(now)
    }
  },
)

/** The reason rows cannot draw the stored value, said only where it is true of it. */
const why = computed(() => (holdsKeyBesideLabels(props.value) ? 'A class holds a key beside its labels.' : undefined))

const said = computed(() => (stored.value ? new Map<string, string>() : faults(rows.value, props.stops, props.route)))
const holder = useFaults((invalid) => emit('invalid', invalid))

/** A row or a label as held: with the last whole name its route or edge is on, and the name the stored version holds. */
type Names = { last?: string; back?: string }
type HeldClass = Names & { name: string; labels: (Names & { name: string; meaning: string })[] }

const isHeld = (held: unknown): held is HeldClass[] => rowsWith<HeldClass>('name')(held) && held.every((row) => rowsWith('name', 'meaning')(row.labels))

const unsent = useUnsent(() => props.id)
const restored = heldFrom(unsent.was(), isHeld)

/** The key a held row or label is drawn under anew, its two names put where the keys of the others are. */
function named(one: Names, last: Map<string, string>, stored: Map<string, string>): string {
  const key = `n${nextKey()}`

  if (one.last !== undefined) {
    last.set(key, one.last)
  }

  if (one.back !== undefined) {
    stored.set(key, one.back)
  }

  return key
}

if (restored !== null && !stored.value) {
  classLast.clear()
  labelLast.clear()
  back = { classes: new Map(), labels: new Map() }
  rows.value = restored.map((row) => ({
    key: named(row, classLast, back.classes),
    name: row.name,
    labels: row.labels.map((label) => ({ key: named(label, labelLast, back.labels), name: label.name, meaning: label.meaning })),
  }))
}

function held(): HeldClass[] {
  return rows.value.map((row) => ({
    name: row.name,
    last: classLast.get(row.key),
    back: back.classes.get(row.key),
    labels: row.labels.map((label) => ({ name: label.name, meaning: label.meaning, last: labelLast.get(label.key), back: back.labels.get(label.key) })),
  }))
}

/** The classes without the labels, and then the classes, still as they are added. */
function typedClasses(): ClassRow[] {
  const blank = { name: '', meaning: '', last: undefined, back: undefined }
  const typed = (label: Label): boolean =>
    !untouched({ name: label.name, meaning: label.meaning, last: labelLast.get(label.key), back: back.labels.get(label.key) }, blank)

  return rows.value
    .map((row) => ({ ...row, labels: row.labels.filter(typed) }))
    .filter((row) => !untouched({ name: row.name, labels: row.labels, last: classLast.get(row.key), back: back.classes.get(row.key) }, { name: '', labels: [], last: undefined, back: undefined }))
}

unsent.hold(() => (holder.said.value && faults(typedClasses(), props.stops, props.route).size > 0 ? heldText(held()) : null))

/** The holder's faults are those said now: one of a row that is gone leaves with it. */
function report(): void {
  holder.keep((key) => said.value.has(key))
  for (const key of said.value.keys()) {
    holder.mark(key, true)
  }
}

watch(said, report)
onMounted(report)

/** The rows changed: the names that moved are said, then what the rows write, where it changed. */
function change(next: ClassRow[], removed: ClassRow | null = null): void {
  const before = sent === null ? written(rows.value, given, classLast, labelLast) : sent.value
  const classMoves: { from: string; to: string | null }[] = []

  if (removed !== null) {
    const was = classLast.get(removed.key)

    if (was !== undefined) {
      classMoves.push({ from: was, to: null })
    }

    classLast.delete(removed.key)
    removed.labels.forEach((label) => labelLast.delete(label.key))
  }

  classMoves.push(...moved(next, classLast, soundClass, [], back.classes))

  const renamed = next.flatMap((row) => {
    const moves = moved(row.labels, labelLast, soundName, classLast.get(row.key) === props.route ? props.taken : [], back.labels)
    const name = classLast.get(row.key)

    return moves.length > 0 && name !== undefined ? [{ class: name, moves }] : []
  })
  const now = written(next, given, classLast, labelLast)

  rows.value = next

  if (!sameConfig(now, before)) {
    if (classMoves.length > 0) {
      emit('named', classMoves)
    }

    renamed.forEach((one) => emit('renamed', one))
    sent = { value: now }
    emit('update', now)
  }
}

const withRow = (row: ClassRow, made: Partial<ClassRow>): ClassRow[] => patched(rows.value, row.key, made)
const withLabel = (row: ClassRow, label: Label, made: Partial<Label>): ClassRow[] => withRow(row, { labels: patched(row.labels, label.key, made) })
const blankLabel = (): Label => ({ key: `n${nextKey()}`, name: '', meaning: '' })

function addClass(): void {
  const row: ClassRow = { key: `n${nextKey()}`, name: '', labels: [blankLabel(), blankLabel()] }

  change([...rows.value, row])
  focusAfter(`${classId(row)}-name`)
}

function removeClass(row: ClassRow): void {
  change(
    rows.value.filter((one) => one.key !== row.key),
    row,
  )
  focusAfter(`${props.id}-add`)
}

function addLabel(row: ClassRow): void {
  const label = blankLabel()

  change(withRow(row, { labels: [...row.labels, label] }))
  focusAfter(`${labelId(label)}-name`)
}

function removeLabel(row: ClassRow, label: Label): void {
  labelLast.delete(label.key)
  change(withRow(row, { labels: row.labels.filter((one) => one.key !== label.key) }))
  focusAfter(`${classId(row)}-add`)
}

// Ids by the row's own key, never by a name typed: `--class-` and `--label-` keep a class's apart from a label's.
const classId = (row: ClassRow): string => `${props.id}--class-${row.key}`
const labelId = (label: Label): string => `${props.id}--label-${label.key}`
const faultOf = (key: string): string | null => said.value.get(key) ?? null
const describedOf = (key: string, id: string): string | undefined => (faultOf(key) === null ? undefined : `${id}-error`)
const headingId = `${props.id}-label`
const helpId = `${props.id}-help`
</script>

<template>
  <div v-if="stored" class="flex min-w-0 flex-col gap-1">
    <StoredOnly :id="id" :label="field.label" :value="value" :problems="[]" :why="why" @restart="restart" />
    <p v-if="help !== null" :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>
  </div>
  <div v-else :id="id" role="group" :aria-labelledby="headingId" :aria-describedby="describedBy || undefined" class="flex min-w-0 flex-col gap-2.5">
    <span :id="headingId" :class="labelClass">{{ field.label }}</span>
    <p v-if="help !== null" :id="helpId" :class="[noteClass, 'text-muted']">{{ help }}</p>
    <fieldset v-for="(row, index) in rows" :id="classId(row)" :key="row.key" data-inner class="m-0 min-w-0 rounded-lg border border-solid border-line px-3 pb-3 pt-1">
      <legend class="max-w-full px-1 text-[13px] font-semibold leading-[18px] text-ink [overflow-wrap:anywhere]">{{ row.name === '' ? `Class ${index + 1}` : row.name }}</legend>
      <div class="flex min-w-0 flex-col gap-3">
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="`${classId(row)}-name`" :class="labelClass">Name</label>
          <input
            :id="`${classId(row)}-name`"
            type="text"
            :value="row.name"
            :aria-invalid="faultOf(row.key) === null ? undefined : 'true'"
            :aria-describedby="describedOf(row.key, `${classId(row)}-name`)"
            autocomplete="off"
            spellcheck="false"
            :class="[controlClass, borderOf(faultOf(row.key) !== null), 'font-mono']"
            @input="change(withRow(row, { name: typedValue($event) }))"
          />
          <ErrorLine v-if="faultOf(row.key) !== null" :id="`${classId(row)}-name-error`">{{ faultOf(row.key) }}</ErrorLine>
        </div>
        <div role="group" :aria-labelledby="`${classId(row)}-labels`" :aria-describedby="describedOf(`${row.key}/labels`, `${classId(row)}-labels`)" class="flex min-w-0 flex-col gap-1.5 border-0 border-l-2 border-solid border-line pl-2.5">
          <span :id="`${classId(row)}-labels`" :class="labelClass">Its labels</span>
          <div v-for="(label, at) in row.labels" :key="label.key" class="flex min-w-0 flex-col gap-1 rounded-lg border border-solid border-line bg-ground p-2">
            <!-- The label's name and its Remove on one row, what it means under them. -->
            <div class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-end gap-2">
              <div class="flex min-w-0 flex-col gap-1">
                <label :for="`${labelId(label)}-name`" :class="labelClass">Label</label>
                <input
                  :id="`${labelId(label)}-name`"
                  type="text"
                  :value="label.name"
                  :aria-invalid="faultOf(label.key) === null ? undefined : 'true'"
                  :aria-describedby="describedOf(label.key, `${labelId(label)}-name`)"
                  autocomplete="off"
                  spellcheck="false"
                  :class="[controlClass, borderOf(faultOf(label.key) !== null), 'font-mono']"
                  @input="change(withLabel(row, label, { name: typedValue($event) }))"
                />
              </div>
              <div class="flex h-8 items-center">
                <button type="button" :aria-label="`Remove label ${at + 1} of class ${index + 1}`" :class="wideButtonClass" @click="removeLabel(row, label)">Remove</button>
              </div>
            </div>
            <ErrorLine v-if="faultOf(label.key) !== null" :id="`${labelId(label)}-name-error`">{{ faultOf(label.key) }}</ErrorLine>
            <div class="flex min-w-0 flex-col gap-1">
              <label :for="`${labelId(label)}-meaning`" :class="labelClass">It means</label>
              <input
                :id="`${labelId(label)}-meaning`"
                type="text"
                :value="label.meaning"
                :aria-invalid="faultOf(`${label.key}/meaning`) === null ? undefined : 'true'"
                :aria-describedby="describedOf(`${label.key}/meaning`, `${labelId(label)}-meaning`)"
                autocomplete="off"
                :class="[controlClass, borderOf(faultOf(`${label.key}/meaning`) !== null)]"
                @input="change(withLabel(row, label, { meaning: typedValue($event) }))"
              />
              <ErrorLine v-if="faultOf(`${label.key}/meaning`) !== null" :id="`${labelId(label)}-meaning-error`">{{ faultOf(`${label.key}/meaning`) }}</ErrorLine>
            </div>
          </div>
          <ErrorLine v-if="faultOf(`${row.key}/labels`) !== null" :id="`${classId(row)}-labels-error`">{{ faultOf(`${row.key}/labels`) }}</ErrorLine>
          <div v-if="row.labels.length < MOST">
            <button :id="`${classId(row)}-add`" type="button" :class="wideButtonClass" @click="addLabel(row)">Add a label to {{ row.name === '' ? `class ${index + 1}` : row.name }}</button>
          </div>
        </div>
        <div>
          <button type="button" :aria-label="`Remove class ${index + 1}`" :class="wideButtonClass" @click="removeClass(row)">Remove</button>
        </div>
      </div>
    </fieldset>
    <div>
      <button :id="`${id}-add`" type="button" :class="wideButtonClass" @click="addClass">Add a class</button>
    </div>
  </div>
</template>
