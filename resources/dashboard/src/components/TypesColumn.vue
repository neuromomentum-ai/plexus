<script setup lang="ts">
import { useId } from 'vue'
import type { Registry } from '../types'
import NodePalette from './NodePalette.vue'

/** `open`: the list is unfolded, under the width at which it is a column of its own. `registry`: null shows no types yet. */
defineProps<{ registry: Registry | null }>()
const open = defineModel<boolean>('open', { required: true })
defineEmits<{ add: [type: string] }>()
const listId = useId()
</script>

<template>
  <div class="flex min-w-0 flex-none flex-col border-b border-line bg-surface lg:border-b-0">
    <button
      type="button"
      :aria-expanded="open ? 'true' : 'false'"
      :aria-controls="listId"
      class="flex min-h-11 cursor-pointer items-center gap-2 border-0 bg-surface px-gutter text-left font-medium text-ink lg:hidden"
      @click="open = !open"
    >
      <svg aria-hidden="true" width="10" height="6" viewBox="0 0 10 6" class="flex-none fill-none stroke-ink stroke-[1.6]" :class="open ? 'rotate-180' : ''">
        <path d="M1 1l4 4 4-4" />
      </svg>
      Add a node
    </button>
    <NodePalette
      :id="listId"
      :registry="registry"
      class="relative min-h-0 flex-col gap-3.5 border-line px-3 py-3.5 lg:flex lg:w-[232px] lg:flex-1 lg:overflow-y-auto lg:border-r"
      :class="open ? 'flex border-t border-line lg:border-t-0' : 'hidden'"
      @add="$emit('add', $event)"
    />
  </div>
</template>
