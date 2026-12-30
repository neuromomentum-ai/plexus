<script setup lang="ts">
import { computed } from 'vue'
import { headWords, type ItemGroup } from '../runs/items'
import { wrapClass } from '../style'
import type { RunDetail } from '../types'
import LineParts from './LineParts.vue'
import SmallWarning from './SmallWarning.vue'

/** The head of an item's group in the table of a run's route: a button that opens and closes the rows under it. */
const props = defineProps<{ run: RunDetail; group: ItemGroup; open: boolean }>()
const emit = defineEmits<{ press: [] }>()

const said = computed(() => headWords(props.group, props.run))
</script>

<template>
  <tbody class="border-t border-line">
    <tr class="bg-ground">
      <td colspan="6" class="px-[18px] py-[7px] max-sm:px-3.5">
        <button
          type="button"
          :aria-expanded="open"
          class="flex w-full cursor-pointer flex-wrap items-center gap-x-3 gap-y-0.5 border-0 bg-transparent p-0 text-left"
          @click="emit('press')"
        >
          <span class="inline-flex items-center gap-2 whitespace-nowrap font-semibold">
            <svg aria-hidden="true" width="10" height="10" viewBox="0 0 10 10" class="flex-none fill-ink">
              <path :d="open ? 'M1 3h8L5 8.5Z' : 'M3 1v8l5.5-4Z'" />
            </svg>
            {{ said.title }}
          </span>
          <SmallWarning
            v-if="said.said !== null"
            :failed="said.said.tone === 'failed'"
            lines
            class="flex min-w-0 text-[13px]"
          >
            <span :class="wrapClass"><LineParts :parts="said.said.parts" code="font-mono" /></span>
          </SmallWarning>
          <span class="ml-auto inline-flex items-center gap-3 whitespace-nowrap">
            <span class="text-muted">{{ said.steps }}</span>
            <span v-if="said.cost !== ''" class="font-mono text-[13px]">{{ said.cost }}</span>
          </span>
        </button>
      </td>
    </tr>
  </tbody>
</template>
