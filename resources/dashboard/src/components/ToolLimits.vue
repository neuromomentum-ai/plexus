<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { put } from '../api'
import { isObject, withoutSaidAt } from '../plain'
import { outcomeOfCall, type Outcome } from '../settings/page'
import { limitFaults, limitsBody, limitsForm } from '../tools/limits'
import type { ToolShown } from '../tools/types'
import { LIMITS } from '../tools/words'
import DialogField from './DialogField.vue'
import { checkClass, fieldHelpClass } from './fields/style'
import { useModal } from './modal'
import SettingsDialog from './SettingsDialog.vue'

/**
 * The window of a tool's limits. What is no number, or a text left blank, is said at its field before anything is sent,
 * and the server's refusal in the same place. A save closes it; a stale one closes it too, and the page says it.
 */
const emit = defineEmits<{ saved: [tool: ToolShown]; stale: [sentence: string] }>()

const ids = useId()
const modal = useModal()
const { busy } = modal
const tool = ref<ToolShown | null>(null)
const form = ref(limitsForm(null))
const outcome = ref<Outcome | null>(null)
const shell = ref<InstanceType<typeof SettingsDialog> | null>(null)

const FIELDS = ['most_calls', 'call_usd', 'instead'] as const
type Field = (typeof FIELDS)[number]
const faultsOf = (field: Field): string[] => outcome.value?.fields[field] ?? []
const drawn = computed(() => FIELDS.filter((field) => field !== 'instead' || !form.value.evaluated))
/** What a refusal says of no field of the window; its own sentence where it names none at all. */
const unplaced = computed(() => {
  const said = outcome.value
  if (said === null || said.alert === null) {
    return []
  }
  const named = Object.entries(said.fields)

  return named.length === 0 ? [said.alert] : named.filter(([field]) => !(drawn.value as string[]).includes(field)).flatMap(([, lines]) => lines)
})

async function open(shown: ToolShown): Promise<void> {
  tool.value = shown
  form.value = limitsForm(shown.limits)
  outcome.value = null
  await modal.show(() => document.getElementById(`${ids}-most_calls`))
}

function typed(field: Field): void {
  const left = withoutSaidAt(outcome.value, field)
  // A refusal whose last field was typed in has nothing more to say.
  outcome.value = left !== outcome.value && Object.keys(left!.fields).length === 0 ? null : left
}

async function refusedWith(said: Outcome): Promise<void> {
  outcome.value = said
  await nextTick()
  const first = drawn.value.find((field) => faultsOf(field).length > 0)
  const place = first === undefined ? shell.value?.alertBox : document.getElementById(`${ids}-${first}`)
  place?.focus()
}

async function submit(): Promise<void> {
  if (busy.value || tool.value === null) {
    return
  }

  const faults = limitFaults(form.value)
  if (Object.keys(faults).length > 0) {
    await refusedWith({ saved: false, stale: false, alert: LIMITS.problems, fields: faults })

    return
  }

  busy.value = true
  const { name, stamp } = tool.value
  let answer: unknown = null
  const result = await outcomeOfCall(async () => (answer = await put(`tools/${encodeURIComponent(name)}`, { ...limitsBody(form.value), stamp })), LIMITS)
  busy.value = false

  if (result.saved) {
    modal.close()
    emit('saved', isObject(answer) && isObject(answer.tool) ? (answer.tool as unknown as ToolShown) : tool.value)
  } else if (result.stale) {
    modal.close()
    emit('stale', result.alert ?? LIMITS.stale)
  } else {
    await refusedWith(result)
  }
}

defineExpose({ open })
</script>

<template>
  <SettingsDialog :id="ids" ref="shell" :modal="modal" :heading="LIMITS.heading(tool?.name ?? '')" :lead="LIMITS.lead" :said="unplaced" :cancel="LIMITS.cancel" :save="LIMITS.save" @submit="submit">
    <DialogField :id="`${ids}-most_calls`" v-model="form.most_calls" whole :label="LIMITS.calls" :help="LIMITS.callsHelp" :faults="faultsOf('most_calls')" @update:model-value="typed('most_calls')" />
    <DialogField :id="`${ids}-call_usd`" v-model="form.call_usd" :label="LIMITS.usd" :help="LIMITS.usdHelp" :faults="faultsOf('call_usd')" @update:model-value="typed('call_usd')" />

    <div class="flex min-w-0 flex-col gap-1">
      <label class="flex min-h-7 cursor-pointer items-start gap-2">
        <input v-model="form.evaluated" type="checkbox" :aria-describedby="`${ids}-evaluated-help`" :class="[checkClass, 'mt-0.5']" />
        <span>{{ LIMITS.evaluated }}</span>
      </label>
      <p :id="`${ids}-evaluated-help`" :class="fieldHelpClass">{{ form.evaluated ? LIMITS.evaluatedOn : LIMITS.evaluatedOff }}</p>
    </div>

    <DialogField v-if="!form.evaluated" :id="`${ids}-instead`" v-model="form.instead" :rows="3" :label="LIMITS.instead" :help="LIMITS.insteadHelp" :faults="faultsOf('instead')" @update:model-value="typed('instead')" />
  </SettingsDialog>
</template>
