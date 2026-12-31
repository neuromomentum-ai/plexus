<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { focusFell } from '../navigation'
import { AGENTS, callsWords, REACHED, saveTool, sinceWords, stopWords, takesWords, TOOL, TOOL_LOST } from '../offers'
import { askedWrites, usePageWrites } from '../pageWrites'
import { codeClass, flowBoxClass, secondaryButtonClass, wayInClass, wrapClass } from '../style'
import type { FlowShown } from '../types'
import AlertLine from './AlertLine.vue'
import AskFirst from './AskFirst.vue'
import FlowBoxHead from './FlowBoxHead.vue'
import LineParts from './LineParts.vue'
import ModePill from './ModePill.vue'
import OfferFlow from './OfferFlow.vue'
import WarningLine from './WarningLine.vue'

/**
 * "As a tool for outside agents" on a flow's page: whether the flow is offered, by which name and text, and why agents
 * may not reach it now. One whom `triggerPlexus` allows offers it, edits the offer and ends it here.
 */
const props = defineProps<{ shown: FlowShown; reread: () => Promise<boolean> }>()
const emit = defineEmits<{ said: [sentence: string] }>()

const headingId = useId()
const flow = computed(() => props.shown.flow)
const tool = computed(() => props.shown.tool)
const offer = computed(() => tool.value.offer)
const may = computed(() => props.shown.can.trigger)
const active = computed(() => flow.value.active_version !== null)
/** Why agents may not reach the tool now; none where they may. */
const warnings = computed(() => [...(tool.value.shown ? [] : [TOOL.notShown]), ...(tool.value.off === null ? [] : [tool.value.off])])

const { alert, write } = usePageWrites({ reread: () => props.reread() })
const writeAsked = askedWrites({ write, alert }, (sentence) => emit('said', sentence))

const box = ref<HTMLElement | null>(null)
const headButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<InstanceType<typeof AlertLine> | null>(null)
const offering = ref<InstanceType<typeof OfferFlow> | null>(null)
const question = ref<InstanceType<typeof AskFirst> | null>(null)

/** The button that opened a window may be gone after it: the focus goes to the alert, the head's button or the box. */
async function focusAfter(): Promise<void> {
  await nextTick()
  ;(alertBox.value?.$el ?? headButton.value ?? box.value)?.focus()
}

// A read that takes the focused button away leaves the focus in the box.
watch(
  () => props.shown,
  async () => {
    const held = box.value?.contains(document.activeElement) === true

    await nextTick()

    if (held && focusFell()) {
      await focusAfter()
    }
  },
)

function openOffer(): void {
  alert.value = null
  void offering.value?.open()
}

function askToStop(name: string): void {
  // Taken before the question: a read that comes while it stands does not move what is ended.
  const { slug, name: called } = flow.value
  const { stamp } = tool.value

  alert.value = null
  void question.value?.open(
    stopWords(called, name),
    writeAsked(() => saveTool(slug, null, stamp), TOOL.stopped, { words: TOOL_LOST, wasMade: () => offer.value === null }),
  )
}

async function saved(): Promise<void> {
  emit('said', TOOL.saved)
  await focusAfter()
}
</script>

<template>
  <section ref="box" tabindex="-1" :aria-labelledby="headingId" :class="flowBoxClass">
    <FlowBoxHead :heading-id="headingId" :heading="TOOL.heading" :line="TOOL.lead" quiet>
      <!-- One button through an offer made and ended, so that it keeps the focus; under 640 px as wide as the box. -->
      <button v-if="may && (offer !== null || active)" ref="headButton" type="button" :class="wayInClass" @click="openOffer">
        {{ offer === null ? TOOL.offer : TOOL.edit }}
      </button>
    </FlowBoxHead>

    <AlertLine v-if="alert !== null" ref="alertBox">{{ alert }}</AlertLine>

    <template v-if="offer === null">
      <p class="m-0 max-w-[80ch]">{{ TOOL.notOffered }}</p>
      <p v-if="!active" class="m-0 max-w-[80ch] text-muted">{{ TOOL.onceActive }}</p>
    </template>
    <div v-else class="flex min-w-0 flex-col gap-1">
      <p class="m-0 flex flex-wrap items-center gap-x-2.5 gap-y-1">
        <ModePill mode="on" />{{ ' ' }}
        <code class="font-semibold" :class="[codeClass, wrapClass]">{{ offer.name }}</code>
      </p>
      <p class="m-0 max-w-[80ch] whitespace-pre-line" :class="wrapClass">{{ offer.text }}</p>
      <p class="m-0 max-w-[80ch] text-muted" :class="wrapClass">{{ takesWords(tool.takes) }}</p>
      <p class="m-0 max-w-[80ch]" :class="wrapClass">{{ sinceWords(offer) }}{{ tool.calls === null ? '' : ` ${callsWords(tool.calls)}` }}</p>
      <WarningLine v-for="warning in warnings" :key="warning" small :parts="[{ text: warning, strong: false }]" />
      <WarningLine v-if="tool.calls === null" small><LineParts :parts="AGENTS.noTables" /></WarningLine>
      <p v-else-if="warnings.length === 0" class="m-0 max-w-[80ch] text-muted"><LineParts :parts="REACHED" link="text-ink underline" /></p>
      <p v-if="may" class="m-0 mt-1">
        <button type="button" :class="secondaryButtonClass" @click="askToStop(offer.name)">{{ TOOL.stop }}</button>
      </p>
      <p v-else class="m-0 max-w-[80ch] text-muted">{{ TOOL.readOnly }}</p>
    </div>
    <p v-if="offer === null && !may" class="m-0 max-w-[80ch] text-muted">{{ TOOL.readOnly }}</p>

    <OfferFlow ref="offering" :flow="flow" :tool="tool" :reread="reread" :write="write" @saved="saved" @gone="focusAfter" />
    <AskFirst ref="question" @done="focusAfter" @gone="focusAfter" />
  </section>
</template>
