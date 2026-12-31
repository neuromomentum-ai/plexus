<script setup lang="ts">
import { secondaryButtonClass, headingClass, flowBoxClass } from '../style'
import { computed, nextTick, ref, useId, watch } from 'vue'
import PublicAddress from './PublicAddress.vue'
import StartedListener from './StartedListener.vue'
import StartedTimeList from './StartedTimeList.vue'
import StartedTokenList from './StartedTokenList.vue'
import TokensPart from './TokensPart.vue'
import { RUN_NOW } from '../runNow'
import { TIME } from '../schedules/write'
import { ADDRESS_WORDS, leadWords, NO_TIME, REVOKE_WORDS, staleWords, startedHeading, TIMES_ASLEEP_HEADING, TIMES_ASLEEP_WORDS, TOKENS_ASLEEP_HEADING } from '../trigger'
import type { ListedToken } from '../tokens'
import type { FlowListener, FlowTrigger, KeptFiring, RunNowRead } from '../types'

// `firings` are the rows shown of what a watching trigger recorded: the flow's own read, and the earlier ones the page added to it.
const props = defineProps<{ trigger: FlowTrigger; active: number | null; slug: string; can: { run: boolean; trigger: boolean }; runNow: RunNowRead | null; busy?: boolean; alert?: string | null; readAt?: Date | null; failedAt?: Date | null; firings: KeptFiring[]; moreKept: boolean; loadingFirings: boolean; timeNotes?: Record<string, string[]> }>()
defineEmits<{ run: []; add: []; edit: [name: string]; switch: [name: string]; remove: [name: string]; makeToken: []; removeToken: [token: ListedToken]; setMode: [mode: FlowListener['mode']]; moreFirings: [] }>()

const headingId = useId()
const heading = computed(() => startedHeading(props.trigger.kind, props.active))
// Said when a quiet read failed after the last read that got an answer: the box stays as it was read, and says so.
const stale = computed(() => (props.failedAt && props.readAt ? staleWords(props.readAt) : null))
const lead = computed(() => leadWords(props.trigger.kind, props.active, props.trigger.queue, props.trigger.hooks.off, props.can))
const alertBox = ref<HTMLElement | null>(null)
const box = ref<HTMLElement | null>(null)
const listenerPart = ref<InstanceType<typeof StartedListener> | null>(null)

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

// Where the trigger has no part of its own, the box stands for it.
defineExpose({ focusTrigger: () => (listenerPart.value ?? box.value)?.focus(), focusAlert: () => alertBox.value?.focus() })
</script>

<template>
  <!-- Told in words, never by colour or a mark alone. "Run now" is the one button, for one who may run: its refusal stands in its place. -->
  <section ref="box" tabindex="-1" :aria-labelledby="headingId" :class="flowBoxClass">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
      <h2 :id="headingId" :class="headingClass">{{ heading.text }} <code v-if="heading.code" class="font-mono text-[13px] font-normal">{{ heading.code }}</code></h2>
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
        <button type="button" :aria-disabled="busy ? 'true' : undefined" :class="secondaryButtonClass" @click="$emit('add')">
          {{ TIME.add }}
        </button>
      </p>
    </template>

    <template v-if="trigger.kind === 'trigger.webhook'">
      <p v-if="trigger.hooks.off" class="m-0 max-w-[80ch] text-warn-ink">{{ trigger.hooks.off }}</p>
      <PublicAddress v-else-if="trigger.hooks.address" :address="trigger.hooks.address" method="POST" :words="ADDRESS_WORDS" />

      <TokensPart
        :tokens="trigger.hooks.tokens"
        :may="can.trigger"
        :makes="can.trigger && trigger.hooks.address !== null"
        :busy="busy"
        :foot="REVOKE_WORDS(slug, can.trigger)"
        quiet
        @make="$emit('makeToken')"
        @remove="(token) => $emit('removeToken', token)"
      />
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
