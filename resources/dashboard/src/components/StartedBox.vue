<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { copyText } from '../clipboard'
import StartedListener from './StartedListener.vue'
import StartedTimeList from './StartedTimeList.vue'
import StartedTokenList from './StartedTokenList.vue'
import { RUN_NOW } from '../runNow'
import { TIME } from '../schedules/write'
import { ADDRESS_WORDS, leadWords, NO_TIME, NO_TOKEN, REVOKE_WORDS, staleWords, startedHeading, TIMES_ASLEEP_HEADING, TIMES_ASLEEP_WORDS, TOKENS_ASLEEP_HEADING } from '../trigger'
import { TOKEN } from '../tokens'
import type { FlowListener, FlowTrigger, KeptFiring, ListedToken, RunNowRead } from '../types'

// `firings` are the rows shown of what a watching trigger recorded: the flow's own read, and the earlier ones the page added to it.
const props = defineProps<{ trigger: FlowTrigger; active: number | null; slug: string; can: { run: boolean; trigger: boolean }; runNow: RunNowRead | null; busy?: boolean; alert?: string | null; readAt?: Date | null; failedAt?: Date | null; firings: KeptFiring[]; moreKept: boolean; loadingFirings: boolean; timeNotes?: Record<string, string[]> }>()
defineEmits<{ run: []; add: []; edit: [name: string]; switch: [name: string]; remove: [name: string]; makeToken: []; removeToken: [token: ListedToken]; setMode: [mode: FlowListener['mode']]; moreFirings: [] }>()

const headingId = useId()
const heading = computed(() => startedHeading(props.trigger.kind, props.active))
// Said when a quiet read failed after the last read that got an answer: the box stays as it was read, and says so.
const stale = computed(() => (props.failedAt && props.readAt ? staleWords(props.readAt) : null))
const lead = computed(() => leadWords(props.trigger.kind, props.active, props.trigger.queue, props.trigger.hooks.off, props.can))
const alertBox = ref<HTMLElement | null>(null)
const listenerPart = ref<InstanceType<typeof StartedListener> | null>(null)
const addressBlock = ref<HTMLElement | null>(null)
// What copying the address said: the line is there from the start, so a screen reader hears it.
const addressSaid = ref('')

/** The address is copied as the block shows it, without the verb that stands before it. */
async function copyAddress(): Promise<void> {
  const address = props.trigger.hooks.address

  if (address !== null) {
    addressSaid.value = (await copyText(address, addressBlock.value)) ? TOKEN.copied : TOKEN.notCopied
  }
}

// A refusal said in the box is moved to, as a dialog's is: the press that caused it was on a button that may have been redrawn.
watch(
  () => props.alert,
  async (said) => {
    // Read before the box is drawn again: an alert that goes with the focus on it leaves it to the trigger's part, unless something else took it.
    const held = !said && alertBox.value !== null && document.activeElement === alertBox.value

    await nextTick()

    if (said) {
      alertBox.value?.focus()
    } else if (held && document.activeElement === document.body) {
      listenerPart.value?.focus()
    }
  },
)

defineExpose({ focusTrigger: () => listenerPart.value?.focus(), focusAlert: () => alertBox.value?.focus() })
</script>

<template>
  <!-- Told in words, never by colour or a mark alone. "Run now" is the one button, for one who may run: its refusal stands in its place. -->
  <section :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-2.5 rounded-xl border border-line bg-surface px-[18px] py-4">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
      <h2 :id="headingId" class="m-0 text-base font-semibold leading-6">{{ heading.text }} <code v-if="heading.code" class="font-mono text-[13px] font-normal">{{ heading.code }}</code></h2>
      <template v-if="can.run && runNow !== null">
        <button v-if="runNow.refusal === null" type="button" class="primary-action h-8 px-3" @click="$emit('run')">{{ RUN_NOW.button }}</button>
        <p v-else class="m-0 max-w-[60ch] text-[13px] text-warn-ink">{{ runNow.refusal }}</p>
      </template>
    </div>
    <!-- Heard when it comes: the line is there from the start, empty and out of the flow, and holds no role of "status", for the box's own copy line is the one status a locator may find in it. -->
    <div aria-live="polite" :class="stale ? 'm-0 max-w-[80ch] text-muted' : 'sr-only'">{{ stale }}</div>
    <p v-if="alert" ref="alertBox" role="alert" tabindex="-1" class="m-0 max-w-[80ch] text-[13px] text-fail-ink">{{ alert }}</p>
    <p v-if="lead" class="m-0 max-w-[80ch] text-muted">{{ lead }}</p>
    <!-- It says the queue's sentence itself, beside its mode. -->
    <StartedListener
      v-if="trigger.listener"
      ref="listenerPart"
      :listener="trigger.listener"
      :slug="slug"
      :may="can.trigger"
      :queue="trigger.queue"
      :busy="busy"
      :firings="firings"
      :more="moreKept"
      :loading="loadingFirings"
      @set="(mode) => $emit('setMode', mode)"
      @more="$emit('moreFirings')"
    />
    <p v-for="(sentence, i) in trigger.asleep" :key="`asleep-${i}`" class="m-0 max-w-[80ch] text-warn-ink">{{ sentence }}</p>
    <p v-if="trigger.queue && !trigger.listener" class="m-0 max-w-[80ch] text-warn-ink">{{ trigger.queue }}</p>

    <template v-if="trigger.kind === 'trigger.schedule'">
      <p v-if="trigger.schedules.length === 0" class="m-0 max-w-[80ch] text-warn-ink">{{ NO_TIME }}</p>
      <StartedTimeList v-else :entries="trigger.schedules" :may="can.trigger" :busy="busy" awake :queued="trigger.queue !== null" :notes="timeNotes" @edit="(name) => $emit('edit', name)" @switch="(name) => $emit('switch', name)" @remove="(name) => $emit('remove', name)" />
      <p v-if="can.trigger" class="m-0">
        <button type="button" :aria-disabled="busy ? 'true' : undefined" class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink" @click="$emit('add')">
          {{ TIME.add }}
        </button>
      </p>
    </template>

    <template v-if="trigger.kind === 'trigger.webhook'">
      <p v-if="trigger.hooks.off" class="m-0 max-w-[80ch] text-warn-ink">{{ trigger.hooks.off }}</p>
      <div v-else-if="trigger.hooks.address" class="flex min-w-0 flex-col gap-1.5">
        <p class="m-0 font-semibold">The address</p>
        <code class="block max-w-full whitespace-pre-wrap rounded-lg border border-line bg-badge px-2.5 py-1.5 font-mono text-[13px] [overflow-wrap:anywhere]">POST <span ref="addressBlock">{{ trigger.hooks.address }}</span></code>
        <p class="m-0 flex flex-wrap items-center gap-x-3 gap-y-1">
          <button type="button" class="h-[30px] cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink" @click="copyAddress">{{ TOKEN.copyAddress }}</button>
          <span role="status" class="min-w-0 text-[13px] [overflow-wrap:anywhere]">{{ addressSaid }}</span>
        </p>
        <p class="m-0 max-w-[80ch] text-muted">{{ ADDRESS_WORDS }}</p>
      </div>

      <div class="mt-1 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <p class="m-0 font-semibold">Tokens</p>
        <button
          v-if="can.trigger && trigger.hooks.address !== null"
          type="button"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="$emit('makeToken')"
        >
          {{ TOKEN.make }}
        </button>
      </div>
      <p v-if="trigger.hooks.tokens.length === 0" class="m-0 text-muted">{{ NO_TOKEN }}</p>
      <StartedTokenList v-else :tokens="trigger.hooks.tokens" :may="can.trigger" :busy="busy" @remove="(token) => $emit('removeToken', token)" />
      <p class="m-0 max-w-[80ch] text-muted">{{ REVOKE_WORDS(slug, can.trigger) }}</p>
    </template>

    <!-- Times and tokens the active version does not start, after the awake block, so it is not pushed down: listed as the awake ones are, with no "Next:" and no "Add a time". -->
    <template v-if="trigger.kind !== 'trigger.schedule' && trigger.schedules.length > 0">
      <p class="m-0 mt-1 font-semibold">{{ TIMES_ASLEEP_HEADING }}</p>
      <StartedTimeList :entries="trigger.schedules" :may="can.trigger" :busy="busy" :awake="false" :queued="trigger.queue !== null" :notes="timeNotes" @edit="(name) => $emit('edit', name)" @switch="(name) => $emit('switch', name)" @remove="(name) => $emit('remove', name)" />
      <p class="m-0 max-w-[80ch] text-muted">{{ TIMES_ASLEEP_WORDS(can.trigger) }}</p>
    </template>
    <template v-if="trigger.kind !== 'trigger.webhook' && trigger.hooks.tokens.length > 0">
      <p class="m-0 mt-1 font-semibold">{{ TOKENS_ASLEEP_HEADING }}</p>
      <StartedTokenList :tokens="trigger.hooks.tokens" :may="can.trigger" :busy="busy" @remove="(token) => $emit('removeToken', token)" />
      <p class="m-0 max-w-[80ch] text-muted">{{ REVOKE_WORDS(slug, can.trigger) }}</p>
    </template>
  </section>
</template>
