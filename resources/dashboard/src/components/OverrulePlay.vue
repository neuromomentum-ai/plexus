<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import { ApiError, get, post, remove } from '../api'
import { ALREADY, CHANGED, CHANGED_BEHIND, foresightLines, historyLines, noteProblem, refusalWords, shownOf, type PressBehind } from '../evaluations/overrule'
import type { OverruleAnswer, OverruleForesight, PlayDetail } from '../types'
import { areaClass, errorClass, labelClass, noteClass } from './fields/style'

/**
 * Setting the judge's flag aside on a play, and withdrawing it, for the play's panel of the evaluation's page; and the
 * play's earlier overrules, shown to every reader. `may` is the reader's ability to overrule: without it nothing is
 * read and only the history is shown. For a play the judge alone flagged it reads what an overrule would change as
 * the play is opened, and asks for a note; at the press it reads it once more, and sends nothing when that is a
 * refusal, could not be read (a read that is refused is said as a write so answered is), is now a withdrawal's (said as already overruled), or would show something else than the form
 * shows (the form then shows it and says so under the button, and a second press sends). For an overruled play it reads what a withdrawal would change again
 * before a dialog asks. The server's refusal is the last word on everything else. After a write it emits `done` with
 * what the page says in its status line, and the page reads the evaluation and the play again; after a refusal,
 * `refused`, for the page to read them again too, since what the play may do has changed. A refusal is said as an
 * alert with the focus on it: under the button that was pressed while the form stands, last in the section when
 * something else has taken the form's place, and where the section was when there is none. A withdrawal's refusal is
 * always said where the section was, whatever the section shows. A press whose panel has left the page before its answer
 * (another play was chosen) still sends; what it came to is handed to the page through `behind` (called, since what a
 * component out of the page emits is dropped), which says it naming the play. Nothing is drawn and no focus moves.
 */
const props = defineProps<{ evaluation: number; play: PlayDetail; may: boolean; behind?: PressBehind }>()
const emit = defineEmits<{ done: [said: string]; refused: [] }>()

// Whether the panel is still in the page. A press whose panel has gone (another play was chosen before the answer; the
// request still goes, since the person pressed) is heard by the page through `behind`, which is called, and not by what
// is emitted, which Vue drops from a component that is out of the page. No focus is moved for it, nor anything drawn.
let present = true
onBeforeUnmount(() => {
  present = false
})

const ids = useId()
const NO_NAME = { overrule: 'Your name could not be read, so the overrule cannot be recorded.', withdraw: 'Your name could not be read, so the withdrawal cannot be recorded.' }
const UNREAD = 'What this would change could not be read.'

/** A play only the judge's flag failed, not overruled: the one an overrule is offered for. */
const overrulable = computed(() => props.play.mark === 'judge' && props.play.overruled === null)
const overruled = computed(() => props.play.overruled !== null)
const does = computed<'overrule' | 'withdraw' | null>(() => (!props.may ? null : overrulable.value ? 'overrule' : overruled.value ? 'withdraw' : null))

const foresight = ref<OverruleForesight | null>(null)
const reading = ref(false)
const unread = ref(false)
/** What the last failed read was: the status and body of the answer, for the press to say as a write so answered is said. */
let failure: { status: number; body: unknown } | null = null
// Each reading counts, so that the answer of one made for a play as it was before is let go.
let readings = 0

/** The foresight, when it speaks of what the play shows now: between a write and the page's reading again they may differ. */
const fits = computed(() => (foresight.value !== null && foresight.value.does === does.value ? foresight.value : null))
/** Why nothing may be done: the rule's sentence, else the want of a name; null when it may be done. */
const blocked = computed(() => {
  const read = fits.value

  if (read === null || does.value === null) {
    return null
  }

  return read.refusal ?? (read.by === null || read.by === '' ? NO_NAME[does.value] : null)
})
const lines = computed(() => (fits.value === null ? [] : foresightLines(fits.value)))
/**
 * Whether there is anything to show for what the play may do: a reading, a failed one, or a foresight that speaks of
 * the play as shown. After a write the foresight is let go until the page has read the play again; if that read fails,
 * nothing is drawn rather than a heading with nothing under it, and the done-line says what was done.
 */
const standing = computed(() => reading.value || unread.value || fits.value !== null)
const history = computed(() => historyLines(props.play.overrule_history ?? []))

const note = ref('')
const fieldProblem = ref<string | null>(null)
/** Counts the presses that ended in a problem with the note: the alert is keyed by it, so each press says it anew. */
const problemPresses = ref(0)
/** What a refused write said, where the press was; keyed by `noticePresses` as the problem is. */
const notice = ref<string | null>(null)
const noticePresses = ref(0)
/** Whose press the notice came from: only the overrule's own is said in the section; a withdrawal's stays where the section was. */
const noticeOf = ref<'overrule' | 'withdraw'>('overrule')
/** What a write did, said where the press was, until the next press. */
const done = ref<string | null>(null)
const busy = ref(false)
/** Whether the sentence shown in place of the controls came from a press: it is then said as an alert. */
const stateSaid = ref(false)

const field = ref<HTMLTextAreaElement | null>(null)
const noticeBox = ref<HTMLElement | null>(null)
const doneLine = ref<HTMLElement | null>(null)
const stateBox = ref<HTMLElement | null>(null)
const heading = ref<HTMLElement | null>(null)
const withdrawButton = ref<HTMLButtonElement | null>(null)
/** A refusal is said once: not again under the sentence that the foresight, read again, shows in place of the controls. */
const noticeShown = computed(() => (notice.value !== null && notice.value !== blocked.value ? notice.value : null))
/** The section stands with its form: what a refusal of the press is said under. */
const formStands = computed(() => does.value === 'overrule' && standing.value && !unread.value && blocked.value === null && fits.value !== null)
/** The refusal of the overrule's own press, with the form standing. */
const underButton = computed(() => noticeShown.value !== null && noticeOf.value === 'overrule' && formStands.value)
/** The section stands, with something else in the form's place: the refusal is said last in it. */
const inSection = computed(() => noticeShown.value !== null && noticeOf.value === 'overrule' && does.value === 'overrule' && standing.value && !formStands.value)
/** Where the section was, or never stood: the refusal is said first, as it was before the section moved it. */
const outside = computed(() => noticeShown.value !== null && !(noticeOf.value === 'overrule' && does.value === 'overrule' && standing.value))
/** Where the refusal is drawn now: it moves as the play is read again, and the focus must move with it. */
const noticePlace = computed(() => (outside.value ? 'outside' : inSection.value ? 'section' : underButton.value ? 'button' : null))

/**
 * The press whose refusal has been drawn in one place and is now drawn in another, with no press since. A sentence that
 * only changed place is drawn anew, so as an alert it would be said a second time; it carries no alert role (nor a live
 * region) then. It is still drawn, and takes the focus, so a screen reader may speak it once more for the focus: only
 * the DOM is known to be right, no screen reader has been run on it. A new press says its refusal as an alert, as ever.
 */
const movedAt = ref(-1)
const moved = computed(() => movedAt.value === noticePresses.value)

watch(noticePlace, async (now, before) => {
  // Before the DOM changes: whether the focus is on the sentence that is about to be drawn anew in another place.
  const held = before !== null && now !== null && noticeBox.value !== null && document.activeElement === noticeBox.value

  if (before !== null && now !== null) {
    movedAt.value = noticePresses.value
  }

  await nextTick()

  if (held) {
    noticeBox.value?.focus()
  }
})

// The problem first, so that it is read before the line on the name.
const described = computed(() => [fieldProblem.value !== null ? `${ids}-problem` : '', `${ids}-name`].filter((part) => part !== '').join(' '))

async function read(): Promise<void> {
  if (does.value === null) {
    return
  }

  const mine = ++readings
  reading.value = true
  unread.value = false
  failure = null

  try {
    const answer = await get<OverruleForesight>(`evaluations/${props.evaluation}/results/${props.play.id}/overrule`)

    if (mine === readings) {
      foresight.value = answer
    }
  } catch (error) {
    if (mine === readings) {
      foresight.value = null
      unread.value = true
      failure = error instanceof ApiError ? { status: error.status, body: error.body } : { status: 0, body: null }
    }
  } finally {
    if (mine === readings) {
      reading.value = false
    }
  }
}

// Read when the play is opened, and again when what it may do changes; never for a play nothing may be done to, nor
// for a reader who may not overrule.
watch(
  () => `${props.play.id}:${does.value}`,
  () => {
    readings++
    foresight.value = null
    reading.value = false
    unread.value = false
    stateSaid.value = false

    if (does.value !== null) {
      void read()
    }
  },
  { immediate: true },
)

/**
 * "Try again": its button goes with the failure, so the focus goes to what is shown in its place once read: a sentence
 * that stands in for the controls, else the section's heading, else the button that withdraws.
 */
async function readAgain(): Promise<void> {
  await read()
  await nextTick()
  const placed = stateBox.value ?? heading.value ?? withdrawButton.value
  placed?.focus()
}

/** What a write did, where the press was and in the page's status line; the focus goes to it, since the control is gone. */
async function wasDone(answer: OverruleAnswer, what: string): Promise<void> {
  const said = [what, ...answer.notes].join(' ')

  if (!present) {
    props.behind?.done(props.evaluation, props.play, said)

    return
  }

  done.value = said
  note.value = ''
  fieldProblem.value = null
  foresight.value = null
  emit('done', said)
  await nextTick()
  doneLine.value?.focus()
}

/** A refusal said where the press was, as an alert; the foresight is read again, since what the play may do has changed. */
async function wasRefused(message: string): Promise<void> {
  if (!present) {
    props.behind?.refused(props.evaluation, props.play, message)

    return
  }

  emit('refused')
  await read()
  notice.value = message
  noticeOf.value = 'overrule'
  noticePresses.value++
  stateSaid.value = message === blocked.value
  await nextTick()
  const said = noticeBox.value ?? stateBox.value
  said?.focus()
}

async function overrule(): Promise<void> {
  if (busy.value || reading.value || fits.value === null || blocked.value !== null || does.value !== 'overrule') {
    return
  }

  done.value = null
  notice.value = null
  fieldProblem.value = noteProblem(note.value)

  if (fieldProblem.value !== null) {
    problemPresses.value++
    await nextTick()
    field.value?.focus()

    return
  }

  busy.value = true
  // What the form shows now: the press is stopped when what it would change, read again, is not this.
  const shown = shownOf(fits.value)
  await read()

  // The play no longer offers an overrule (the page read it again meanwhile): the button is gone, with what stands in its place.
  if (does.value !== 'overrule') {
    busy.value = false
    await nextTick()
    const placed = stateBox.value ?? heading.value ?? withdrawButton.value
    placed?.focus()

    return
  }

  // The read succeeded, but its foresight is of the other kind (another overruled the play meanwhile): nothing is sent,
  // and it is said as the server says it of a result already overruled, which also has the page read the play again.
  if (!unread.value && fits.value === null) {
    busy.value = false
    await wasRefused(ALREADY)

    return
  }

  // The press's read was refused (the ability taken away, the play gone, the session ended): said as the write would have
  // said it, which also has the page read the play again.
  if (failure !== null && [401, 403, 404, 419].includes(failure.status)) {
    busy.value = false
    await wasRefused(refusalWords(failure.status, failure.body))

    return
  }

  // The read itself failed otherwise: its alert and "Try again" stand in the section, with the focus on them; the note stays for
  // when the form returns.
  if (fits.value === null) {
    busy.value = false

    // A panel that has left the page draws nothing: the page says it.
    if (!present) {
      props.behind?.refused(props.evaluation, props.play, UNREAD)

      return
    }

    await nextTick()
    const placed = stateBox.value ?? heading.value
    placed?.focus()

    return
  }

  // A rule's sentence, or no name: it takes the form's place and is said as an alert.
  if (blocked.value !== null) {
    busy.value = false

    if (!present) {
      props.behind?.refused(props.evaluation, props.play, blocked.value)

      return
    }

    stateSaid.value = true
    noticePresses.value++
    await nextTick()
    stateBox.value?.focus()

    return
  }

  // What the form shows would be something else: nothing is sent; the form shows it now, and says so under the button.
  if (shownOf(fits.value) !== shown) {
    busy.value = false

    if (!present) {
      props.behind?.refused(props.evaluation, props.play, CHANGED_BEHIND)

      return
    }

    notice.value = CHANGED
    noticeOf.value = 'overrule'
    noticePresses.value++
    stateSaid.value = false
    await nextTick()
    noticeBox.value?.focus()

    return
  }

  try {
    const answer = await post<OverruleAnswer>(`evaluations/${props.evaluation}/results/${props.play.id}/overrule`, { note: note.value })

    busy.value = false
    await wasDone(answer, 'Overruled.')
  } catch (error) {
    busy.value = false
    const status = error instanceof ApiError ? error.status : 0
    const words = refusalWords(status, error instanceof ApiError ? error.body : null)

    if (status === 422 && present) {
      fieldProblem.value = words
      problemPresses.value++
      await nextTick()
      field.value?.focus()

      return
    }

    await wasRefused(words)
  }
}

// The withdrawal's dialog

const dialog = ref<HTMLDialogElement | null>(null)
const cancelButton = ref<HTMLButtonElement | null>(null)
const dialogAlert = ref<HTMLElement | null>(null)
const asking = ref(false)
const shown = ref(false)
const withdrawing = ref(false)
const dialogRefusal = ref<string | null>(null)
let opener: Element | null = null

/** Reads what a withdrawal would change again, then asks; a refusal or a failed read is said where the press was. */
async function ask(): Promise<void> {
  if (asking.value || reading.value || does.value !== 'withdraw') {
    return
  }

  done.value = null
  notice.value = null
  stateSaid.value = false
  opener = document.activeElement
  asking.value = true
  await read()
  asking.value = false

  // The play changed while the foresight was read (the page read it again): there is no withdrawal left to ask about,
  // and the button that was pressed is gone with it.
  if (does.value !== 'withdraw') {
    opener = null
    await nextTick()
    const placed = stateBox.value ?? heading.value
    placed?.focus()

    return
  }

  if (fits.value === null || blocked.value !== null) {
    // The button is gone: what took its place is said, and takes the focus.
    opener = null
    stateSaid.value = true
    noticePresses.value++
    await nextTick()
    stateBox.value?.focus()

    return
  }

  dialogRefusal.value = null
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  cancelButton.value?.focus()
}

function cancel(event: Event): void {
  // Escape while the request is in flight: the answer decides what happens next.
  if (withdrawing.value) {
    event.preventDefault()
  }
}

function closed(): void {
  // The event of a closing comes a moment after it: a dialog opened again meanwhile is open now.
  if (dialog.value?.open === true) {
    return
  }

  if (withdrawing.value) {
    // A browser that lets a second Escape through: the dialog is held open until the answer comes.
    dialog.value?.showModal()

    return
  }

  shown.value = false

  if (opener instanceof HTMLElement && opener.isConnected) {
    opener.focus()
  } else if (opener !== null) {
    // The button that opened it went with a refusal: the focus goes to what took its place.
    const placed = stateBox.value ?? heading.value
    placed?.focus()
  }

  opener = null
}

function dismiss(): void {
  if (!withdrawing.value) {
    dialog.value?.close()
  }
}

/**
 * A dialog that asks about a withdrawal that can no longer be made has nothing left to ask: once the play no longer
 * offers it (another withdrew it first, or the ability to overrule went with a refusal), the dialog closes, and its
 * refusal is said where the press was, as an alert, with the focus on it.
 */
async function leave(): Promise<void> {
  const refusal = dialogRefusal.value

  opener = null
  dialog.value?.close()
  dialogRefusal.value = null

  if (refusal !== null) {
    notice.value = refusal
    noticeOf.value = 'withdraw'
    noticePresses.value++
    stateSaid.value = refusal === blocked.value
  }

  await nextTick()
  const placed = noticeBox.value ?? stateBox.value ?? heading.value ?? withdrawButton.value
  placed?.focus()
}

watch(does, (now) => {
  // While the request is in flight its answer decides; a refusal that came first is said by withdraw() itself.
  if (shown.value && now !== 'withdraw' && !withdrawing.value) {
    void leave()
  }
})

async function withdraw(): Promise<void> {
  if (withdrawing.value || reading.value || does.value !== 'withdraw' || fits.value === null || blocked.value !== null) {
    return
  }

  withdrawing.value = true
  dialogRefusal.value = null

  try {
    const answer = await remove<OverruleAnswer>(`evaluations/${props.evaluation}/results/${props.play.id}/overrule`)

    withdrawing.value = false
    // The button that opened the dialog is gone once the page has read the play again: the focus goes to what was done.
    opener = null
    dialog.value?.close()
    await wasDone(answer, 'The overrule is withdrawn.')
  } catch (error) {
    withdrawing.value = false
    dialogRefusal.value = refusalWords(error instanceof ApiError ? error.status : 0, error instanceof ApiError ? error.body : null, 'withdraw')

    if (!present) {
      props.behind?.refused(props.evaluation, props.play, dialogRefusal.value)

      return
    }

    emit('refused')

    // The play may have stopped offering the withdrawal while the request was in flight.
    if (does.value !== 'withdraw') {
      await leave()

      return
    }

    await nextTick()
    dialogAlert.value?.focus()
    await read()
  }
}

const subhead = 'm-0 text-[13px] font-semibold leading-[18px] text-muted'
const secondary = 'flex h-8 cursor-pointer items-center self-start rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink'
const primary = 'h-8 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3 font-semibold text-surface'
const alertClass = 'm-0 min-w-0 text-[13px] leading-[18px] text-fail-ink [overflow-wrap:anywhere]'
</script>

<template>
  <!-- What a refused press came to is said in one of three places, by one element that takes the focus wherever it is
       drawn: under the button that was pressed while the form stands; last in the section while something else has taken
       the form's place; and, when there is no section (the ability to overrule gone, the play now offering the
       withdrawal), where the section was, with the focus on it. A refusal of a withdrawal was not pressed in the form, and is
       always said there. -->
  <div v-if="does !== null || done !== null || noticeShown !== null || shown || history.length > 0" class="flex min-w-0 flex-col gap-3.5">
    <p v-if="done !== null" ref="doneLine" tabindex="-1" class="m-0 min-w-0 font-semibold [overflow-wrap:anywhere]">{{ done }}</p>
    <p v-if="outside" ref="noticeBox" :key="noticePresses" :role="moved ? undefined : 'alert'" tabindex="-1" :class="alertClass">{{ noticeShown }}</p>

    <section v-if="does === 'overrule' && standing" :aria-labelledby="`${ids}-heading`" class="flex min-w-0 flex-col gap-2.5 rounded-xl border border-line px-3.5 pb-3.5 pt-3">
      <h3 :id="`${ids}-heading`" ref="heading" tabindex="-1" class="m-0 text-[15px] font-semibold leading-[22px]">Overrule the judge</h3>

      <p v-if="reading && fits === null" role="status" class="m-0 text-muted">Reading what this would change…</p>
      <div v-else-if="unread" ref="stateBox" tabindex="-1" class="flex min-w-0 flex-col items-start gap-2">
        <p role="alert" :class="alertClass">{{ UNREAD }}</p>
        <button type="button" :class="secondary" @click="readAgain">Try again</button>
      </div>
      <p v-else-if="blocked !== null" ref="stateBox" :key="noticePresses" :role="stateSaid ? 'alert' : undefined" tabindex="-1" class="m-0 min-w-0 [overflow-wrap:anywhere]">
        {{ blocked }}
      </p>

      <form v-else-if="fits !== null" class="flex min-w-0 flex-col gap-2.5" novalidate @submit.prevent="overrule">
        <div v-if="lines.length > 0" class="flex min-w-0 flex-col gap-0.5">
          <p class="m-0 text-muted">With this play counted as passed:</p>
          <p v-for="(line, index) in lines" :key="index" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ line }}</p>
        </div>

        <div class="flex min-w-0 flex-col gap-1">
          <label :for="`${ids}-note`" :class="labelClass">Why the flag is set aside</label>
          <textarea
            :id="`${ids}-note`"
            ref="field"
            v-model="note"
            rows="3"
            required
            :aria-describedby="described"
            :aria-invalid="fieldProblem !== null ? 'true' : undefined"
            :class="[areaClass, fieldProblem !== null ? 'border-fail' : 'border-line-strong']"
          />
          <p v-if="fieldProblem !== null" :id="`${ids}-problem`" :key="problemPresses" role="alert" :class="errorClass">
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ fieldProblem }}</span>
          </p>
          <p :id="`${ids}-name`" :class="[noteClass, 'text-muted']">
            It is recorded with your name, {{ fits.by }}. Everyone who may view this dashboard can read it.
          </p>
        </div>

        <div class="flex min-w-0 flex-col items-end gap-1">
          <button type="submit" :aria-disabled="busy || reading ? 'true' : undefined" :aria-describedby="busy || reading ? `${ids}-busy` : undefined" :class="primary">
            Overrule this play
          </button>
          <p v-if="busy || reading" :id="`${ids}-busy`" role="status" :class="[noteClass, 'text-muted']">{{ reading ? 'Reading what this would change…' : 'Recording the overrule…' }}</p>
          <p v-if="underButton" ref="noticeBox" :key="noticePresses" :role="moved ? undefined : 'alert'" tabindex="-1" :class="alertClass">{{ noticeShown }}</p>
        </div>
      </form>

      <p v-if="inSection" ref="noticeBox" :key="noticePresses" :role="moved ? undefined : 'alert'" tabindex="-1" :class="alertClass">{{ noticeShown }}</p>
    </section>

    <div v-else-if="does === 'withdraw' && standing" class="flex min-w-0 flex-col items-start gap-2">
      <!-- Read again with a foresight in hand (before the dialog asks, or after a refusal in it), the button stays where
           it is, so that the focus can come back to it. -->
      <p v-if="reading && fits === null" role="status" class="m-0 text-muted">Reading what this would change…</p>
      <div v-else-if="unread" ref="stateBox" tabindex="-1" class="flex min-w-0 flex-col items-start gap-2">
        <p role="alert" :class="alertClass">{{ UNREAD }}</p>
        <button type="button" :class="secondary" @click="readAgain">Try again</button>
      </div>
      <p v-else-if="blocked !== null" ref="stateBox" :key="noticePresses" :role="stateSaid ? 'alert' : undefined" tabindex="-1" class="m-0 min-w-0 [overflow-wrap:anywhere]">
        {{ blocked }}
      </p>
      <template v-else-if="fits !== null">
        <button
          ref="withdrawButton"
          type="button"
          :aria-disabled="reading ? 'true' : undefined"
          :aria-describedby="reading ? `${ids}-asking` : undefined"
          :class="secondary"
          @click="ask"
        >
          Withdraw the overrule
        </button>
        <p v-if="reading" :id="`${ids}-asking`" role="status" :class="[noteClass, 'text-muted']">Reading what this would change…</p>
      </template>
    </div>

    <div v-if="history.length > 0" class="flex min-w-0 flex-col gap-1">
      <h3 :class="subhead">Earlier overrules</h3>
      <ul class="m-0 flex min-w-0 list-none flex-col gap-2 p-0">
        <li v-for="(entry, index) in history" :key="index" class="flex min-w-0 flex-col gap-0.5">
          <p class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ entry.said }}</p>
          <p v-if="entry.note !== null" class="m-0 min-w-0 whitespace-pre-wrap text-muted [overflow-wrap:anywhere]">{{ entry.note }}</p>
        </li>
      </ul>
    </div>

    <dialog
      v-if="does === 'withdraw' || shown"
      ref="dialog"
      class="m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),480px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
      :aria-labelledby="`${ids}-question`"
      @cancel="cancel"
      @close="closed"
    >
      <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="withdraw">
        <h2 :id="`${ids}-question`" class="m-0 min-w-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">
          Withdraw the overrule of {{ play.case_id }}, play {{ play.run_index }}?
        </h2>

        <div v-if="does === 'withdraw' && lines.length > 0" class="flex min-w-0 flex-col gap-0.5">
          <p class="m-0 text-muted">With the judge's flag counted again:</p>
          <p v-for="(line, index) in lines" :key="index" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ line }}</p>
        </div>
        <p v-else-if="does === 'withdraw' && reading" role="status" class="m-0 text-muted">Reading what this would change…</p>
        <p v-else-if="does === 'withdraw' && blocked !== null && blocked !== dialogRefusal" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ blocked }}</p>

        <p v-if="dialogRefusal !== null" ref="dialogAlert" role="alert" tabindex="-1" :class="alertClass">{{ dialogRefusal }}</p>

        <div class="flex flex-wrap justify-end gap-2">
          <button
            ref="cancelButton"
            type="button"
            :aria-disabled="withdrawing ? 'true' : undefined"
            class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
            @click="dismiss"
          >
            Cancel
          </button>
          <button
            v-if="does === 'withdraw' && fits !== null && blocked === null"
            type="submit"
            :aria-disabled="withdrawing ? 'true' : undefined"
            :aria-describedby="withdrawing ? `${ids}-withdrawing` : undefined"
            :class="primary"
          >
            Withdraw it
          </button>
        </div>
        <p v-if="withdrawing" :id="`${ids}-withdrawing`" role="status" :class="[noteClass, 'text-muted']">Recording the withdrawal…</p>
      </form>
    </dialog>
  </div>
</template>
