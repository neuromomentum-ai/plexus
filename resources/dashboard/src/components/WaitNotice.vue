<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { isNavigationFailure, NavigationFailureType, useRouter, type NavigationFailure } from 'vue-router'
import { focusHeading } from '../navigation'
import { RUN_STATUS } from '../runs/names'
import { noticeWords, WAIT } from '../runs/waits'
import type { WaitListed } from '../types'
import WaitMark from './WaitMark.vue'

/** A card in the corner that says what has started to wait for a person; `seen` when it is closed or its link followed. */
const props = defineProps<{ waits: readonly WaitListed[]; left: boolean }>()
const emit = defineEmits<{ seen: [] }>()

/** How long the region stands empty before its first words: one that comes with them already in it may not be read out. */
const REGION_FIRST_MS = 100

const words = computed(() => {
  const [newest, ...others] = props.waits

  return newest === undefined ? null : noticeWords([newest, ...others])
})
const to = computed(() =>
  props.waits.length === 1 ? { name: 'run', params: { id: String(props.waits[0]!.run_id) } } : { name: 'runs', query: { status: RUN_STATUS.waiting } },
)

// No page has the region until there is something to say; from then on it stays, empty when there is nothing.
const region = ref(false)
const speaks = ref(false)
watch(
  () => words.value !== null,
  (some) => {
    if (some && !region.value) {
      region.value = true
      setTimeout(() => {
        speaks.value = true
      }, REGION_FIRST_MS)
    }
  },
  { immediate: true },
)

const card = ref<HTMLElement | null>(null)
/** What had the focus before the card was reached. */
let before: EventTarget | null = null

function entered(event: FocusEvent): void {
  if (!(event.relatedTarget instanceof Node) || !card.value?.contains(event.relatedTarget)) {
    before = event.relatedTarget
  }
}

// A card that goes with the focus in it gives it back, unless a page that opens meanwhile has taken it.
watch(words, async (now) => {
  if (now !== null || !card.value?.contains(document.activeElement)) {
    return
  }

  await nextTick()

  if (document.activeElement !== document.body) {
    return
  }

  if (before instanceof HTMLElement && before.isConnected) {
    before.focus({ preventScroll: true })
  } else {
    void focusHeading()
  }
})

const router = useRouter()

/** The link is followed unless the page refused to be left, as one with unsaved edits may; one that leads to the page shown opens it anew. */
async function follow(event: MouseEvent, navigate: (event: MouseEvent) => Promise<void | NavigationFailure>): Promise<void> {
  const failure = await navigate(event)

  if (isNavigationFailure(failure, NavigationFailureType.aborted)) {
    return
  }

  if (isNavigationFailure(failure, NavigationFailureType.duplicated)) {
    await router.replace({ ...to.value, force: true })
  }

  emit('seen')
}
</script>

<template>
  <div v-if="region" role="status" class="fixed inset-x-3 bottom-3 z-30 sm:bottom-5 sm:w-[380px]" :class="left ? 'sm:left-5 sm:right-auto' : 'sm:left-auto sm:right-5'">
    <div
      v-if="speaks && words !== null"
      ref="card"
      class="flex items-start gap-3 rounded-xl border border-warn-ink bg-surface px-[18px] py-4 shadow-[0_8px_28px_rgb(24_24_27/0.18)]"
      @focusin="entered"
    >
      <WaitMark :size="18" class="mt-0.5" />
      <div class="flex min-w-0 flex-auto flex-col gap-1 [overflow-wrap:anywhere]">
        <p class="m-0 text-[15px] font-semibold leading-[22px]">{{ words.heading }}</p>
        <p v-if="words.asked !== null" class="m-0 line-clamp-3">{{ words.asked }}</p>
        <p class="m-0 text-[13px] leading-[18px] text-muted">{{ words.under }}</p>
        <RouterLink v-slot="{ href, navigate }" :to="to" custom>
          <a :href="href" class="primary-action mt-2 min-h-9 self-start px-3.5 font-semibold" @click="follow($event, navigate)">{{ words.link }}</a>
        </RouterLink>
      </div>
      <button type="button" :aria-label="WAIT.closeNotice" class="-mr-2 -mt-1.5 flex size-8 flex-none cursor-pointer items-center justify-center rounded-lg border-0 bg-transparent p-0 text-muted" @click="emit('seen')">
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="fill-none stroke-current stroke-[1.8] [stroke-linecap:round]">
          <path d="M3 3l8 8M11 3l-8 8" />
        </svg>
      </button>
    </div>
  </div>
</template>
