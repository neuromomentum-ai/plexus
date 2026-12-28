<script setup lang="ts">
import { focusDrawn } from '../navigation'
import { accentButtonClass, monoClass, wrapClass } from '../style'
import { computed, ref, useId } from 'vue'
import { failureOf, post, UnreadAnswer } from '../api'
import { activateQuestion, documentsParagraph, isActivation, misfitParts, overruleLines, refusalLines, timesMisfitLines, triggerOnParagraph } from '../versions/activate'
import { callersLines } from '../versions/calls'
import type { ActivatedVersion, Callers, DocumentsAgainst, PassedBy } from '../types'
import { useModal } from './modal'
import LineParts from './LineParts.vue'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import { useDialogFoot } from './dialogFoot'
import DialogForm from './DialogForm.vue'
import { ariaDescribedBy } from './fields/ids'
import { figure } from '../format'

/**
 * The dialog that activates a version. `open()` takes the version, the flow's name, the number of the version that
 * answers now and who calls the flow. While the request is in flight Cancel and Escape do nothing. A refusal is said
 * inside, with the server's notes; the page reads again on either answer.
 */
const emit = defineEmits<{ activated: [answer: ActivatedVersion]; refused: [] }>()

const ids = useId()
const modal = useModal()
// The contents exist only while the dialog is open, so each opening starts without sentences.
const { shown, busy, dismiss } = modal
const { foot, cancelButton } = useDialogFoot()
const alertBox = ref<HTMLElement | null>(null)
const lines = ref<string[]>([])
const target = ref({ id: 0, number: 0, flow: '', active: null as number | null })
/**
 * The lists of what the reader should know before pressing: the plays a person set aside on the pass the version's mark
 * rests on, said even when the flow's cases were replaced since, and the versions of other flows that call this one.
 */
const listed = ref<{ heading: string; label: string; rows: { line: string; note: string | null }[]; more: string | null; after: string }[]>([])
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
  callers: Callers | null = null,
): Promise<void> {
  const overrules = overruleLines(version.passed_by)
  const called = callersLines(callers, version.number, active)

  target.value = { id: version.id, number: version.number, flow, active }
  listed.value = [
    ...(overrules === null ? [] : [{ heading: overrules.heading, label: 'Plays overruled', rows: overrules.plays, more: overrules.more, after: overrules.stands }]),
    ...(called === null ? [] : [{ heading: called.heading, label: 'Versions that call this flow', rows: called.lines.map((line) => ({ line, note: null })), more: called.more, after: called.after }]),
  ]
  documents.value = documentsParagraph(version)
  triggerOn.value = triggerOnParagraph(version)
  timesMisfit.value = timesMisfitLines(version)
  lines.value = []
  await modal.show(cancelButton)
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  lines.value = []

  try {
    const answer = await post<ActivatedVersion>(`versions/${target.value.id}/activate`, {})

    // Asked before the dialog closes, so that it is said in it.
    if (!isActivation(answer)) {
      throw new UnreadAnswer(200)
    }

    busy.value = false
    // The page moves focus to its heading once it has read again; the dialog gives none back.
    modal.leave()
    emit('activated', answer)
  } catch (error) {
    busy.value = false
    const fault = failureOf(error)
    lines.value = refusalLines(fault.status, fault.body)
    emit('refused')
    await focusDrawn(alertBox)
  }
}

const describedBy = computed(() =>
  shown.value
    ? ariaDescribedBy(documents.value !== null ? `${ids}-documents` : null, triggerOn.value !== null ? `${ids}-trigger` : null, ...timesMisfit.value.map((_, at) => `${ids}-misfit-${at}`))
    : undefined,
)

defineExpose({ open })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="activate-version"
    :labelled-by="`${ids}-heading`"
    :described-by="describedBy"
  >
    <DialogForm :ids="ids" :heading="`Activate version ${target.number}?`" @submit="submit">
      <p class="m-0" :class="wrapClass">{{ activateQuestion(target.flow, target.number, target.active) }}</p>
      <p v-if="documents !== null" :id="`${ids}-documents`" class="m-0 text-warn-ink" :class="wrapClass">{{ documents }}</p>
      <p v-if="triggerOn !== null" :id="`${ids}-trigger`" class="m-0 text-warn-ink" :class="wrapClass">{{ triggerOn }}</p>
      <!-- A line more, marked by the red bar, the time and each field in code type. -->
      <p v-for="(line, at) in timesMisfit" :id="`${ids}-misfit-${at}`" :key="at" class="m-0 border-l-2 border-solid border-fail pl-3 text-ink" :class="wrapClass">
        <LineParts :parts="misfitParts(line, target.number)" :code="monoClass" />
      </p>

      <div v-for="list in listed" :key="list.label" class="flex min-w-0 flex-col gap-1">
        <p class="m-0" :class="wrapClass">{{ list.heading }}</p>
        <!-- A long list scrolls on its own, about ten lines high, and is reached by keyboard. A row's line, then the note
             of a play under it, a step quieter: text as written, its line breaks kept, never quoted. -->
        <ul
          tabindex="0"
          :aria-label="`${list.label} (${figure(list.rows.length)})`"
          class="m-0 max-h-[12.5rem] min-w-0 list-disc overflow-y-auto pl-5 text-[13px]"
        >
          <li v-for="(row, index) in list.rows" :key="index" :class="wrapClass">
            <span class="block min-w-0 text-ink">{{ row.line }}</span>
            <span v-if="row.note !== null" class="block min-w-0 whitespace-pre-wrap text-muted">{{ row.note }}</span>
          </li>
        </ul>
        <p v-if="list.more !== null" class="m-0 min-w-0 text-[13px] text-muted">{{ list.more }}</p>
        <!-- Said of all of them, after the list, in ink: what activating stands on, or what it means for them. -->
        <p class="m-0" :class="wrapClass">{{ list.after }}</p>
      </div>

      <div v-if="lines.length > 0" ref="alertBox" role="alert" tabindex="-1" class="flex min-w-0 flex-col gap-1 text-[13px] text-fail-ink">
        <p v-for="(line, index) in lines" :key="index" class="m-0" :class="wrapClass">{{ line }}</p>
      </div>

      <DialogFoot ref="foot" cancel="Cancel" :disabled="busy" @cancel="dismiss">
        <button
          type="submit"
          :aria-disabled="busy ? 'true' : undefined"
          :class="accentButtonClass"
        >
          {{ busy ? 'Activating…' : `Activate version ${target.number}` }}
        </button>
      </DialogFoot>
    </DialogForm>
  </ModalDialog>
</template>
