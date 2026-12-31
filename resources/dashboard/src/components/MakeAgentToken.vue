<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { AGENTS, type AgentsRead, makeAgentToken } from '../offers'
import type { MadeOutcome } from '../tokens'
import PairSwitch from './fields/PairSwitch.vue'
import TickList from './fields/TickList.vue'
import { nextTicked } from './fields/ticked'
import FieldFaults from './FieldFaults.vue'
import TokenDialog from './TokenDialog.vue'

/**
 * The window that makes an outside agent's token, for every flow offered or for those ticked, and shows it once. The
 * box it stands in reads the page again when it closes.
 */
const props = defineProps<{ offered: AgentsRead['offered']; reread: () => Promise<boolean> }>()
defineEmits<{ gone: [] }>()

type Side = 'every' | 'chosen'
const SIDES = [
  { value: 'every', words: AGENTS.every },
  { value: 'chosen', words: AGENTS.chosen },
] as const

const id = useId()
const dialog = ref<InstanceType<typeof TokenDialog> | null>(null)
const list = ref<InstanceType<typeof TickList> | null>(null)
const none = ref<HTMLElement | null>(null)
const side = ref<Side>('every')
const ticked = ref<string[]>([])
const rows = computed(() => props.offered.map(({ name, flow }) => ({ value: flow.slug, name, note: flow.name })))

async function open(): Promise<void> {
  side.value = 'every'
  ticked.value = []
  await dialog.value?.open()
}

function turnTo(to: Side): void {
  side.value = to
  dialog.value?.flowsChanged()
}

function turn(slug: string, on: boolean): void {
  ticked.value = nextTicked(ticked.value, slug, on)
  dialog.value?.flowsChanged()
}

/** A flow ticked that a read has taken off the list is not sent: its box is no longer there to untick. */
async function send(name: string): Promise<MadeOutcome> {
  const chosen = rows.value.map(({ value }) => value).filter((slug) => ticked.value.includes(slug))
  const outcome = await makeAgentToken(name, side.value === 'every' ? null : chosen)

  // Read before the refusal is said, so that the flows it is said under are those offered now.
  if (outcome.token === null) {
    await props.reread()
  }

  return outcome
}

defineExpose({ open, isOpen: computed(() => dialog.value?.isOpen === true) })
</script>

<template>
  <TokenDialog ref="dialog" roomy :heading="AGENTS.makeHeading" :help="AGENTS.nameHelp" :text="AGENTS.shown" :send="send" :focus-flows="() => (list ?? none)?.focus()" @gone="$emit('gone')">
    <template #default="{ lines, errorId }">
      <div class="flex min-w-0 flex-col gap-2">
        <p class="m-0 font-semibold">{{ AGENTS.mayCall }}</p>
        <PairSwitch :id="id" :name="AGENTS.mayCall" :sides="SIDES" :side="side" @turn="turnTo" />
        <template v-if="side === 'chosen'">
          <p v-if="rows.length === 0" ref="none" tabindex="-1" :aria-describedby="lines.length > 0 ? errorId : undefined" class="m-0 text-muted">{{ AGENTS.noneOffered }}</p>
          <TickList v-else ref="list" heard :legend="AGENTS.chosen" :rows="rows" :ticked="ticked" :error-id="lines.length > 0 ? errorId : null" @turn="turn" />
          <FieldFaults :id="errorId" :lines="lines" />
        </template>
      </div>
    </template>
  </TokenDialog>
</template>
