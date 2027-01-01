<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { FLOWS, FLOWS_ROWS, type FlowsAsked, type FlowsOf } from '../flows/listed'
import { SEARCH_FIELD } from '../graph/palette'
import { secondaryButtonClass } from '../style'

/** The row over Flows' list. `asked` is what the address holds, which may still be behind what is typed. */
const props = defineProps<{ asked: FlowsAsked; counts: Record<FlowsOf, number>; found: number; all: number }>()
const emit = defineEmits<{ ask: [asked: FlowsAsked] }>()

/** The least time between two asks of typed keys: a browser refuses to write the address many times in a short time. */
const ASK_EVERY_MS = 350

const typed = ref(props.asked.typed)
const field = ref<HTMLInputElement | null>(null)
/** The texts asked for that the address has not come to yet. */
const sent: string[] = []
/** Runs while no typed key may ask. */
let pause: ReturnType<typeof setTimeout> | undefined
/** Whether a key waits for the end of the pause. */
let waiting = false

function ask(of: FlowsOf): void {
  waiting = false

  // A text the address already holds drops those still on their way.
  if (typed.value === props.asked.typed) {
    sent.length = 0
  } else {
    sent.push(typed.value)
  }

  emit('ask', { typed: typed.value, of, rows: FLOWS_ROWS })
}

function search(): void {
  if (pause !== undefined) {
    waiting = true

    return
  }

  ask(props.asked.of)
  pause = setTimeout(() => {
    pause = undefined

    if (waiting) {
      search()
    }
  }, ASK_EVERY_MS)
}

function clear(): void {
  typed.value = ''
  ask(props.asked.of)
  field.value?.focus()
}

watch(
  () => props.asked.typed,
  (held) => {
    const own = sent.indexOf(held)

    if (own >= 0) {
      sent.splice(0, own + 1)

      return
    }

    sent.length = 0
    waiting = false
    typed.value = held
  },
)

onBeforeUnmount(() => clearTimeout(pause))

defineExpose({ clear })
</script>

<template>
  <div class="mb-3.5 flex flex-wrap items-center gap-2">
    <div class="max-w-[320px] flex-[1_1_240px]">
      <input
        ref="field"
        v-model="typed"
        type="search"
        :placeholder="FLOWS.search"
        :aria-label="FLOWS.search"
        autocomplete="off"
        spellcheck="false"
        :class="SEARCH_FIELD"
        @input="search"
      />
    </div>
    <!-- Its buttons wrap with the row, so the first stands beside the field on a narrow screen. -->
    <div role="group" :aria-label="FLOWS.which" class="contents">
      <button
        v-for="(held, kind) in counts"
        :key="kind"
        type="button"
        :aria-pressed="asked.of === kind"
        :class="asked.of === kind ? 'primary-action h-8 px-3' : secondaryButtonClass"
        @click="asked.of === kind || ask(kind)"
      >
        {{ FLOWS.button(kind, held) }}
      </button>
    </div>
    <p role="status" class="m-0 ml-auto text-muted">{{ FLOWS.found(found, all) }}</p>
  </div>
</template>
