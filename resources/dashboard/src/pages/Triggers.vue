<script setup lang="ts">
import { computed, ref } from 'vue'
import AskFirst, { type AskSend } from '../components/AskFirst.vue'
import DoneAndRefused from '../components/DoneAndRefused.vue'
import LineParts from '../components/LineParts.vue'
import OutsideAgents from '../components/OutsideAgents.vue'
import PageState from '../components/PageState.vue'
import StaleLine from '../components/StaleLine.vue'
import TriggersOfFlows from '../components/TriggersOfFlows.vue'
import { focusList, useKeptFocus } from '../keptFocus'
import { TRIGGER_LOST } from '../listener'
import { saveMode } from '../listener/change'
import { usePoll } from '../poll'
import { useRefusedOf } from '../refusedOf'
import { useResource } from '../resource'
import { foundMade, useTimeChanges } from '../schedules/change'
import { REREAD_MS } from '../schedules/page'
import { askOf, countsWords, emptyWords, NOT_MIGRATED, NOTE, NOTHING, QUEUE_NEXT, readerWords, saidOf, toldApart } from '../triggers/page'
import type { FlowListener, TriggersRead } from '../types'
import { codeClass, lineIconLowClass, wrapClass, pageTitleClass, noticeBoxClass } from '../style'
import TriangleMark from '../components/TriangleMark.vue'

const { data, state, message, readAt, quietFailedAt, reload } = useResource<TriggersRead>(() => 'triggers')

const flows = computed(() => toldApart(data.value?.flows ?? []))
const queue = computed(() => data.value?.queue ?? null)
const may = computed(() => data.value?.can.trigger === true)
/** What stands above the list, or in its place while the triggers' tables are not there. */
const sign = computed(() => (data.value?.migrated === false ? 'tables' : flows.value.length > 0 && queue.value !== null ? 'queue' : null))
/** The names the application registers; null where it registers none. */
const registered = computed(() => (data.value === null ? null : emptyWords(data.value.registered)))
const reader = readerWords()

const list = ref<InstanceType<typeof TriggersOfFlows> | null>(null)
const agentsBox = ref<InstanceType<typeof OutsideAgents> | null>(null)
const question = ref<InstanceType<typeof AskFirst> | null>(null)
const asking = computed(() => question.value?.isOpen === true)
const open = computed(() => asking.value || list.value?.isOpen === true)

/** The flow a press was made for last, and what it was called then. */
let changing = { slug: '', name: '' }

/** What nobody pressed for scrolls to nothing. */
const STILL = { preventScroll: true }

/** The flow's name in its row, which sends nothing, or the list when the row is gone. */
function focusFlow(slug: string | undefined): void {
  if (slug === undefined || list.value?.focusFlow(slug, STILL) !== true) {
    focusList(list.value, STILL)
  }
}

// After a write the focus goes to the first button of the flow's row, or to the list when the row is gone. When it fell
// otherwise it goes to the flow's name: a button there would send what nobody chose.
const { said, say, alertBox, press, readWritten, refused, land } = useKeptFocus<string>({
  list: () => list.value,
  data: () => data.value,
  reread: () => reload(true),
  open: () => open.value,
  // A menu gives the focus back itself.
  asking: () => asking.value,
  places: [(slug) => list.value?.focusTrigger(slug) === true, () => list.value?.focusList() === true],
  nothingWritten: () => focusFlow(changing.slug),
  // Asked before the row is drawn anew: what is taken out of it has no row.
  vanished: (on) => {
    const slug = on.closest<HTMLElement>('[data-trigger]')?.dataset.trigger
    const agents = on.closest<HTMLElement>('[data-agents]')

    return () => (agents === null ? focusFlow(slug) : agents.focus(STILL))
  },
  mayReread: () => !busy.value,
  leaves: () => writing.value,
})

const { writing, busy, alert, writeAtOnce, saidIfMade, writeAsked, lastRead } = useTimeChanges({
  timesOf: () => null,
  reread: () => readWritten(changing.slug),
  say,
  ask: (words, send) => void question.value?.open(words, send),
})
const refusedOf = useRefusedOf(alert, () => changing.name)

// A hidden tab reads nothing, and one shown again reads at once. An open question, menu or window holds the reads, and
// one is made when it closes; a write holds them too, and is followed by its own.
usePoll(
  () => state.value === 'ready' && !open.value && !busy.value && agentsBox.value?.isOpen !== true,
  () => reload(true),
  REREAD_MS,
  () => true,
)

/** Whether the list has the flow's trigger in this mode; null where the flow is not in it. */
function isIn(slug: string, mode: FlowListener['mode']): boolean | null {
  const flow = flows.value.find((one) => one.slug === slug)

  return flow === undefined ? null : flow.listener.mode === mode
}

/**
 * What the question sends, answered once the list is read again: a write that got no answer may have been made. Where
 * the trigger is on by then the question ends as done; else it stays with its refusal, as if nothing had been pressed.
 */
async function turnOn(slug: string, sentence: string, send: AskSend, says: Parameters<AskSend>[0]): ReturnType<AskSend> {
  const outcome = await send(says)

  if (outcome.done) {
    return outcome
  }

  // The list is looked in also where that read failed: one before it may have come while the question stood.
  const reread = async () => {
    await lastRead()

    return true
  }

  if (await foundMade(reread, () => isIn(slug, 'on'))) {
    return { done: true, alert: null, closed: () => say(sentence) }
  }

  refused()

  return outcome
}

async function set(slug: string, mode: FlowListener['mode']): Promise<void> {
  const flow = flows.value.find((one) => one.slug === slug)

  if (flow === undefined || busy.value) {
    return
  }

  press()
  changing = { slug, name: flow.name }
  // Taken at the press: a read that comes while the question stands does not move what is turned on.
  const send = () => saveMode(slug, mode, flow.listener.stamp)
  const sentence = saidOf(flow.name, mode)

  if (mode === 'on') {
    const asked = writeAsked(send, sentence, { words: TRIGGER_LOST, wasMade: () => isIn(slug, 'on') })
    void question.value?.open(askOf(flow, queue.value), (says) => turnOn(slug, sentence, asked, says))

    return
  }

  const outcome = await writeAtOnce(send, sentence)
  await land(slug)

  // A refusal that is not stale may still have been made: where the list read again has the mode pressed, it is said.
  if (await saidIfMade(outcome, sentence, () => isIn(slug, mode))) {
    await land(slug)
  }
}
</script>

<template>
  <h1 :class="pageTitleClass">Triggers</h1>

  <DoneAndRefused v-model:box="alertBox" :said="said" :alert="alert" :of="refusedOf" />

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
          <TriangleMark :size="14" :drawing="16" :class="lineIconLowClass" />
          <span :class="wrapClass">{{ queue }}</span>
        </span>
        <span class="min-w-0 basis-full">{{ QUEUE_NEXT }}</span>
      </template>
      <template v-else-if="sign === 'tables'">
        <span class="min-w-0 font-semibold text-ink">{{ NOT_MIGRATED.strong }}</span>
        <span class="basis-full" :class="wrapClass">{{ NOT_MIGRATED.before }}<code :class="codeClass">{{ NOT_MIGRATED.code }}</code>{{ NOT_MIGRATED.after }}</span>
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
    <div v-else-if="sign !== 'tables'" :class="noticeBoxClass">
      <p class="m-0 font-semibold">{{ NOTHING.strong }}</p>
      <p class="m-0 max-w-[70ch] text-muted">{{ NOTHING.how }}</p>
      <p class="m-0 max-w-[70ch] text-muted [overflow-wrap:anywhere]"><LineParts :parts="(registered ?? NOTHING.none).parts" /></p>
    </div>
    <OutsideAgents v-if="data?.migrated" ref="agentsBox" :agents="data.agents" :may="may" :busy="busy" :reread="() => reload(true)" @said="say" />
  </PageState>

  <!-- Kept while it is open: a read that takes the right away must not close it under the hand. -->
  <AskFirst v-if="may || question?.isOpen" ref="question" />
</template>
