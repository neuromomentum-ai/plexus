<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { put } from '../api'
import { borderOf, errorClass } from './fields/style'
import { brokenFields, nameRefusal, RENAME, renameBody, renameFailure, renameOutcome, WRITE } from '../knowledge/write'

/**
 * The dialog that renames a base of the library whose stored name breaks the rule, in the pattern DeleteKnowledge has.
 * `open()` takes the row (its id, its name and the stamp of its own the page read); the focus starts in "Name". The page
 * refuses only `new`, the address of the form of a new base, and a name holding half of a character, under the field, and
 * sends nothing then; the server holds every other rule and its sentence is said under the field. While the request is in
 * flight Cancel and Escape do nothing. A refusal is said inside and the dialog stays; one that the page can only mend by
 * reading again (a base changed meanwhile, a name that keeps the rule, a base that is gone) offers "Read it again" in
 * place of the button, which closes the dialog, giving the focus back, and says `reread`. A rename closes it and says
 * `renamed` with the old name and the new one, and the page moves the focus where it goes on.
 */
const emit = defineEmits<{ renamed: [old: string, now: string]; reread: [] }>()

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
const nameInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
// The contents exist only while the dialog is open, so each opening starts without a refusal.
const shown = ref(false)
const busy = ref(false)
const alert = ref<string | null>(null)
const reread = ref(false)
const problems = ref<string[]>([])
const name = ref('')
const row = ref<{ id: number; name: string; stamp: number | null }>({ id: 0, name: '', stamp: null })
let opener: Element | null = null

const described = computed(() => (problems.value.length > 0 ? `${ids}-help ${ids}-error` : `${ids}-help`))

async function open(what: { id: number; name: string; stamp: number | null }): Promise<void> {
  opener = document.activeElement
  row.value = what
  name.value = ''
  busy.value = false
  alert.value = null
  reread.value = false
  problems.value = []
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  nameInput.value?.focus()
}

function cancel(event: Event): void {
  // Escape while the request is in flight: the answer decides what happens next.
  if (busy.value) {
    event.preventDefault()
  }
}

function closed(): void {
  // The event of a closing comes a moment after it: a dialog opened again meanwhile is open now, and has nothing to do.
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

/** After a refusal that only reading mends: the dialog closes, giving the focus back, and the page reads the library again. */
function readAgain(): void {
  if (!busy.value) {
    emit('reread')
    dialog.value?.close()
  }
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  alert.value = null
  problems.value = []

  const refused = nameRefusal(name.value) === null ? brokenFields({ name: name.value }).name : [RENAME.newName]

  if (refused.length > 0) {
    problems.value = refused
    await nextTick()
    nameInput.value?.focus()

    return
  }

  busy.value = true
  reread.value = false
  let outcome: ReturnType<typeof renameOutcome>

  try {
    outcome = renameOutcome(200, await put<unknown>(`knowledge-rows/${row.value.id}/name`, renameBody(name.value, row.value.stamp)))
  } catch (error) {
    outcome = renameFailure(error)
  }

  busy.value = false

  if (outcome.renamed) {
    opener = null
    dialog.value?.close()
    emit('renamed', row.value.name, outcome.name ?? name.value)

    return
  }

  problems.value = outcome.problems
  alert.value = outcome.alert
  reread.value = outcome.reread
  await nextTick()

  if (outcome.problems.length > 0) {
    nameInput.value?.focus()
  } else {
    alertBox.value?.focus()
  }
}

defineExpose({ open })
</script>

<template>
  <dialog
    ref="dialog"
    class="rename-knowledge m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),480px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
    :aria-labelledby="`${ids}-heading`"
    :aria-describedby="`${ids}-lead`"
    @cancel="cancel"
    @close="closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-4 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ RENAME.heading(row.name) }}</h2>
      <p :id="`${ids}-lead`" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ RENAME.lead }}</p>

      <div class="flex min-w-0 flex-col gap-1.5">
        <label :for="`${ids}-name`" class="font-semibold">{{ RENAME.nameLabel }}</label>
        <input
          :id="`${ids}-name`"
          ref="nameInput"
          v-model="name"
          type="text"
          aria-required="true"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :aria-describedby="described"
          :aria-invalid="problems.length > 0 ? 'true' : undefined"
          :class="['box-border h-10 w-full min-w-0 rounded-lg border border-solid bg-surface px-3 font-mono text-[13px] text-ink', borderOf(problems.length > 0)]"
          @input="problems = []"
        />
        <p :id="`${ids}-help`" class="m-0 min-w-0 text-muted [overflow-wrap:anywhere]">{{ RENAME.nameHelp }}</p>
        <div v-if="problems.length > 0" :id="`${ids}-error`" class="flex flex-col gap-1">
          <p v-for="(line, at) in problems" :key="at" :class="errorClass">
            <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
          </p>
        </div>
      </div>

      <div v-if="alert !== null" ref="alertBox" role="alert" tabindex="-1" class="min-w-0 text-[13px] text-fail-ink [overflow-wrap:anywhere]">{{ alert }}</div>

      <div class="flex flex-wrap justify-end gap-2">
        <button
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
          @click="dismiss"
        >
          {{ WRITE.cancel }}
        </button>
        <button v-if="reread" type="button" class="primary-action h-8 px-3 font-semibold" @click="readAgain">{{ WRITE.readAgain }}</button>
        <button v-else type="submit" :aria-disabled="busy ? 'true' : undefined" class="primary-action h-8 px-3 font-semibold">
          {{ busy ? RENAME.busy : RENAME.button }}
        </button>
      </div>
    </form>
  </dialog>
</template>
