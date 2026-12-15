<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import AskFirst, { type AskSend } from '../components/AskFirst.vue'
import PageState from '../components/PageState.vue'
import StaleLine from '../components/StaleLine.vue'
import TriggersOfFlows from '../components/TriggersOfFlows.vue'
import { useSay } from '../knowledge/write'
import { saveMode } from '../listener/change'
import { focusHeading } from '../navigation'
import { usePoll } from '../poll'
import { useResource } from '../resource'
import { useTimeChanges } from '../schedules/change'
import { REREAD_MS } from '../schedules/page'
import { askOf, countsWords, emptyWords, NOT_MIGRATED, NOTE, NOTHING, QUEUE_NEXT, readerWords, saidOf, toldApart } from '../triggers/page'
import type { FlowListener, TriggersRead } from '../types'

const { data, state, message, readAt, quietFailedAt, reload } = useResource<TriggersRead>(() => 'triggers')

const flows = computed(() => toldApart(data.value?.flows ?? []))
const queue = computed(() => data.value?.queue ?? null)
const may = computed(() => data.value?.can.trigger === true)
/** What stands above the list, or in its place while the tables are not there. */
const sign = computed(() => (data.value?.migrated === false ? 'tables' : flows.value.length > 0 && queue.value !== null ? 'queue' : null))
/** The names the application registers; null where it registers none. */
const registered = computed(() => (data.value === null ? null : emptyWords(data.value.registered)))
const reader = readerWords()

const list = ref<InstanceType<typeof TriggersOfFlows> | null>(null)
const question = ref<InstanceType<typeof AskFirst> | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const asking = computed(() => question.value?.isOpen === true)
const open = computed(() => asking.value || list.value?.isOpen === true)

/** What was done last, said in a line of the page's own. */
const said = ref<string | null>(null)
const say = useSay(said)

/** The button pressed for what is being done. */
let pressed: Element | null = null
/** The flow a press was made for last, and what it was called then. */
let changing = { slug: '', name: '' }
/** The flow of a write that has been answered, until land() has placed the focus. */
let written: string | null = null
/** Whether a read is to be made when the question or the menu closes. */
let owed = false
/** The read after the last write that asked for one. */
let rereading: Promise<boolean> | null = null

const { writing, busy, alert, writeAtOnce, writeAsked } = useTimeChanges({
  timesOf: () => null,
  reread: () => {
    written = changing.slug
    owed = false
    rereading = reload(true)

    return rereading
  },
  say,
  ask: (words, send) => void question.value?.open(words, send),
})
/** The name of the flow the alert is of: a question asked after it is of another. */
const refusedOf = ref('')
watch(
  alert,
  (is) => {
    if (is !== null) {
      refusedOf.value = changing.name
    }
  },
  { flush: 'sync' },
)

// A hidden tab reads nothing, and one shown again reads at once. An open question or menu holds the reads, and one is
// made when it closes; a write holds them too, and is followed by its own.
usePoll(
  () => state.value === 'ready' && !open.value && !busy.value,
  () => reload(true),
  REREAD_MS,
  () => true,
)

/**
 * What the question sends, answered once the list is read again: a write that got no answer may have been made. Where
 * the trigger is on by then the question ends as done; else it stays with its refusal, as if nothing had been pressed.
 */
async function turnOn(slug: string, sentence: string, send: AskSend): ReturnType<AskSend> {
  const outcome = await send()

  if (outcome.done) {
    return outcome
  }

  await rereading

  if (flows.value.find((one) => one.slug === slug)?.listener.mode === 'on') {
    return { done: true, alert: null, closed: () => say(sentence) }
  }

  written = null
  owed = true

  return outcome
}

async function set(slug: string, mode: FlowListener['mode']): Promise<void> {
  const flow = flows.value.find((one) => one.slug === slug)

  if (flow === undefined || busy.value) {
    return
  }

  pressed = document.activeElement
  changing = { slug, name: flow.name }
  // Taken at the press: a read that comes while the question stands does not move what is turned on.
  const send = () => saveMode(slug, mode, flow.listener.stamp)
  const sentence = saidOf(flow.name, mode)

  if (mode === 'on') {
    const asked = writeAsked(send, sentence)
    void question.value?.open(askOf(flow, queue.value), () => turnOn(slug, sentence, asked))

    return
  }

  const outcome = await writeAtOnce(send, sentence)
  written = slug
  await land()

  // A refusal that is not stale may still have been made: where the list read again has the mode pressed, it is said.
  const unknown = outcome !== null && !outcome.done && !outcome.stale && outcome.readAgain === true

  if (unknown && (await rereading) && flows.value.find((one) => one.slug === slug)?.listener.mode === mode) {
    alert.value = null
    say(sentence)
    written = slug
    await land()
  }
}

/** The focus has fallen out of the page with the element that held it. */
const dropped = (): boolean => document.activeElement === null || document.activeElement === document.body

/** The list has the focus since a width hid what was pressed, not since the reader pressed the list. */
const handed = (): boolean => list.value?.holdsFocus() === true && pressed?.getClientRects().length === 0

function focusList(how?: FocusOptions): void {
  if (list.value?.focusList(how) !== true) {
    void focusHeading()
  }
}

/**
 * After what nobody pressed for, and so with no scroll: the flow's name in its row, which sends nothing, or the list
 * when the row is gone.
 */
function focusFlow(slug: string | undefined): void {
  const how = { preventScroll: true }

  if (slug === undefined || list.value?.focusFlow(slug, how) !== true) {
    focusList(how)
  }
}

/**
 * After a write the focus goes to the refusal, or the flow's row, or the list when the row is gone, or the heading,
 * unless the reader has gone on. A question closed with nothing written only places a focus that fell.
 */
async function land(): Promise<void> {
  await nextTick()

  const slug = written
  written = null

  if (!dropped() && document.activeElement !== pressed && !handed()) {
    return
  }

  if (slug === null) {
    if (dropped()) {
      focusFlow(changing.slug)
    }
  } else if (alertBox.value !== null) {
    alertBox.value.focus()
  } else if (list.value?.focusTrigger(slug) !== true) {
    focusList()
  }
}

watch(open, (is) => {
  if (is) {
    owed = true
  } else if (owed && !busy.value) {
    void reload(true)
  }
})

// A menu gives the focus back itself.
watch(asking, (is) => {
  if (!is) {
    void land()
  }
})

// A read again that moves what has the focus gives it back; one that takes it away gives the focus to the flow's name
// in its row, for a button there would send what nobody chose, or to the list when the row is gone too, or to the
// heading. While a write is on its way, and until its outcome is shown, the focus is left to land().
watch(data, async () => {
  const on = document.activeElement

  if (writing.value || written !== null || !(on instanceof HTMLElement) || on === document.body) {
    return
  }

  // Asked before the row is drawn anew: what is taken out of it has no row.
  const slug = on.closest<HTMLElement>('[data-trigger]')?.dataset.trigger
  await nextTick()

  if (!dropped()) {
    return
  }

  if (on.isConnected) {
    on.focus({ preventScroll: true })
  } else {
    focusFlow(slug)
  }
})

// What is typed is shown sign by sign: the code face joins some pairs.
const codeClass = 'font-mono text-[13px] [font-variant-ligatures:none]'
</script>

<template>
  <h1 class="m-0 text-2xl font-bold leading-8 max-sm:text-xl max-sm:leading-7">Triggers</h1>

  <!-- A live region exists before its text does; while it is empty it leaves the flow and takes no gap of the page. -->
  <p role="status" :class="said ? 'm-0 text-muted [overflow-wrap:anywhere]' : 'sr-only'">{{ said }}</p>
  <p v-if="alert" ref="alertBox" role="alert" tabindex="-1" class="m-0 max-w-[80ch] text-[13px] text-fail-ink [overflow-wrap:anywhere]"><b class="font-semibold">{{ refusedOf }}:</b> {{ alert }}</p>

  <PageState :state="state" :message="message">
    <StaleLine :state="state" :failed-at="quietFailedAt" :read-at="readAt" />
    <!-- One element for both signs, empty while there is none, so a screen reader hears one that a later read
         brings. -->
    <div
      role="status"
      :class="sign === null ? 'sr-only' : ['flex flex-wrap items-start gap-x-3 gap-y-1.5 rounded-xl border px-4 py-3', sign === 'queue' ? 'border-solid border-warn-ink bg-warn-tint text-warn-ink' : 'border-dashed border-line-strong bg-surface text-muted']"
    >
      <template v-if="sign === 'queue'">
        <span class="inline-flex min-w-0 items-start gap-2 font-semibold">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 16 16" class="mt-[3px] flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ queue }}</span>
        </span>
        <span class="min-w-0 basis-full">{{ QUEUE_NEXT }}</span>
      </template>
      <template v-else-if="sign === 'tables'">
        <span class="min-w-0 font-semibold text-ink">{{ NOT_MIGRATED.strong }}</span>
        <span class="min-w-0 basis-full [overflow-wrap:anywhere]">{{ NOT_MIGRATED.before }}<code :class="codeClass">{{ NOT_MIGRATED.code }}</code>{{ NOT_MIGRATED.after }}</span>
      </template>
    </div>

    <template v-if="flows.length > 0">
      <TriggersOfFlows ref="list" :flows="flows" :may="may" :queue="queue" :busy="busy" @set="set" />
      <div class="flex flex-col gap-1.5 text-muted">
        <p class="m-0">{{ countsWords(flows) }}</p>
        <p v-if="!may" class="m-0 max-w-[80ch] [overflow-wrap:anywhere]">{{ reader.before }}<code :class="codeClass">{{ reader.code }}</code>{{ reader.after }}</p>
        <p class="m-0 max-w-[90ch]">{{ NOTE }}</p>
      </div>
    </template>
    <div v-else-if="sign !== 'tables'" class="flex flex-col gap-1.5 rounded-xl border border-line bg-surface px-5 py-4">
      <p class="m-0 font-semibold">{{ NOTHING.strong }}</p>
      <p v-if="registered !== null" class="m-0 max-w-[70ch] text-muted">{{ NOTHING.how }}</p>
      <p class="m-0 max-w-[70ch] text-muted [overflow-wrap:anywhere]">
        <template v-for="(part, i) in (registered ?? NOTHING.none).parts" :key="i"
          ><code v-if="typeof part !== 'string'" :class="codeClass">{{ part.code }}</code
          ><template v-else>{{ part }}</template></template
        >
      </p>
    </div>
  </PageState>

  <!-- Kept while it is open: a read that takes the right away must not close it under the hand. -->
  <AskFirst v-if="may || question?.isOpen" ref="question" />
</template>
