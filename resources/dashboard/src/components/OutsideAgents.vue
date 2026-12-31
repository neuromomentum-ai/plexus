<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { AGENTS, agentTokensFoot, agentTokenWords, type AgentsRead, calledWords, TOOL } from '../offers'
import { boxRowClass, flowBoxClass, monoClass, wrapClass, wrapLineClass } from '../style'
import { useTokenDelete } from '../tokens'
import AskFirst from './AskFirst.vue'
import FlowBoxHead from './FlowBoxHead.vue'
import LineParts from './LineParts.vue'
import MakeAgentToken from './MakeAgentToken.vue'
import PublicAddress from './PublicAddress.vue'
import TokensPart from './TokensPart.vue'
import WarningLine from './WarningLine.vue'

/**
 * "Outside agents" on the page Triggers: the address the flows offered as tools are reached at, those flows, and the
 * tokens that may call them, which one whom `triggerPlexus` allows makes and deletes here.
 */
const props = defineProps<{
  /** Null while the outside agents' tables are not there. */
  agents: AgentsRead | null
  may: boolean
  /** Whether a write of the page is on its way: no token is deleted beside it. */
  busy: boolean
  /** Reads the page again; `agents` is that read once it is answered. */
  reread: () => Promise<boolean>
}>()
const emit = defineEmits<{ said: [sentence: string] }>()

const headingId = useId()
const box = ref<HTMLElement | null>(null)
const tokensPart = ref<{ makeButton: HTMLButtonElement | null } | null>(null)
const making = ref<InstanceType<typeof MakeAgentToken> | null>(null)
const question = ref<InstanceType<typeof AskFirst> | null>(null)
const writing = ref(false)
const holds = computed(() => props.busy || writing.value)
/** While it holds, the page reads nothing of its own. */
const isOpen = computed(() => making.value?.isOpen === true || question.value?.isOpen === true)
/** Whether the page is to be read again when the window or the question closes. */
let owed = false

watch(isOpen, (is) => {
  if (is) {
    owed = true
  } else if (owed) {
    void props.reread()
  }
})

const deleteToken = useTokenDelete({
  at: ({ id }) => `agent-tokens/${id}`,
  forbidden: AGENTS.notAllowed,
  busy: holds,
  writing,
  // Read for a delete that was made, just before the question closes.
  reread: () => {
    owed = false

    return props.reread()
  },
  say: (sentence) => emit('said', sentence),
  ask: (words, send) => void question.value?.open(words, send),
})

/** The button that opened the window or the question has left the page. */
async function focusAfter(): Promise<void> {
  await nextTick()
  ;(tokensPart.value?.makeButton ?? box.value)?.focus()
}

defineExpose({ isOpen })
</script>

<template>
  <section ref="box" tabindex="-1" data-agents :aria-labelledby="headingId" :class="[flowBoxClass, 'mt-5']">
    <FlowBoxHead :heading-id="headingId" :heading="AGENTS.heading" :line="AGENTS.lead" quiet />
    <p v-if="agents === null" class="m-0 max-w-[80ch]"><LineParts :parts="AGENTS.noTables" /></p>
    <template v-else>
      <PublicAddress :address="agents.address" :off="agents.off" :words="AGENTS.address" />

      <div class="mt-1 flex min-w-0 flex-col gap-1">
        <p class="m-0 font-semibold">{{ AGENTS.offered }}</p>
        <p v-if="agents.offered.length === 0" class="m-0 max-w-[80ch]">{{ AGENTS.noneOffered }}</p>
        <ul v-else role="list" class="m-0 flex list-none flex-col p-0">
          <li v-for="{ name, flow, calls, shown } in agents.offered" :key="flow.slug" :class="boxRowClass">
            <p :class="wrapLineClass">
              <span class="font-semibold" :class="[monoClass, wrapClass]">{{ name }}</span>{{ ' ' }}
              <RouterLink :to="`/flows/${flow.slug}/versions`" class="font-semibold text-ink underline" :class="wrapClass">{{ flow.name }}</RouterLink>{{ ' ' }}
              <span class="text-muted">{{ calledWords(calls) }}</span>
            </p>
            <WarningLine v-if="!shown" small :parts="[{ text: TOOL.notShown, strong: false }]" />
          </li>
        </ul>
      </div>

      <TokensPart
        ref="tokensPart"
        :tokens="agents.tokens"
        :may="may"
        :makes="may && agents.address !== null"
        :busy="holds"
        :line="agentTokenWords"
        :foot="agentTokensFoot(may)"
        @make="making?.open()"
        @remove="deleteToken"
      />
    </template>

    <!-- Kept whatever the page reads: a token shown in it must not go with a read. -->
    <MakeAgentToken ref="making" :offered="agents?.offered ?? []" :reread="reread" @gone="focusAfter" />
    <AskFirst ref="question" @done="focusAfter" @gone="focusAfter" />
  </section>
</template>
