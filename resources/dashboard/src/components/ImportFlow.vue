<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { postRaw, UnreadAnswer } from '../api'
import { importedWords, importRefusal, isImportedFlow } from '../flows/importFlow'
import type { ImportedFlow } from '../types'
import { controlClass, errorClass, labelClass, noteClass } from './fields/style'

/**
 * The dialog that imports a flow file, used by the list of flows and the list of versions. The file goes to the server
 * as it is: the page does not read it, so a number written `1.0` stays so. Choosing a file sends nothing; "Import the
 * file" does. While the request is in flight Cancel and Escape do nothing, so an import is never lost to a dismissed
 * dialog. A refusal is said inside with its problems and the field is kept for another file; a success replaces the form
 * by what was done, and the page reads its list again (`imported`). An answer of success that could not be read says the
 * flow may have been imported, keeps the form as it was, and has the page read its list again too (`unread`); so does an
 * answer that is JSON but no flow's report.
 */
const emit = defineEmits<{ imported: [answer: ImportedFlow]; unread: [] }>()

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const openLink = ref<{ $el: HTMLElement } | null>(null)
// The contents exist only while the dialog is open, so each opening starts with an empty form.
const shown = ref(false)
const busy = ref(false)
const missing = ref(false)
const refusal = ref<{ message: string; problems: string[] } | null>(null)
const done = ref<ImportedFlow | null>(null)
let opener: Element | null = null

const words = computed(() => (done.value === null ? [] : importedWords(done.value)))
const described = computed(() => [`${ids}-help`, missing.value ? `${ids}-missing` : ''].filter((part) => part !== '').join(' '))

async function open(): Promise<void> {
  opener = document.activeElement
  busy.value = false
  missing.value = false
  refusal.value = null
  done.value = null
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  fileInput.value?.focus()
}

function chosen(): void {
  missing.value = false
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

/** Following "Open version": the page moves on, and focus goes where it puts it. */
function followed(): void {
  opener = null
  dialog.value?.close()
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  // Read from the field now, not kept from its change: a file mended on disk and chosen again from the same path fires
  // no change, and the one kept from before is what the browser then refuses to send.
  const file = fileInput.value?.files?.item(0) ?? null

  if (file === null) {
    missing.value = true
    refusal.value = null
    await nextTick()
    fileInput.value?.focus()

    return
  }

  busy.value = true
  refusal.value = null

  try {
    const answer = await postRaw<ImportedFlow>('flows/import', file)

    // JSON that is no flow's report (a proxy's `{}`) is read as an answer that could not be read: the flow may be stored.
    if (!isImportedFlow(answer)) {
      throw new UnreadAnswer(200)
    }

    busy.value = false
    done.value = answer
    emit('imported', answer)
    await nextTick()
    openLink.value?.$el.focus()
  } catch (error) {
    busy.value = false
    refusal.value = importRefusal(error)

    if (error instanceof UnreadAnswer) {
      emit('unread')
    }

    await nextTick()
    alertBox.value?.focus()
  }
}

defineExpose({ open })
</script>

<template>
  <dialog
    ref="dialog"
    class="import-flow m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),480px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
    :aria-labelledby="`${ids}-heading`"
    @cancel="cancel"
    @close="closed"
  >
    <div v-if="shown" class="flex min-w-0 flex-col gap-4 p-5">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7">Import a flow file</h2>

      <!-- There from the opening and filled once a file was imported, so that a screen reader hears the words. -->
      <div role="status" :class="words.length === 0 ? 'sr-only' : 'flex min-w-0 flex-col gap-1'">
        <p v-for="(line, index) in words" :key="index" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ line }}</p>
      </div>

      <div v-if="done !== null" class="flex flex-wrap justify-end gap-2">
        <button
          type="button"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="dismiss"
        >
          Close
        </button>
        <RouterLink
          ref="openLink"
          :to="{ name: 'canvas', params: { slug: done.flow.slug, number: String(done.version.number) } }"
          class="primary-action h-8 px-3"
          @click="followed"
        >
          Open version {{ done.version.number }}
        </RouterLink>
      </div>

      <form v-else class="flex min-w-0 flex-col gap-4" novalidate @submit.prevent="submit">
        <div class="flex min-w-0 flex-col gap-1">
          <label :for="`${ids}-file`" :class="labelClass">Flow file</label>
          <input
            :id="`${ids}-file`"
            ref="fileInput"
            type="file"
            accept=".json,application/json"
            :aria-describedby="described"
            :aria-invalid="missing ? 'true' : undefined"
            :class="[controlClass, 'h-auto py-1', missing ? 'border-fail' : 'border-line-strong']"
            @change="chosen"
          />
          <p :id="`${ids}-help`" :class="[noteClass, 'text-muted']">
            A file exported from a version, or written by hand. It comes in as a draft: a version the flow already holds is not made again, and a file's evaluation is not taken here.
          </p>
          <p v-if="missing" :id="`${ids}-missing`" :class="errorClass">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">Choose a flow file.</span>
          </p>
        </div>

        <div v-if="refusal !== null" ref="alertBox" role="alert" tabindex="-1" class="flex min-w-0 flex-col gap-1 text-[13px] text-fail-ink">
          <p class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ refusal.message }}</p>
          <!-- A long list scrolls on its own, about ten lines high, and is reached by keyboard. -->
          <ul
            v-if="refusal.problems.length > 0"
            tabindex="0"
            :aria-label="`Problems in the file (${refusal.problems.length})`"
            class="m-0 max-h-[12.5rem] min-w-0 list-disc overflow-y-auto pl-5"
          >
            <li v-for="(problem, index) in refusal.problems" :key="index" class="min-w-0 [overflow-wrap:anywhere]">{{ problem }}</li>
          </ul>
        </div>

        <div class="flex flex-wrap justify-end gap-2">
          <button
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
            {{ busy ? 'Importing…' : 'Import the file' }}
          </button>
        </div>
      </form>
    </div>
  </dialog>
</template>
