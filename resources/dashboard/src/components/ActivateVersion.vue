<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { failureOf, post } from '../api'
import { activateQuestion, documentsParagraph, misfitParts, overruleLines, refusalLines, timesMisfitLines, triggerOnParagraph } from '../versions/activate'
import type { ActivatedVersion, DocumentsAgainst, PassedBy } from '../types'
import { DIALOG_CLASS, DIALOG_WIDTH, useModal } from './modal'

/**
 * The dialog that activates a version. `open()` takes the version, the flow's name and the number of the version that
 * answers now. While the request is in flight Cancel and Escape do nothing. A refusal is said inside, with the
 * server's notes; the page reads again on either answer.
 */
const emit = defineEmits<{ activated: [answer: ActivatedVersion]; refused: [] }>()

const ids = useId()
const modal = useModal()
// The contents exist only while the dialog is open, so each opening starts without sentences.
const { dialog, shown, busy, dismiss } = modal
const cancelButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const lines = ref<string[]>([])
const target = ref({ id: 0, number: 0, flow: '', active: null as number | null })
// What the pass of the version stands on, when a person set aside a judge's flag on it: read with the version, from the
// pass its mark rests on, so it is said even when the flow's cases were replaced since.
const overrules = ref<ReturnType<typeof overruleLines>>(null)
// What the version would answer with when its documents are behind their source or the library: activating is refused nothing for it.
const documents = ref<string | null>(null)
// Said when activating turns the version's trigger on at once.
const triggerOn = ref<string | null>(null)
// Said of each of the flow's times whose input the version does not take: activating is refused nothing for it.
const timesMisfit = ref<string[]>([])

async function open(
  version: { id: number; number: number; passed_by: PassedBy | null; documents?: DocumentsAgainst; trigger_on?: boolean; trigger_queue?: string | null; times_misfit?: string[] },
  flow: string,
  active: number | null,
): Promise<void> {
  target.value = { id: version.id, number: version.number, flow, active }
  overrules.value = overruleLines(version.passed_by)
  documents.value = documentsParagraph(version)
  triggerOn.value = triggerOnParagraph(version)
  timesMisfit.value = timesMisfitLines(version)
  lines.value = []
  await modal.show(() => cancelButton.value)
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  lines.value = []

  try {
    const answer = await post<ActivatedVersion>(`versions/${target.value.id}/activate`, {})

    busy.value = false
    // The page moves focus to its heading once it has read again; the dialog gives none back.
    modal.leave()
    emit('activated', answer)
  } catch (error) {
    busy.value = false
    const fault = failureOf(error)
    lines.value = refusalLines(fault.status, fault.body)
    emit('refused')
    await nextTick()
    alertBox.value?.focus()
  }
}

const describedBy = computed(() => {
  const named = [
    ...(documents.value !== null ? [`${ids}-documents`] : []),
    ...(triggerOn.value !== null ? [`${ids}-trigger`] : []),
    ...timesMisfit.value.map((_, at) => `${ids}-misfit-${at}`),
  ]

  return shown.value && named.length > 0 ? named.join(' ') : undefined
})

defineExpose({ open })
</script>

<template>
  <dialog
    ref="dialog"
    class="activate-version"
    :class="[DIALOG_CLASS, DIALOG_WIDTH]"
    :aria-labelledby="`${ids}-heading`"
    :aria-describedby="describedBy"
    @cancel="modal.cancel"
    @close="modal.closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7">Activate version {{ target.number }}?</h2>
      <p class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ activateQuestion(target.flow, target.number, target.active) }}</p>
      <p v-if="documents !== null" :id="`${ids}-documents`" class="m-0 min-w-0 text-warn-ink [overflow-wrap:anywhere]">{{ documents }}</p>
      <p v-if="triggerOn !== null" :id="`${ids}-trigger`" class="m-0 min-w-0 text-warn-ink [overflow-wrap:anywhere]">{{ triggerOn }}</p>
      <!-- A line more, marked by the red bar, the time and each field in code type. -->
      <p v-for="(line, at) in timesMisfit" :id="`${ids}-misfit-${at}`" :key="at" class="m-0 min-w-0 border-l-2 border-solid border-fail pl-3 text-ink [overflow-wrap:anywhere]">
        <template v-for="(part, place) in misfitParts(line, target.number)" :key="place"><code v-if="part.code" class="font-mono text-[13px]">{{ part.text }}</code><template v-else>{{ part.text }}</template></template>
      </p>

      <div v-if="overrules !== null" class="flex min-w-0 flex-col gap-1">
        <p class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ overrules.heading }}</p>
        <!-- A long list scrolls on its own, about ten lines high, and is reached by keyboard. A play's line, then its note
             under it, a step quieter: text as written, its line breaks kept, never quoted. -->
        <ul
          tabindex="0"
          :aria-label="`Plays overruled (${overrules.plays.length.toLocaleString('en-US')})`"
          class="m-0 max-h-[12.5rem] min-w-0 list-disc overflow-y-auto pl-5 text-[13px]"
        >
          <li v-for="(play, index) in overrules.plays" :key="index" class="min-w-0 [overflow-wrap:anywhere]">
            <span class="block min-w-0 text-ink">{{ play.line }}</span>
            <span v-if="play.note !== null" class="block min-w-0 whitespace-pre-wrap text-muted">{{ play.note }}</span>
          </li>
        </ul>
        <p v-if="overrules.more !== null" class="m-0 min-w-0 text-[13px] text-muted">{{ overrules.more }}</p>
        <!-- Said of all of them, after the list, in ink: what activating this pass stands on. -->
        <p class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ overrules.stands }}</p>
      </div>

      <div v-if="lines.length > 0" ref="alertBox" role="alert" tabindex="-1" class="flex min-w-0 flex-col gap-1 text-[13px] text-fail-ink">
        <p v-for="(line, index) in lines" :key="index" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ line }}</p>
      </div>

      <div class="flex flex-wrap justify-end gap-2">
        <button
          ref="cancelButton"
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="dismiss"
        >
          Cancel
        </button>
        <button
          type="submit"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-3 font-semibold text-surface"
        >
          {{ busy ? 'Activating…' : `Activate version ${target.number}` }}
        </button>
      </div>
    </form>
  </dialog>
</template>
