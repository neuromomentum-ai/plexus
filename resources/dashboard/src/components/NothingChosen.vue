<script setup lang="ts">
import { ref, useId } from 'vue'
import { EMPTY_PANEL } from '../graph/editWords'
import { sidePanelClass, sidePanelHeadClass } from '../style'

/**
 * The panel when no node is chosen; it stands where the node's panel stands, so the drawing keeps its width. `reach`:
 * what Undo and Redo reach for the reader, `edit` for one who may edit (also told how a node is added), `arrange`
 * for one who may only arrange, nothing for one who may only look. `scrolls`: it scrolls on its own on a wide screen.
 */
defineProps<{ scrolls: boolean; reach: 'edit' | 'arrange' | null }>()

const ids = useId()
const heading = ref<HTMLElement | null>(null)

defineExpose({ focus: () => heading.value?.focus() })
</script>

<template>
  <aside :aria-labelledby="`${ids}-heading`" :tabindex="scrolls ? 0 : undefined" :class="sidePanelClass">
    <div :class="sidePanelHeadClass">
      <h2 :id="`${ids}-heading`" ref="heading" tabindex="-1" class="m-0 text-[15px] font-medium leading-[22px]">{{ EMPTY_PANEL.heading }}</h2>
    </div>

    <div class="flex flex-col gap-3 px-4 pb-4 pt-3.5">
      <p class="m-0 text-[13px] leading-[18px] text-muted">{{ EMPTY_PANEL.choose }}</p>
      <p v-if="reach === 'edit'" class="m-0 text-[13px] leading-[18px] text-muted">{{ EMPTY_PANEL.add }}</p>
      <p v-if="reach !== null" class="m-0 text-[13px] leading-[18px] text-muted">{{ EMPTY_PANEL[reach] }}</p>
    </div>
  </aside>
</template>
