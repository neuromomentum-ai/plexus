<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { buttons, facts, lead, LISTENER, mayNotWords, modeWords, noteParts, pendingWords, pill, schedulerWords } from '../listener'
import type { FlowListener, KeptFiring } from '../types'
import StartedFirings from './StartedFirings.vue'

/** A record's or an event's trigger in the box that says how a flow is started: what it listens to, its mode and what it recorded. */
const props = defineProps<{ listener: FlowListener; slug: string; may: boolean; queue: string | null; busy?: boolean; firings: KeptFiring[]; more: boolean; loading?: boolean }>()
const emit = defineEmits<{ set: [mode: FlowListener['mode']]; more: [] }>()

const ids = useId()
const whole = ref<HTMLElement | null>(null)
const part = ref<HTMLElement | null>(null)

const opening = computed(() => lead(props.listener))
const state = computed(() => pill(props.listener.mode))
const said = computed(() => modeWords(props.listener, props.queue))
/** What waits is said where the mode's sentence is, and nowhere while the box shows a warning in its place. */
const waiting = computed(() => (said.value === null ? null : pendingWords(props.listener)))
/** That nothing asks for the runs of a trigger that is on, said under the mode's sentence and not beside the queue's. */
const unasked = computed(() => (said.value === null || props.listener.mode !== 'on' ? null : schedulerWords(props.listener)))
const actions = computed(() => buttons(props.listener, props.may, props.queue))
const told = computed(() => mayNotWords(props.slug, props.listener.mode))
const recorded = computed(() => props.listener.mode === 'trial' && !props.listener.fixed && props.firings.length > 0)

/** What is wrong, a line each in parts, those in semibold marked `strong`. */
const warnings = computed(() => [
  ...(props.listener.note === null ? [] : [noteParts(props.listener.note)]),
  ...(props.queue === null ? [] : [[{ text: props.queue, strong: false }]]),
])

/** The part's name tells no mode: its pill, its warnings, the sentence of the mode, the scheduler's and what waits do, by their ids in the order drawn. */
const describedBy = computed(() => [`${ids}-mode`, ...warnings.value.map((_, i) => `${ids}-warning-${i}`), ...(said.value === null ? [] : [`${ids}-said`]), ...(unasked.value === null ? [] : [`${ids}-unasked`]), ...(waiting.value === null ? [] : [`${ids}-waiting`])].join(' '))

function set(mode: FlowListener['mode']): void {
  if (!props.busy) {
    emit('set', mode)
  }
}

const focus = (): void => part.value?.focus()

// Where the focus was is read before the trigger is drawn again: the part takes it from a button or a list in here that is gone, from nothing else.
watch(actions, async () => {
  const held = whole.value?.contains(document.activeElement) === true
  await nextTick()

  if (held && document.activeElement === document.body) {
    focus()
  }
})

defineExpose({ focus })

const codeClass = 'font-mono text-[13px] [font-variant-ligatures:none]'
const pillInk = { warn: 'border-dashed border-warn-ink text-warn-ink', good: 'border-solid border-pass text-pass-ink', muted: 'border-solid border-edge text-muted' }
const buttonClass = 'cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink'
</script>

<template>
  <div ref="whole" class="@container min-w-0 [overflow-wrap:anywhere]">
    <!-- Stored text is interpolated only, and wraps anywhere. What was recorded stands beside the rest where the box is wide enough for both. -->
    <div class="flex flex-col gap-x-8 gap-y-3.5 @min-[900px]:flex-row @min-[900px]:items-start">
      <div class="flex min-w-0 flex-col gap-2.5 @min-[900px]:flex-[1_1_420px]">
        <p class="m-0 max-w-[80ch] text-muted">{{ opening.before }}<code :class="codeClass">{{ opening.code }}</code>{{ opening.after }}</p>

        <dl class="m-0 flex flex-wrap gap-x-7 gap-y-1.5">
          <div v-for="fact in facts(listener)" :key="fact.label" class="flex min-w-0 flex-col">
            <dt class="text-[13px] leading-[18px] text-muted">{{ fact.label }}</dt>
            <dd v-for="(line, l) in fact.lines" :key="l" class="m-0"><template v-for="(piece, p) in line" :key="p"><code v-if="typeof piece !== 'string'" :class="[codeClass, 'whitespace-pre-wrap']">{{ piece.code }}</code><template v-else>{{ piece }}</template></template></dd>
            <dd v-if="fact.lines === undefined" class="m-0"><template v-for="(name, i) in fact.code" :key="name"><template v-if="i > 0">, </template><code :class="codeClass">{{ name }}</code></template>{{ fact.words }}</dd>
          </div>
        </dl>

        <div
          ref="part"
          role="group"
          tabindex="-1"
          :aria-labelledby="`${ids}-label`"
          :aria-describedby="describedBy"
          class="flex min-w-0 flex-col gap-2 rounded-[10px] border border-line bg-ground px-3.5 py-3 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink"
        >
          <p class="m-0 flex flex-wrap items-center gap-x-2.5 gap-y-1.5">
            <span :id="`${ids}-label`" class="font-semibold">{{ LISTENER.label }}</span>
            <span :id="`${ids}-mode`" class="whitespace-nowrap rounded-full border px-2 text-[13px]" :class="pillInk[state.tone]">{{ state.word }}</span>
          </p>
          <p v-for="(line, i) in warnings" :id="`${ids}-warning-${i}`" :key="i" class="m-0 flex max-w-[80ch] items-start gap-1.5 text-warn-ink">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 16 16" class="mt-[3px] flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" /></svg>
            <span class="min-w-0"><template v-for="(words, w) in line" :key="w"><b v-if="words.strong" class="font-semibold">{{ words.text }}</b><template v-else>{{ words.text }}</template></template></span>
          </p>
          <p v-if="said !== null" :id="`${ids}-said`" class="m-0 max-w-[80ch]">{{ said.before }}<b v-if="said.strong !== null" class="font-semibold">{{ said.strong }}</b>{{ said.after }}</p>
          <p v-if="unasked !== null" :id="`${ids}-unasked`" class="m-0 flex max-w-[80ch] items-start gap-1.5 text-warn-ink">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 16 16" class="mt-[3px] flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M8 2.5 14 13H2L8 2.5ZM8 6.5v3M8 11.3v.2" /></svg>
            <span class="min-w-0">{{ unasked }}</span>
          </p>
          <p v-if="waiting !== null" :id="`${ids}-waiting`" class="m-0 max-w-[80ch]">{{ waiting }}</p>
          <p v-if="actions.length > 0" class="m-0 flex flex-wrap gap-2">
            <!-- Keyed by its mode: none turns into another under the focus. -->
            <button
              v-for="action in actions"
              :key="action.mode"
              type="button"
              :aria-label="action.label"
              :aria-disabled="busy ? 'true' : undefined"
              class="h-8"
              :class="action.filled ? 'primary-action px-3' : buttonClass"
              @click="set(action.mode)"
            >
              {{ action.word }}
            </button>
          </p>
        </div>

        <!-- Not where the fields differ: there the command is refused too, and the note says what helps. -->
        <p v-if="!may && !listener.fixed" class="m-0 max-w-[80ch] text-muted">{{ told.before }}<code :class="codeClass">{{ told.code }}</code>{{ told.after }}</p>
      </div>

      <StartedFirings v-if="recorded" :listener="listener" :firings="firings" :more="more" :loading="loading" class="@min-[900px]:flex-[1_1_480px]" @more="emit('more')" />
    </div>
  </div>
</template>
