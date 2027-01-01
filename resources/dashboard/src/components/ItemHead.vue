<script setup lang="ts">
import { computed } from 'vue'
import { headWords, type ItemGroup } from '../runs/items'
import { wrapClass } from '../style'
import type { RunDetail } from '../types'
import FoldHead from './FoldHead.vue'
import LineParts from './LineParts.vue'
import SmallWarning from './SmallWarning.vue'

/** The head of an item's group in the table of a run's route, a fold head over the rows under it. */
const props = defineProps<{ run: RunDetail; group: ItemGroup; open: boolean }>()
const emit = defineEmits<{ press: [] }>()

const said = computed(() => headWords(props.group, props.run))
</script>

<template>
  <tbody class="border-t border-line">
    <tr class="bg-ground">
      <td colspan="6" class="px-[18px] py-[7px] max-sm:px-3.5">
        <FoldHead :open="open" @press="emit('press')">
          {{ said.title }}
          <template #line>
            <SmallWarning
              v-if="said.said !== null"
              :failed="said.said.tone === 'failed'"
              lines
              class="flex min-w-0 text-[13px]"
            >
              <span :class="wrapClass"><LineParts :parts="said.said.parts" code="font-mono" /></span>
            </SmallWarning>
          </template>
          <template #aside>
            <span class="text-muted">{{ said.steps }}</span>
            <span v-if="said.cost !== ''" class="font-mono text-[13px]">{{ said.cost }}</span>
          </template>
        </FoldHead>
      </td>
    </tr>
  </tbody>
</template>
