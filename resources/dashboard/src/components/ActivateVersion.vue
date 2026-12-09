<script setup lang="ts">
import { nextTick, ref, useId } from 'vue'
import { ApiError, post } from '../api'
import { activateQuestion, documentsParagraph, overruleLines, refusalLines } from '../versions/activate'
import type { ActivatedVersion, DocumentsAgainst, PassedBy } from '../types'

/**
 * The dialog that activates a version, used by the canvas and by the list of versions. `open()` takes the version (its
 * id, number, the pass its mark rests on, whose overrules are named under the question, and its documents, said
 * under the question when their source gives others now), the flow's name and
 * the number of the version that answers now (null when none does). While the request
 * is in flight Cancel and Escape do nothing, so an activation is never lost to a dismissed dialog. A refusal is said
 * inside, with the server's notes, and the dialog stays; the page reads again on either answer.
 */
const emit = defineEmits<{ activated: [answer: ActivatedVersion]; refused: [] }>()

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
const cancelButton = ref<HTMLButtonElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
// The contents exist only while the dialog is open, so each opening starts without sentences.
const shown = ref(false)
const busy = ref(false)
const lines = ref<string[]>([])
const target = ref({ id: 0, number: 0, flow: '', active: null as number | null })
// What the pass of the version stands on, when a person set aside a judge's flag on it: read with the version, from the
// pass its mark rests on, so it is said even when the flow's cases were replaced since.
const overrules = ref<ReturnType<typeof overruleLines>>(null)
// What the version would answer with when its documents are behind their source or the library: activating is refused nothing for it.
const documents = ref<string | null>(null)
let opener: Element | null = null

async function open(
  version: { id: number; number: number; passed_by: PassedBy | null; documents?: DocumentsAgainst },
  flow: string,
  active: number | null,
): Promise<void> {
  opener = document.activeElement
  target.value = { id: version.id, number: version.number, flow, active }
  overrules.value = overruleLines(version.passed_by)
  documents.value = documentsParagraph(version)
  busy.value = false
  lines.value = []
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  cancelButton.value?.focus()
}

function cancel(event: Event): void {
  // Escape while the request is in flight: the answer decides what happens next.
  if (busy.value) {
    event.preventDefault()
  }
}

function closed(): void {
  // The event of a closing comes a moment after it: a dialog opened again meanwhile (Escape, then Enter at once) is
  // open now, and the closing before has nothing left to do.
  if (dialog.value?.open === true) {
    return
  }

  if (busy.value) {
    // A browser that lets a second Escape through: the dialog is held open until the answer comes.
    dialog.value?.showModal()

    return
  }

  shown.value = false

  if (opener instanceof HTMLElement && opener.isConnected) {
    opener.focus()
  }

  opener = null
}

function dismiss(): void {
  if (!busy.value) {
    dialog.value?.close()
  }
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
    opener = null
    dialog.value?.close()
    emit('activated', answer)
  } catch (error) {
    busy.value = false
    lines.value = error instanceof ApiError ? refusalLines(error.status, error.body) : refusalLines(0, null)
    emit('refused')
    await nextTick()
    alertBox.value?.focus()
  }
}

defineExpose({ open })
</script>

<template>
  <dialog
    ref="dialog"
    class="activate-version m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),480px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
    :aria-labelledby="`${ids}-heading`"
    :aria-describedby="shown && documents !== null ? `${ids}-documents` : undefined"
    @cancel="cancel"
    @close="closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7">Activate version {{ target.number }}?</h2>
      <p class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ activateQuestion(target.flow, target.number, target.active) }}</p>
      <p v-if="documents !== null" :id="`${ids}-documents`" class="m-0 min-w-0 text-warn-ink [overflow-wrap:anywhere]">{{ documents }}</p>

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
