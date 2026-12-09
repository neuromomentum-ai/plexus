<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import PageState from '../components/PageState.vue'
import { get } from '../api'
import { type Bubble, bubbles, CONVERSATIONS, conversationPath, conversationTitle, runsOfThread, withEarlier } from '../conversations/page'
import { EARLIER_TURNS, headWords, keyShown, retentionLine } from '../conversations/words'
import { useResource } from '../resource'
import type { ConversationAnswer } from '../types'

/**
 * A conversation, I3, at `/conversations/:id`: words first, what the user said on the left and what was answered on the
 * right, in the order it happened. A run's answer carries its run (a link), version, end, tag and cost; a failed run says
 * so with its failure; a refused turn is drawn in the warning's look with the limit's line; an entry of the application
 * is dashed. The head says the thread, its span, its counts and its cost, with "Its runs", and the housekeeping's rule
 * when a retention is set. The newest fifty turns are read first; "Earlier turns" reads the fifty before, in place. At a
 * phone's width the bubbles take the whole width (I4).
 */
const props = defineProps<{ id: string }>()

const route = useRoute()

const { data, state } = useResource<ConversationAnswer>(() => conversationPath(props.id))

/** What is shown: the answer read, with the earlier turns read since put ahead of its own. */
const shown = ref<ConversationAnswer | null>(null)
const earlierState = ref<'idle' | 'reading' | 'failed'>('idle')
watch(data, (read) => {
  shown.value = read
  earlierState.value = 'idle'
})

const thread = computed(() => shown.value?.thread ?? null)
const shownKey = computed(() => (thread.value === null ? '' : keyShown(thread.value.key, thread.value.id)))
const drawn = computed<Bubble[]>(() => bubbles(shown.value?.turns ?? []))
const retention = computed(() => retentionLine(shown.value?.retention_days ?? null))

// The title names the thread and the flow once they are read; the router titled the page before that.
watch([thread, () => route.fullPath], () => {
  if (route.name === 'conversation' && thread.value !== null) {
    document.title = conversationTitle(thread.value)
  }
})

const list = ref<HTMLOListElement | null>(null)
const earlierButton = ref<HTMLButtonElement | null>(null)

/**
 * Reads the turns before those shown and puts them ahead; the reader is taken to the first of them. A read that fails
 * gives the focus back to the button, which was disabled while it read.
 */
async function earlier(): Promise<void> {
  const now = shown.value

  if (now === null || now.earlier === null || earlierState.value === 'reading') {
    return
  }

  earlierState.value = 'reading'

  try {
    const before = await get<ConversationAnswer>(conversationPath(props.id, now.earlier))

    if (shown.value !== now) {
      return
    }

    shown.value = withEarlier(before, now)
    earlierState.value = 'idle'
    await nextTick()
    list.value?.querySelector<HTMLElement>('li')?.focus()
  } catch {
    if (shown.value !== now) {
      return
    }

    earlierState.value = 'failed'
    await nextTick()
    earlierButton.value?.focus()
  }
}

const LOOKS: Record<Bubble['look'], string> = {
  user: 'self-start border-solid border-line bg-surface',
  answer: 'self-end border-solid border-line bg-badge',
  failed: 'self-end border-solid border-fail-line bg-fail-tint',
  refused: 'self-end border-solid border-warn-ink bg-warn-tint',
  application: 'self-end border-dashed border-line-strong bg-surface',
}
const bubbleClass = 'box-border flex min-w-0 max-w-[min(640px,92%)] flex-col gap-1 rounded-xl border px-3.5 py-2.5 [overflow-wrap:anywhere] outline-offset-2 max-sm:max-w-full max-sm:self-stretch'
const smallClass = 'm-0 text-[13px] leading-5'
</script>

<template>
  <!-- The page keeps to I3's measure (960 px) from the frame's left edge. -->
  <div class="flex w-full max-w-[960px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav v-if="thread" aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'versions', params: { slug: thread.flow.slug } }" class="min-w-0 text-muted no-underline [overflow-wrap:anywhere]">{{ thread.flow.name }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <RouterLink :to="{ name: 'conversations', params: { slug: thread.flow.slug } }" class="text-muted no-underline">{{ CONVERSATIONS.breadcrumb }}</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <span class="min-w-0 text-ink [overflow-wrap:anywhere]">{{ shownKey }}</span>
      </nav>
      <div class="flex flex-wrap items-start gap-x-6 gap-y-3">
        <div class="flex min-w-0 flex-[1_1_420px] flex-col gap-1.5">
          <h1 class="m-0 text-2xl font-bold leading-8 [overflow-wrap:anywhere] max-sm:text-[22px] max-sm:leading-7">
            {{ thread ? CONVERSATIONS.conversationHeading(thread.flow.name) : CONVERSATIONS.aConversation }}
          </h1>
          <p v-if="thread" class="m-0 max-w-[80ch] text-muted [overflow-wrap:anywhere]">
            {{ CONVERSATIONS.thread }} <span class="font-mono text-[13px] text-ink">{{ shownKey }}</span>, {{ headWords(thread) }}
          </p>
          <p v-if="thread && retention" class="m-0 max-w-[80ch] text-muted">{{ retention }}</p>
        </div>
        <RouterLink
          v-if="thread"
          :to="runsOfThread(thread.id)"
          class="box-border flex h-9 items-center justify-center rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink no-underline max-sm:h-11 max-sm:w-full"
        >
          {{ CONVERSATIONS.runs }}
        </RouterLink>
      </div>
    </div>

    <PageState :state="state" :missing="CONVERSATIONS.missing">
      <section
        v-if="shown"
        :aria-label="CONVERSATIONS.theConversation"
        class="flex min-w-0 flex-col gap-2.5 rounded-xl border border-line bg-surface px-6 py-5 max-sm:border-0 max-sm:bg-transparent max-sm:p-0"
      >
        <div v-if="shown.earlier !== null || earlierState === 'failed'" class="flex flex-wrap items-center gap-x-3 gap-y-1">
          <button
            v-if="shown.earlier !== null"
            ref="earlierButton"
            type="button"
            class="box-border h-9 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-semibold text-ink max-sm:h-11 max-sm:w-full"
            :disabled="earlierState === 'reading'"
            @click="earlier"
          >
            {{ earlierState === 'reading' ? CONVERSATIONS.readingEarlier : EARLIER_TURNS }}
          </button>
          <p role="status" :class="earlierState === 'failed' ? 'm-0 text-fail' : 'sr-only'">{{ earlierState === 'failed' ? CONVERSATIONS.earlierUnread : '' }}</p>
        </div>
        <p v-if="drawn.length === 0" class="m-0 text-muted">{{ CONVERSATIONS.noTurn }}</p>
        <ol v-else ref="list" role="list" class="m-0 flex list-none flex-col gap-2.5 p-0">
          <li v-for="(bubble, at) in drawn" :key="bubble.key" :tabindex="at === 0 ? -1 : undefined" :class="[bubbleClass, LOOKS[bubble.look]]">
            <p :class="[smallClass, bubble.look === 'refused' ? 'font-medium text-warn-ink' : 'text-muted']">{{ bubble.head }}</p>
            <p v-for="(text, place) in bubble.texts" :key="place" :class="['m-0 whitespace-pre-line', bubble.look === 'failed' ? 'text-fail-ink' : '']">{{ text }}</p>
            <p v-if="bubble.run" :class="[smallClass, 'text-muted']">
              <RouterLink :to="`/runs/${bubble.run.id}`" class="text-ink underline">{{ bubble.run.label }}</RouterLink
              ><template v-if="bubble.run.rest !== ''"> · {{ bubble.run.rest }}</template>
            </p>
            <p v-if="bubble.foot" :class="[smallClass, 'text-muted']">{{ bubble.foot }}</p>
          </li>
        </ol>
      </section>
    </PageState>
  </div>
</template>
