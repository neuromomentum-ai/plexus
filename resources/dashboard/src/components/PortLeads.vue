<script setup lang="ts">
/** Where one port of a node leads: the node it is let go to, as a button, or that it leads nowhere. */
import { LEADS_NOWHERE } from '../graph/panelWords'

defineProps<{ port: string; to: string | null }>()
const emit = defineEmits<{ select: [to: string] }>()
</script>

<template>
  <li>
    <span class="break-all font-mono">{{ port }}</span>
    <template v-if="to !== null">
      leads to
      <button
        type="button"
        class="cursor-pointer break-all rounded border-0 bg-transparent p-0 font-mono text-ink underline underline-offset-2 hover:text-accent"
        @click="emit('select', to)"
      >
        {{ to }}
      </button>
    </template>
    <template v-else>{{ ` ${LEADS_NOWHERE}` }}</template>
  </li>
</template>
