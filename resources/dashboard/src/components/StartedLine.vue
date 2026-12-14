<script setup lang="ts">
import { computed } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { STARTED_HEIGHT } from '../graph/started'
import { CARD_WIDTH } from '../graph/shape'
import type { CanvasLine } from '../trigger'

/**
 * How the flow is started, beside a schedule, webhook, record or event trigger. In the drawing each part truncates, whole
 * in its `title`; a warning is never left to a cut or a colour: its `word` begins the second line and is not cut. The
 * drawing is hidden from a screen reader and has no tab stop: the panel and the list hold the link for a keyboard.
 */
const props = defineProps<{ line: CanvasLine; to: RouteLocationRaw; inDrawing?: boolean; may?: boolean }>()

const parts = computed(() => props.line.rest.split('\n'))
const first = computed(() => parts.value[0] ?? '')
const later = computed(() => parts.value.slice(1).join(' '))
const notes = computed(() => props.line.notes.join(' '))
/** What follows the word on the second line: the counted other times, then a second warning (the first is the word's own). */
const afterWord = computed(() => [later.value, ...props.line.notes.slice(1)].filter((part) => part !== '').join(' '))
const whole = computed(() => `${props.line.strong ?? props.line.code ?? ''}${parts.value.join(' ')}${notes.value === '' ? '' : ` ${notes.value}`}`)
/** The text beside the link on the second line, after the warning word when there is one. */
const beside = computed(() => (props.line.word === null ? later.value : afterWord.value))
/** The panel's and the list's text: the parts, then what is wrong, as sentences. */
const sentences = computed(() => [props.line.said ?? props.line.rest, ...props.line.notes].join(' '))
const SEE = "See the flow's page"
const SET = "Set on the flow's page"
/** The link's words: one who may set the flow's times is led to where they are set. */
const link = computed(() => (props.may === true ? SET : SEE))
</script>

<template>
  <!-- Stored text is interpolated only. The drawing's box is as wide as a card and STARTED_HEIGHT high: two lines. The second is in 12 px, or "Watching only." and the link would not fit. -->
  <div
    v-if="inDrawing"
    class="pointer-events-auto box-border flex flex-col justify-center overflow-hidden rounded-lg border border-dashed px-3 text-[13px] leading-5"
    :class="line.warn ? 'border-warn-line bg-warn-tint text-warn-ink' : 'border-line-strong bg-surface text-ink'"
    :style="{ width: `${CARD_WIDTH}px`, height: `${STARTED_HEIGHT}px` }"
  >
    <p class="m-0 truncate whitespace-nowrap" :title="whole">
      <strong v-if="line.strong !== null" class="font-semibold">{{ line.strong }}</strong
      ><code v-if="line.code !== null" class="font-mono text-[12px] font-semibold">{{ line.code }}</code
      >{{ first }}
    </p>
    <p class="m-0 flex min-w-0 items-center gap-1.5 whitespace-nowrap text-[12px]">
      <span v-if="line.word !== null" class="flex-none font-semibold" :title="[later, notes].filter((part) => part !== '').join(' ')">{{ line.word }}</span>
      <span v-if="beside !== ''" class="min-w-0 truncate" :class="line.warn ? '' : 'text-muted'" :title="beside">{{ beside }}</span>
      <RouterLink :to="to" tabindex="-1" class="nodrag nopan flex-none cursor-pointer font-medium text-inherit underline underline-offset-2">{{ link }}</RouterLink>
    </p>
  </div>

  <div v-else class="flex min-w-0 flex-col gap-1">
    <p class="m-0 min-w-0 text-[13px] leading-[18px] [overflow-wrap:anywhere]" :class="line.warn ? 'text-warn-ink' : ''">
      <strong v-if="line.strong !== null" class="font-semibold">{{ line.strong }}</strong
      ><code v-if="line.code !== null" class="font-mono text-[12px] font-semibold">{{ line.code }}</code
      >{{ sentences }}
    </p>
    <RouterLink :to="to" class="self-start text-[13px] font-medium text-ink underline underline-offset-2 hover:text-accent">{{ link }}</RouterLink>
  </div>
</template>
