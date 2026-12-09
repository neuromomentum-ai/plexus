<script setup lang="ts">
import { computed, ref } from 'vue'
import { barName, spareWords } from '../graph/editWords'
import type { Reader } from '../graph/menus'
import { typeWords } from '../graph/shape'
import type { GraphNode } from '../types'
import TypeIcon from './TypeIcon.vue'

/**
 * The panel when several nodes are chosen (E4): it stands where the node's panel stands, so the drawing keeps its width. It
 * says how many, lists them in the choice's order (each line chooses that node alone), and says what the reader may do with
 * them: everyone may copy them (6.1); one who may edit may duplicate and delete them; one who may edit or arrange is told that
 * a drag moves them together.
 * `scrolls`: it scrolls on its own (on a wide screen), as the node's panel does.
 */
const props = defineProps<{ nodes: GraphNode[]; reader: Reader; scrolls: boolean }>()
const emit = defineEmits<{ choose: [id: string]; duplicate: []; copy: []; delete: [] }>()

const heading = ref<HTMLElement | null>(null)

const count = computed(() => props.nodes.length)
const drags = computed(() => props.reader !== 'view')

defineExpose({ focus: () => heading.value?.focus() })

const button = 'h-8 cursor-pointer self-start rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium'
</script>

<template>
  <aside aria-label="Chosen nodes" :tabindex="scrolls ? 0 : undefined" class="relative flex min-w-0 flex-col border-0 border-t border-solid border-line bg-surface lg:border-t-0 lg:border-l">
    <div class="flex flex-wrap items-baseline gap-x-2.5 gap-y-1 border-b border-line px-4 py-3.5">
      <h2 ref="heading" tabindex="-1" class="m-0 text-[15px] font-medium leading-[22px]">{{ count }} nodes chosen</h2>
    </div>

    <div class="flex flex-col gap-4 px-4 pb-4 pt-3.5">
      <ul role="list" class="m-0 flex list-none flex-col overflow-hidden rounded-lg border border-solid border-line p-0">
        <li v-for="node in nodes" :key="node.id" class="border-0 border-b border-solid border-line last:border-b-0">
          <button
            type="button"
            class="flex min-h-9 w-full min-w-0 cursor-pointer items-center gap-2.5 border-0 bg-surface px-2.5 py-1.5 text-left text-[13px] text-ink"
            @click="emit('choose', node.id)"
          >
            <TypeIcon :type="node.type" />
            <span class="min-w-0 break-all font-mono">{{ node.id }}</span>
            <!-- A space between the parts, which the layout does not draw, so the button's name reads as words. -->
            {{ ' ' }}<span class="ml-auto text-muted">{{ typeWords(node.type) }}</span>
          </button>
        </li>
      </ul>

      <div class="flex flex-wrap gap-2">
        <button v-if="reader === 'edit'" type="button" :class="button" @click="emit('duplicate')">{{ barName('Duplicate', count) }}</button>
        <button type="button" :class="button" @click="emit('copy')">{{ barName('Copy', count) }}</button>
      </div>

      <p class="m-0 text-[13px] leading-[18px] text-muted">
        <template v-if="drags">{{ spareWords(count) }}{{ ' ' }}</template>Shift-click a node to add it or take it out.
      </p>
      <p class="m-0 text-[13px] leading-[18px] text-muted">Settings show when one node is chosen.</p>

      <button v-if="reader === 'edit'" type="button" :class="`${button} text-fail-ink`" @click="emit('delete')">{{ barName('Delete', count) }}</button>
    </div>
  </aside>
</template>
