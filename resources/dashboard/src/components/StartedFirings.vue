<script setup lang="ts">
import { computed, onBeforeUpdate, onUpdated, ref, useId, watch } from 'vue'
import { firingFacts, firingFields, footWords, LISTENER } from '../listener'
import type { FlowListener, KeptFiring } from '../types'
import LineParts from './LineParts.vue'
import ReadingMark from './ReadingMark.vue'
import RowFacts from './RowFacts.vue'
import { helpClass, wrapClass } from '../style'

/** What a watching trigger recorded, newest first. The page adds the earlier ones that `more` asks for to `firings`. */
const props = defineProps<{ listener: FlowListener; firings: KeptFiring[]; more: boolean; loading?: boolean }>()
const emit = defineEmits<{ more: [] }>()

const ids = useId()
const part = ref<HTMLElement | null>(null)
const list = ref<HTMLElement | null>(null)
const foot = computed(() => footWords(props.listener, props.firings.length))

/** The last firing shown when the earlier ones were asked for: the one after it takes the focus when they come. */
let askedAfter: number | null = null

function showMore(): void {
  if (props.loading) {
    return
  }

  askedAfter = props.firings.at(-1)?.id ?? null
  emit('more')
}

// Forgotten at the first change of the rows: a read of the box puts other rows there, and no press asked for those.
watch(
  () => props.firings,
  (firings) => {
    const last = firings.findIndex((firing) => firing.id === askedAfter)
    const next = last === -1 ? undefined : list.value?.children[last + 1]
    askedAfter = null

    if (next instanceof HTMLElement) {
      next.focus()
    }
  },
  { flush: 'post' },
)

/** Whether the focus was in here as the rows and the button are about to be drawn again. */
let held = false

onBeforeUpdate(() => {
  held = part.value?.contains(document.activeElement) === true
})

// What held the focus is gone, and no row that was asked for took it: the last row shown does.
onUpdated(() => {
  const last = list.value?.lastElementChild

  if (held && document.activeElement === document.body && last instanceof HTMLElement) {
    last.focus()
  }
})
</script>

<template>
  <div ref="part" class="flex min-w-0 flex-col">
    <p :id="`${ids}-heading`" class="m-0 mb-1.5 font-semibold">{{ LISTENER.recorded }}</p>
    <!-- Stored text is interpolated only, and wraps anywhere: a key or a value may be of any length. -->
    <ul ref="list" role="list" :aria-labelledby="`${ids}-heading`" class="m-0 flex list-none flex-col p-0">
      <li
        v-for="firing in firings"
        :key="firing.id"
        tabindex="-1"
        class="flex min-w-0 flex-col gap-1 border-t border-line py-2.5 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink"
      >
        <RowFacts>
          <span v-for="(fact, i) in firingFacts(listener, firing)" :key="i" :class="wrapClass"><LineParts :parts="fact" /></span>
        </RowFacts>
        <code class="block whitespace-pre-wrap rounded-lg border border-line bg-badge px-2.5 py-1.5 font-mono text-[13px] [font-variant-ligatures:none] [overflow-wrap:anywhere]">{{ firingFields(firing) }}</code>
        <p v-if="firing.cut === true" :class="helpClass">{{ LISTENER.cut }}</p>
      </li>
    </ul>
    <p v-if="foot !== null || more" class="m-0 flex flex-wrap items-baseline gap-x-3 gap-y-1 border-t border-line pt-2.5 text-muted">
      <span v-if="foot !== null">{{ foot }}</span>
      <button
        v-if="more"
        type="button"
        :aria-disabled="loading ? 'true' : undefined"
        :aria-describedby="`${ids}-heading`"
        class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink"
        @click="showMore"
      >
        <ReadingMark v-if="loading">{{ LISTENER.reading }}</ReadingMark><template v-else>{{ LISTENER.more }}</template>
      </button>
    </p>
  </div>
</template>
