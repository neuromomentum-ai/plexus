<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import PageState from '../components/PageState.vue'
import SaidLine from '../components/SaidLine.vue'
import SettingsHead from '../components/SettingsHead.vue'
import ToolLimits from '../components/ToolLimits.vue'
import ToolRow from '../components/ToolRow.vue'
import { focusDrawn, focusHeading } from '../navigation'
import { useResource } from '../resource'
import { cardListClass, frameColumnClass, headingClass, refusalClass, sectionCardClass, settingsButtonClass, unmigratedClass } from '../style'
import type { ToolShown, ToolsAnswer } from '../tools/types'
import { LIMITS, TOOLS } from '../tools/words'

/** Every tool the application registered, with what stands over its calls, at `/tools`. */
const ids = useId()
const { data, state, reload } = useResource<ToolsAnswer>(() => 'tools')
const editable = computed(() => data.value !== null && data.value.can.configure && data.value.migrated)

const dialog = ref<InstanceType<typeof ToolLimits> | null>(null)
const said = ref('')
const refusal = ref<string | null>(null)
const alertBox = ref<HTMLElement | null>(null)

function edit(tool: ToolShown): void {
  said.value = ''
  void dialog.value?.open(tool)
}

/** The row shows what the save answered; the dialog has given the focus back to its button. */
function saved(tool: ToolShown): void {
  refusal.value = null
  data.value = { ...data.value!, tools: data.value!.tools.map((one) => (one.name === tool.name ? tool : one)) }
  said.value = LIMITS.saved(tool.name)
}

async function stale(sentence: string): Promise<void> {
  refusal.value = sentence
  await focusDrawn(alertBox)
}

async function readAgain(): Promise<void> {
  const before = data.value
  await reload(true)

  if (data.value === before) {
    refusal.value = LIMITS.rereadFailed

    return
  }

  refusal.value = null
  await focusHeading()
}
</script>

<template>
  <div :class="[frameColumnClass, 'max-sm:gap-4']">
    <SettingsHead :heading="TOOLS.heading" :changes="TOOLS.changes">
      <p class="m-0 max-w-[80ch] text-muted">{{ TOOLS.lead }}</p>
    </SettingsHead>

    <PageState :state="state">
      <template v-if="data">
        <p v-if="!data.migrated" :class="unmigratedClass">{{ TOOLS.unmigrated }}</p>
        <p v-else-if="!data.can.configure" class="m-0 text-muted">{{ TOOLS.readOnly }}</p>

        <section :aria-labelledby="`${ids}-own`" :class="[sectionCardClass, 'bg-surface']">
          <div class="flex flex-col gap-1">
            <h2 :id="`${ids}-own`" :class="headingClass">{{ TOOLS.own }}</h2>
            <p class="m-0 max-w-[80ch] text-muted">{{ TOOLS.ownLead }}</p>
          </div>
          <SaidLine :said="said" />
          <div v-if="refusal !== null" ref="alertBox" role="alert" tabindex="-1" :class="refusalClass">
            <p class="m-0">{{ refusal }}</p>
            <button type="button" :class="settingsButtonClass" @click="readAgain">{{ TOOLS.readAgain }}</button>
          </div>
          <p v-if="data.tools.length === 0" class="m-0 text-muted">{{ TOOLS.none }}</p>
          <ul v-else role="list" :class="[cardListClass, 'gap-y-0']">
            <ToolRow v-for="tool in data.tools" :key="tool.name" :tool="tool" :editable="editable" @edit="edit(tool)" />
          </ul>
        </section>
        <ToolLimits v-if="editable" ref="dialog" @saved="saved" @stale="stale" />
      </template>
    </PageState>
  </div>
</template>
