<script setup lang="ts">
import { computed, h, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import { ApiError, failureOf, post, put } from '../api'
import { useLeaving } from '../leaving'
import { inputOf, notInBox, textOf } from '../runInput'
import { alsoGivenParts, changedPaths, formFieldsOf, inputFrom, stateFrom, unshown, untouchedAsRead, type FormState } from '../runInputForm'
import { cronFor, cronOf, nextWords, pickedOf, type Picked, type Repeats } from '../schedules/cron'
import { checkOutcome, type Entry, saveOutcome, scheduleBody, type ScheduleCheck, TIME, withEntry } from '../schedules/write'
import type { InputTakes } from '../types'
import type { InputField } from './fields/inputFields'
import InputForm from './InputForm.vue'
import RunInput from './RunInput.vue'
import { borderOf, errorClass, roomyControlClass, roomyLabelClass, roomyNoteClass } from './fields/style'
import { DIALOG_CLASS, useModal } from './modal'

/**
 * The form of a time: `open()` takes the time to edit or none, and `flows` when it asks first which flow it is for. The
 * server says the expression in words 300 ms after the last change, an older asking dropped. A save sends the whole list
 * the page gives for that flow, from its stamp, the input as the newest version asks. In flight, Escape does nothing.
 */
const props = defineProps<{
  entries: Entry[]
  stamp: string
  /** What the flow's newest version takes, and the number of the active one, which runs the time. */
  takes?: InputTakes | null
  runsNow?: number | null
}>()
const emit = defineEmits<{ saved: [name: string, slug: string, warnings: string[]]; stale: []; flow: [slug: string] }>()

type FlowChoice = { slug: string; name: string }

type Field = 'name' | 'cron' | 'timezone' | 'input' | 'on'
const FIELDS: readonly Field[] = ['name', 'cron', 'timezone', 'input', 'on']

const NO_CLOCK = 'Choose the time of day.'
const NO_DAY_OF_MONTH = 'Choose a day of the month, 1 to 31.'
const CHECK_WAIT = 300

/** A list of sentences, each under the field it is of, with the mark that is not the ink alone. */
const Problems = (given: { lines: string[]; id: string }) =>
  given.lines.length === 0
    ? null
    : h(
        'div',
        { id: given.id, class: 'flex flex-col gap-1' },
        given.lines.map((line) =>
          h('p', { class: errorClass }, [
            h('svg', { 'aria-hidden': 'true', width: 14, height: 14, viewBox: '0 0 14 14', class: 'mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]' }, [
              h('path', { d: 'M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1' }),
            ]),
            h('span', { class: 'min-w-0 [overflow-wrap:anywhere]' }, line),
          ]),
        ),
      )
Problems.props = ['lines', 'id']

const ids = useId()
const modal = useModal({
  // Held open while a save is in flight, or while the question stands.
  reopens: () => busy.value || (edited.value && !closingOk),
  // Escape when no save is in flight: a question when there are edits.
  escape: (event) => {
    if (edited.value) {
      const again = performance.now() - questionedAt < 250
      const yes = again ? false : window.confirm(TIME.closeQuestion)
      questionedAt = performance.now()

      if (!yes) {
        event.preventDefault()

        return
      }
    }

    closingOk = true
  },
  closing: stopAsking,
})
// The contents exist only while the dialog is open, so each opening starts from what the page read.
const { dialog, shown, busy } = modal
const flowSelect = ref<HTMLSelectElement | null>(null)
const nameInput = ref<HTMLInputElement | null>(null)
const atInput = ref<HTMLInputElement | null>(null)
const dayInput = ref<HTMLInputElement | null>(null)
const cronInput = ref<HTMLInputElement | null>(null)
const zoneSelect = ref<HTMLSelectElement | null>(null)
const switchInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const applicationBox = ref<HTMLElement | null>(null)
const runInput = ref<InstanceType<typeof RunInput> | null>(null)

const slug = ref('')
const flows = ref<FlowChoice[]>([])
const note = ref('')
const original = ref<string | null>(null)
const stored = ref<string | null>(null)
const picked = ref<Picked>(pickedOf('0 8 * * *'))
const name = ref('')
const zone = ref('UTC')
const typed = ref('')
// The input the time was stored with: the keys the box does not show go back with a save.
const storedInput = ref<Record<string, unknown>>({})
// The form of the newest version's list, where it names fields; the box where it names none.
const fields = computed(() => formFieldsOf(props.takes))
const inputForm = ref<InstanceType<typeof InputForm> | null>(null)
const inputBox = ref<HTMLElement | null>(null)
const state = ref<FormState>({})
// The paths of the form the person has changed since it opened.
const touched = ref<string[]>([])
// The flow and the list the form was drawn for.
let builtFor = { slug: '', list: 'null' }
// The sentences of the input's fields, by their paths: the stored input's misfit as the form opens, then a save's.
const inputProblems = ref<Record<string, string[]>>({})
/** The line of the stored keys the form does not show. */
const alsoGiven = computed(() => (fields.value === null ? null : alsoGivenParts(unshown(fields.value, storedInput.value), 'form')))
/** Whose list the form draws, and the version that runs the time where that is another. */
const whose = computed(() => {
  const newest = props.takes?.version

  if (fields.value === null || newest === undefined) {
    return null
  }

  return [TIME.fieldsOf(newest), ...(props.runsNow !== null && props.runsNow !== undefined && props.runsNow !== newest ? [TIME.runsNow(props.runsNow)] : [])].join(' ')
})
/** What the box says of the input: the save's sentences of it, and of its fields, which the box does not draw. */
const boxProblems = computed(() => [...problems.value.input, ...Object.values(inputProblems.value).flat()])
/** What the time would be given now, by the form or by the box. */
const given = (): Record<string, unknown> => (fields.value === null ? inputOf(typed.value, storedInput.value) : givenBy(fields.value))

/**
 * What the form of `list` gives. A stored time keeps each field the person has not touched as it was stored, so the
 * save's check refuses a value the list no longer takes.
 */
function givenBy(list: readonly InputField[]): Record<string, unknown> {
  if (original.value === null) {
    return inputFrom(list, state.value, storedInput.value)
  }

  if (touched.value.length === 0) {
    return storedInput.value
  }

  const written = inputFrom(list, state.value, storedInput.value)
  untouchedAsRead(list, written, storedInput.value, touched.value)

  return written
}

/** The form's state as the person changed it, each path whose state changed marked as theirs. */
function stateEdited(next: FormState): void {
  touched.value = [...new Set([...touched.value, ...changedPaths(state.value, next)])]
  state.value = next
  inputEdited()
}

// Another list: the form of the newest version's list, filled with what was given in the last one's. The same list
// read again leaves the form as it is.
watch(fields, (now, before) => {
  const list = JSON.stringify(now)

  if (!shown.value || (slug.value === builtFor.slug && list === builtFor.list)) {
    return
  }

  const carried = before === null ? inputOf(typed.value, storedInput.value) : givenBy(before)

  if (slug.value !== builtFor.slug || (before === null && typed.value !== textOf(storedInput.value))) {
    touched.value = (now ?? []).map((field) => field.name)
  }

  builtFor = { slug: slug.value, list }
  typed.value = textOf(carried)
  state.value = now === null ? {} : stateFrom(now, carried)
})

/** What is given changed: what was said of it goes. */
function inputEdited(): void {
  inputProblems.value = {}
  typedIn('input')
}
const on = ref(true)
const openedAs = ref('')
// The zone the form opened with, which stays the first of the zones offered.
const openedZone = ref('UTC')
const zoneKnown = ref(false)
// PHP's list of timezones, from the check's answer; kept for the next opening.
const zones = ref<string[]>([])
const problems = ref<Record<Field, string[]>>({ name: [], cron: [], timezone: [], input: [], on: [] })
const alert = ref<string | null>(null)
/** The host's own sentences, when its check refused the save: said above the fields, under the alert that names them. */
const application = ref<string[]>([])
// Closing the dialog is answered for: confirmed, saved, or nothing to lose.
let closingOk = false
/** When the reader last answered the question of closing: Escape in a time field is told to the dialog twice, and is asked once. */
let questionedAt = Number.NEGATIVE_INFINITY

const snapshot = (): string => JSON.stringify([slug.value, name.value, picked.value, zone.value, typed.value, state.value, on.value])
const edited = computed(() => shown.value && snapshot() !== openedAs.value)

useLeaving(() => (edited.value && !closingOk ? TIME.leaveQuestion : null))

/** The expression the pickers write now; null while they say none. */
const expression = computed(() => cronOf(picked.value))
const noDay = computed(() => picked.value.repeats === 'week' && picked.value.days.length === 0)

/** What is wrong with the pickers' own choice, said under their row: nothing is checked or sent while any is. */
const pickerProblems = computed(() => {
  const lines: string[] = []
  const now = picked.value

  if (now.repeats !== 'cron' && !/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(now.at)) {
    lines.push(NO_CLOCK)
  }

  if (noDay.value) {
    lines.push(TIME.noDay)
  }

  if (now.repeats === 'month' && !(Number.isInteger(now.dayOfMonth) && now.dayOfMonth >= 1 && now.dayOfMonth <= 31)) {
    lines.push(NO_DAY_OF_MONTH)
  }

  return lines
})

// The check of what is typed: the answer of the asking that was sent last, for the expression and zone it was sent for.
const checked = ref<{ cron: string; zone: string; result: ScheduleCheck | null } | null>(null)
let timer: ReturnType<typeof setTimeout> | null = null
let asking = 0

const answered = computed(() => {
  const read = checked.value

  return read !== null && read.cron === expression.value && read.zone === zone.value ? read : null
})
const checkProblems = computed(() => answered.value?.result?.problems ?? { cron: [], timezone: [] })

function stopAsking(): void {
  asking += 1

  if (timer !== null) {
    clearTimeout(timer)
    timer = null
  }
}

async function sendCheck(): Promise<void> {
  const cron = expression.value
  const where = zone.value
  const mine = ++asking

  if (!shown.value || cron === null) {
    return
  }

  let result: ScheduleCheck | null

  try {
    result = checkOutcome(200, await post<unknown>('schedules/check', { cron, timezone: where }))
  } catch (error) {
    result = error instanceof ApiError ? checkOutcome(error.status, error.body) : null
  }

  // An older asking is dropped: a newer one was sent, or the dialog was closed.
  if (mine !== asking || !shown.value) {
    return
  }

  if (result !== null) {
    zones.value = result.timezones

    // A new time starts from the browser's zone; PHP does not know every zone a browser names, and then it is UTC.
    if (original.value === null && !zoneKnown.value && zone.value === where && !result.timezones.includes(where)) {
      zoneKnown.value = true
      zone.value = 'UTC'
      openedZone.value = 'UTC'
      openedAs.value = snapshot()
      void sendCheck()

      return
    }

    zoneKnown.value = true
  }

  checked.value = { cron, zone: where, result }
}

/** Asks after a change of the expression or the zone, once the typing has paused. */
function ask(): void {
  stopAsking()

  if (shown.value && expression.value !== null) {
    timer = setTimeout(() => {
      timer = null
      void sendCheck()
    }, CHECK_WAIT)
  }
}

watch([expression, zone], ask)

/** The zones offered: the one the form opened with first (marked when PHP does not know it), then PHP's list. */
const zoneOptions = computed(() => {
  const first = openedZone.value
  const known = zones.value.length === 0 || zones.value.includes(first)

  return [{ value: first, label: known ? first : TIME.unknownZone(first) }, ...zones.value.filter((one) => one !== first).map((one) => ({ value: one, label: one }))]
})

const sentence = (words: string): string => (words.endsWith('.') ? words : `${words}.`)

const said = computed(() => {
  if (pickerProblems.value.length > 0 || expression.value === null) {
    return { kind: 'none' as const }
  }

  const read = answered.value

  if (read === null) {
    return { kind: 'reading' as const }
  }

  if (read.result === null) {
    return { kind: 'unread' as const }
  }

  if (read.result.problems.cron.length > 0 || read.result.problems.timezone.length > 0) {
    return { kind: 'none' as const }
  }

  return { kind: 'ok' as const, words: read.result.words, next: read.result.next, cron: expression.value }
})

const idOf = (part: string): string => `${ids}-${part}`
const described = (...parts: string[]): string | undefined => {
  const kept = parts.filter((part) => part !== '')

  return kept.length === 0 ? undefined : kept.join(' ')
}

/** The sentences of the pickers' row and of the cron field, as the check and the pickers say them, then the save's. */
const rowLines = computed(() => [...pickerProblems.value, ...(picked.value.repeats === 'cron' ? [] : [...checkProblems.value.cron, ...problems.value.cron])])
const cronLines = computed(() => (picked.value.repeats === 'cron' ? [...checkProblems.value.cron, ...problems.value.cron] : []))
const zoneLines = computed(() => [...checkProblems.value.timezone, ...problems.value.timezone])

/** What is typed again loses what the last save said of it. */
function typedIn(field: Field): void {
  if (problems.value[field].length > 0) {
    problems.value = { ...problems.value, [field]: [] }
  }
}

/** Takes back what the last save said. */
function forgetSave(): void {
  problems.value = { name: [], cron: [], timezone: [], input: [], on: [] }
  alert.value = null
  application.value = []
  inputProblems.value = {}
}

/** Another flow: what is typed stays, and what a save said of the other one goes. Not while a save is in flight. */
function chooseFlow(to: string): void {
  if (busy.value) {
    flowSelect.value!.value = slug.value

    return
  }

  slug.value = to
  forgetSave()
  emit('flow', to)
}

function repeat(to: Repeats): void {
  const now = picked.value

  if (to === 'cron') {
    picked.value = { ...now, repeats: 'cron', cron: expression.value ?? now.cron }
  } else if (now.repeats === 'cron') {
    const as = pickedOf(now.cron)

    picked.value = as.repeats === 'cron' ? { ...now, repeats: to, cron: '' } : { ...as, repeats: to, cron: '' }
  } else {
    picked.value = { ...now, repeats: to }
  }

  typedIn('cron')
}

function pickDay(day: number, ticked: boolean): void {
  const days = ticked ? [...new Set([...picked.value.days, day])] : picked.value.days.filter((one) => one !== day)

  picked.value = { ...picked.value, days: days.sort((a, b) => a - b) }
}

const browserZone = (): string => {
  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
  } catch {
    return 'UTC'
  }
}

async function open(what: { slug: string; entry: Entry | null; flows?: FlowChoice[]; note?: string; misfit?: Record<string, string[]> }): Promise<void> {
  // What the newest version takes comes with the page's props for this flow, which its next render sets; the focus is
  // given back to what held it when the form was asked for.
  const opener = document.activeElement
  await nextTick()
  slug.value = what.slug
  flows.value = what.flows ?? []
  note.value = what.note ?? ''
  original.value = what.entry?.name ?? null
  stored.value = what.entry?.cron ?? null
  name.value = what.entry?.name ?? ''
  picked.value = pickedOf(what.entry?.cron ?? '0 8 * * *')
  zone.value = what.entry?.timezone ?? browserZone()
  openedZone.value = zone.value
  // A stored zone is the host's to name; a new time's is the browser's, which the first answer confirms or replaces.
  zoneKnown.value = what.entry !== null
  storedInput.value = what.entry?.input ?? {}
  typed.value = textOf(storedInput.value)
  state.value = fields.value === null ? {} : stateFrom(fields.value, storedInput.value)
  touched.value = []
  builtFor = { slug: slug.value, list: JSON.stringify(fields.value) }
  on.value = what.entry?.on ?? true
  forgetSave()
  inputProblems.value = what.misfit ?? {}
  checked.value = null
  closingOk = false
  openedAs.value = snapshot()
  await modal.show(() => flowSelect.value ?? nameInput.value, opener)
  stopAsking()
  void sendCheck()
}

function dismiss(): void {
  if (busy.value || (edited.value && !window.confirm(TIME.closeQuestion))) {
    return
  }

  closingOk = true
  modal.close()
}

function focusFirst(): void {
  const first = FIELDS.find((field) => problems.value[field].length > 0 || (field === 'input' && Object.keys(inputProblems.value).length > 0))
  const targets: Record<Field, () => { focus: () => void } | null | undefined> = {
    name: () => nameInput.value,
    cron: () => (picked.value.repeats === 'cron' ? cronInput.value : picked.value.repeats === 'month' ? dayInput.value : atInput.value),
    timezone: () => zoneSelect.value,
    input: () => (fields.value === null ? runInput.value : (inputBox.value?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? inputForm.value)),
    on: () => switchInput.value,
  }

  ;(first === undefined ? alertBox.value : targets[first]())?.focus()
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  forgetSave()

  const to = slug.value
  const cron = cronFor(picked.value, stored.value)
  const input = given()

  if (cron === null || pickerProblems.value.length > 0) {
    await nextTick()
    ;(noDay.value ? dialog.value?.querySelector<HTMLElement>('fieldset input') : picked.value.repeats === 'month' ? dayInput.value : atInput.value)?.focus()

    return
  }

  const entry: Entry = { name: name.value, cron, timezone: zone.value, input, on: on.value }
  const list = withEntry(props.entries, original.value, entry)
  const place = list.indexOf(entry)

  busy.value = true
  let outcome: ReturnType<typeof saveOutcome>

  try {
    const answer = await put<unknown>(`flows/${encodeURIComponent(to)}/schedules`, scheduleBody(list, props.stamp))
    outcome = saveOutcome(200, answer, place)
  } catch (error) {
    const fault = failureOf(error)
    outcome = saveOutcome(fault.status, fault.body, place)
  }

  busy.value = false

  if (outcome.saved) {
    closingOk = true
    modal.close()
    emit('saved', entry.name, to, outcome.warnings)

    return
  }

  problems.value = outcome.fields
  inputProblems.value = outcome.inputs
  alert.value = outcome.alert
  application.value = outcome.application
  await nextTick()
  // The application's refusal stands above the fields and names none of them: the focus goes to it.
  if (application.value.length > 0) {
    applicationBox.value?.focus()
  } else {
    focusFirst()
  }

  if (outcome.stale) {
    emit('stale')
  }
}

onBeforeUnmount(stopAsking)

// `isOpen` says that the form is open: the page makes no read of its own meanwhile.
defineExpose({ open, isOpen: computed(() => shown.value) })

const fieldClass = [roomyControlClass, 'box-border']
const helpClass = [roomyNoteClass, 'text-muted']
const codeClass = 'font-mono text-[13px] [font-variant-ligatures:none]'
const buttonClass = 'min-h-[38px] cursor-pointer rounded-lg border border-solid font-semibold'
</script>

<template>
  <dialog
    ref="dialog"
    class="schedule-form"
    :class="[DIALOG_CLASS, 'w-[min(calc(100vw-2rem),496px)]']"
    :aria-labelledby="idOf('heading')"
    @cancel="modal.cancel"
    @close="modal.closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-3.5 px-6 py-[22px]" novalidate @submit.prevent="submit">
      <h2 :id="idOf('heading')" class="m-0 text-lg font-bold leading-[26px] [overflow-wrap:anywhere]">{{ flows.length > 0 ? TIME.add : TIME.heading(slug) }}</h2>

      <!-- The application's own check refused the save: its message, then each of its sentences, above every field. -->
      <div
        v-if="application.length > 0"
        ref="applicationBox"
        role="alert"
        tabindex="-1"
        class="flex min-w-0 flex-col gap-1 rounded-lg border border-fail-line bg-fail-tint px-3 py-2.5 text-[13px] text-fail-ink"
      >
        <p class="m-0 font-semibold [overflow-wrap:anywhere]">{{ alert }}</p>
        <ul class="m-0 flex list-disc flex-col gap-0.5 pl-5">
          <li v-for="(line, at) in application" :key="at" class="[overflow-wrap:anywhere]">{{ line }}</li>
        </ul>
      </div>

      <div v-if="flows.length > 0" class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('flow')" :class="roomyLabelClass">{{ TIME.flow }}</label>
        <select
          :id="idOf('flow')"
          ref="flowSelect"
          :value="slug"
          :aria-describedby="idOf('flow-help')"
          :class="[fieldClass, borderOf(false)]"
          @change="chooseFlow(($event.target as HTMLSelectElement).value)"
        >
          <option v-for="flow in flows" :key="flow.slug" :value="flow.slug">{{ flow.name }}</option>
        </select>
        <p :id="idOf('flow-help')" :class="helpClass">{{ note }}</p>
      </div>

      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('name')" :class="roomyLabelClass">{{ TIME.name }}</label>
        <input
          :id="idOf('name')"
          ref="nameInput"
          v-model="name"
          type="text"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :aria-describedby="described(idOf('name-help'), problems.name.length > 0 ? idOf('name-error') : '')"
          :aria-invalid="problems.name.length > 0 ? 'true' : undefined"
          :class="[fieldClass, borderOf(problems.name.length > 0), codeClass]"
          @input="typedIn('name')"
        />
        <p :id="idOf('name-help')" :class="helpClass">{{ TIME.nameHelp }}</p>
        <Problems :id="idOf('name-error')" :lines="problems.name" />
      </div>

      <div class="flex min-w-0 flex-wrap gap-3">
        <div class="flex min-w-0 flex-[1_1_200px] flex-col gap-1">
          <label :for="idOf('repeats')" :class="roomyLabelClass">{{ TIME.repeats }}</label>
          <select
            :id="idOf('repeats')"
            :value="picked.repeats"
            :aria-describedby="described(rowLines.length > 0 ? idOf('row-error') : '')"
            :class="[fieldClass, borderOf(false)]"
            @change="repeat(($event.target as HTMLSelectElement).value as Repeats)"
          >
            <option value="day">{{ TIME.every.day }}</option>
            <option value="week">{{ TIME.every.week }}</option>
            <option value="month">{{ TIME.every.month }}</option>
            <option value="cron">{{ TIME.every.cron }}</option>
          </select>
        </div>
        <div v-if="picked.repeats !== 'cron'" class="flex min-w-0 flex-[0_1_120px] flex-col gap-1">
          <label :for="idOf('at')" :class="roomyLabelClass">{{ TIME.at }}</label>
          <input
            :id="idOf('at')"
            ref="atInput"
            v-model="picked.at"
            type="time"
            :aria-describedby="described(rowLines.length > 0 ? idOf('row-error') : '')"
            :aria-invalid="rowLines.length > 0 ? 'true' : undefined"
            :class="[fieldClass, borderOf(rowLines.length > 0)]"
          />
        </div>
      </div>

      <fieldset v-if="picked.repeats === 'week'" class="m-0 flex min-w-0 flex-col gap-1.5 border-0 p-0" :aria-describedby="described(rowLines.length > 0 ? idOf('row-error') : '')">
        <legend :class="[roomyLabelClass, 'p-0']">{{ TIME.on }}</legend>
        <div class="flex flex-wrap gap-x-3.5 gap-y-1.5">
          <label v-for="(label, i) in TIME.days" :key="label" class="flex min-h-7 cursor-pointer items-center gap-1.5">
            <input
              type="checkbox"
              class="m-0 size-4 accent-ink"
              :checked="picked.days.includes(i + 1)"
              @change="pickDay(i + 1, ($event.target as HTMLInputElement).checked)"
            />
            {{ label }}
          </label>
        </div>
      </fieldset>

      <div v-if="picked.repeats === 'month'" class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('day')" :class="roomyLabelClass">{{ TIME.dayOfMonth }}</label>
        <input
          :id="idOf('day')"
          ref="dayInput"
          v-model.number="picked.dayOfMonth"
          type="number"
          min="1"
          max="31"
          step="1"
          :aria-describedby="described(idOf('day-help'), rowLines.length > 0 ? idOf('row-error') : '')"
          :aria-invalid="rowLines.length > 0 ? 'true' : undefined"
          :class="[fieldClass, borderOf(rowLines.length > 0), 'max-w-28']"
        />
        <p :id="idOf('day-help')" :class="helpClass">{{ TIME.dayOfMonthHelp }}</p>
      </div>

      <Problems :id="idOf('row-error')" :lines="rowLines" />

      <div v-if="picked.repeats === 'cron'" class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('cron')" :class="roomyLabelClass">{{ TIME.cron }}</label>
        <input
          :id="idOf('cron')"
          ref="cronInput"
          v-model="picked.cron"
          type="text"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :aria-describedby="described(idOf('cron-help'), cronLines.length > 0 ? idOf('cron-error') : '')"
          :aria-invalid="cronLines.length > 0 ? 'true' : undefined"
          :class="[fieldClass, borderOf(cronLines.length > 0), codeClass]"
          @input="typedIn('cron')"
        />
        <p :id="idOf('cron-help')" :class="helpClass">{{ TIME.cronHelp }}</p>
        <Problems :id="idOf('cron-error')" :lines="cronLines" />
      </div>

      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('zone')" :class="roomyLabelClass">{{ TIME.zone }}</label>
        <select
          :id="idOf('zone')"
          ref="zoneSelect"
          v-model="zone"
          :aria-describedby="described(zoneLines.length > 0 ? idOf('zone-error') : '')"
          :aria-invalid="zoneLines.length > 0 ? 'true' : undefined"
          :class="[fieldClass, borderOf(zoneLines.length > 0)]"
          @change="typedIn('timezone')"
        >
          <option v-for="option in zoneOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
        </select>
        <Problems :id="idOf('zone-error')" :lines="zoneLines" />
      </div>

      <!-- What the time says once it is saved, as it is typed: said by a screen reader when it changes. -->
      <div role="status" class="flex min-w-0 flex-col gap-1.5 rounded-lg border border-line bg-ground px-3 py-2.5" :class="said.kind === 'none' ? 'sr-only' : ''">
        <template v-if="said.kind === 'ok'">
          <p class="m-0 min-w-0 [overflow-wrap:anywhere]">
            <b v-if="said.words !== null" class="font-semibold">{{ sentence(said.words) }}</b>{{ ' ' }}<span class="text-muted">{{ TIME.keptAs }}</span>{{ ' ' }}
            <span :class="codeClass">{{ said.cron }}</span>
          </p>
          <p class="m-0 min-w-0 text-muted [overflow-wrap:anywhere]">{{ nextWords(said.next) }}</p>
        </template>
        <p v-else-if="said.kind === 'reading'" class="m-0 text-muted">{{ TIME.reading }}</p>
        <p v-else-if="said.kind === 'unread'" class="m-0 text-muted">{{ TIME.unread }}</p>
      </div>

      <div v-if="fields !== null" ref="inputBox" class="flex min-w-0 flex-col gap-1">
        <p v-if="whose !== null" :class="helpClass">{{ whose }}</p>
        <Problems :id="idOf('input-error')" :lines="problems.input" />
        <InputForm
          :id="idOf('input')"
          ref="inputForm"
          :model-value="state"
          :fields="fields"
          :problems="inputProblems"
          :note="alsoGiven !== null ? idOf('input-more') : undefined"
          @update:model-value="stateEdited"
        />
        <p v-if="alsoGiven !== null" :id="idOf('input-more')" :class="helpClass">
          <template v-for="(part, at) in alsoGiven" :key="at"><code v-if="part.code" :class="codeClass">{{ part.text }}</code><template v-else>{{ part.text }}</template></template>
        </p>
      </div>
      <RunInput
        v-else
        :id="ids"
        ref="runInput"
        v-model="typed"
        :problem="boxProblems.length > 0 ? boxProblems.join(' ') : null"
        :also="notInBox(storedInput)"
        roomy
        @update:model-value="inputEdited"
      />

      <div class="flex min-w-0 flex-col gap-1">
        <label class="flex min-h-7 cursor-pointer items-center gap-2">
          <input
            ref="switchInput"
            v-model="on"
            type="checkbox"
            class="m-0 size-4 accent-ink"
            :aria-describedby="described(problems.on.length > 0 ? idOf('on-error') : '')"
            :aria-invalid="problems.on.length > 0 ? 'true' : undefined"
            @change="typedIn('on')"
          />
          <span>{{ TIME.switch }}</span>
        </label>
        <Problems :id="idOf('on-error')" :lines="problems.on" />
      </div>

      <div v-if="alert !== null && application.length === 0" ref="alertBox" role="alert" tabindex="-1" class="min-w-0 text-[13px] text-fail-ink [overflow-wrap:anywhere]">{{ alert }}</div>

      <div class="flex flex-wrap items-center gap-2.5">
        <button type="submit" :aria-disabled="busy ? 'true' : undefined" :class="[buttonClass, 'border-accent bg-accent px-4 text-surface']">{{ busy ? TIME.saving : TIME.save }}</button>
        <button
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          :class="[buttonClass, 'border-line-strong bg-surface px-3.5 text-ink']"
          @click="dismiss"
        >
          {{ TIME.cancel }}
        </button>
      </div>
    </form>
  </dialog>
</template>
