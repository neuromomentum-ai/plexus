<script setup lang="ts">
import { ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { versionOption } from '../canvas'
import { canvasPlace } from '../navigation'
import type { VersionSummary } from '../types'
import StateBadge from './StateBadge.vue'

/** `number`: the version the address names. `shown`: that version in the flow's list, null where the list has none. */
const props = defineProps<{ slug: string; number: string; versions: VersionSummary[]; shown: VersionSummary | null }>()
const router = useRouter()
const pickerId = useId()

// The picker opens a version only when the reader presses "Open": a change of the select alone, which an arrow key
// makes in some browsers, must not take the page and focus away from it.
const picked = ref('')
watch(
  () => props.shown?.number ?? null,
  (number) => {
    picked.value = number === null ? '' : String(number)
  },
  { immediate: true },
)

async function open(): Promise<void> {
  if (picked.value !== '' && picked.value !== props.number) {
    const failure = await router.push(canvasPlace(props.slug, picked.value))

    // The reader stayed (the question on leaving was answered "no"): the picker shows the version it is on again.
    if (failure) {
      picked.value = props.shown === null ? '' : String(props.shown.number)
    }
  }
}
</script>

<template>
  <form class="flex max-w-full items-center gap-2.5" @submit.prevent="open">
    <label :for="pickerId" class="sr-only">Version</label>
    <select
      :id="pickerId"
      v-model="picked"
      class="h-8 min-w-0 cursor-pointer rounded-lg border border-line-strong bg-surface px-2 text-ink"
    >
      <option v-if="shown === null" value="" disabled>Choose a version</option>
      <option v-for="option in versions" :key="option.id" :value="String(option.number)">{{ versionOption(option) }}</option>
    </select>
    <button type="submit" class="primary-action h-8 px-3">Open</button>
    <StateBadge v-if="shown" :state="shown.state" />
  </form>
</template>
