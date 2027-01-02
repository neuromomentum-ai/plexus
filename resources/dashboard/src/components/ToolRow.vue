<script setup lang="ts">
import { withDay } from '../settings/page'
import { broughtByWords, toolDescription } from '../skills/words'
import { hereChipClass, monoNameClass, settingsButtonClass, wrapClass } from '../style'
import type { ToolShown } from '../tools/types'
import { limitsLine, NO_LIMIT, takesWords, TOOLS } from '../tools/words'
import { computed } from 'vue'

/** A tool on the page Tools: what it does and takes, its limits and the skills that bring it. */
const props = defineProps<{ tool: ToolShown; editable: boolean }>()
const emit = defineEmits<{ edit: [] }>()

const description = computed(() => toolDescription(props.tool.description))
const limits = computed(() => limitsLine(props.tool.limits))
const brought = computed(() => broughtByWords(props.tool.brought_by))
</script>

<template>
  <li class="flex min-w-0 items-start gap-4 border-t border-line py-3.5">
    <div class="flex min-w-0 flex-1 flex-col gap-1">
      <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
        <h3 class="m-0" :class="[monoNameClass, wrapClass]">{{ tool.name }}</h3>
        <span v-if="tool.limits !== null" :class="hereChipClass">{{ withDay('Set here', tool.limits.set_at) }}</span>
      </div>
      <p class="m-0 max-w-[80ch] whitespace-pre-wrap [overflow-wrap:anywhere]" :class="description.missing ? 'text-muted' : ''">{{ description.text }}</p>
      <p class="m-0 text-muted [overflow-wrap:anywhere]">{{ takesWords(tool.arguments) }}</p>
      <p class="m-0 [overflow-wrap:anywhere]">{{ limits ?? NO_LIMIT }}</p>
      <p v-if="brought !== null" class="m-0 text-muted [overflow-wrap:anywhere]">{{ brought }}</p>
    </div>
    <button v-if="editable" type="button" :aria-label="TOOLS.editNamed(tool.name)" :class="[settingsButtonClass, 'flex-none']" @click="emit('edit')">{{ TOOLS.edit }}</button>
  </li>
</template>
