<script setup lang="ts">
import { ariaDescribedBy } from './fields/ids'
import { accentButtonClass, wrapClass } from '../style'
import { canvasPlace, focusDrawn } from '../navigation'
import { computed, nextTick, ref, useId } from 'vue'
import { postRaw, UnreadAnswer } from '../api'
import { importedWords, importRefusal, isImportedFlow, mayBeImported } from '../flows/importFlow'
import type { ImportedFlow } from '../types'
import { controlClass, labelClass, noteClass } from './fields/style'
import { useModal } from './modal'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import ErrorLine from './ErrorLine.vue'

/**
 * The dialog that imports a flow file. The file goes to the server as it is, so a number written `1.0` stays so. While
 * the request is in flight Cancel and Escape do nothing. A success replaces the form (`imported`). A refusal is said
 * inside and the form stays; so is an answer that leaves the import open (`unread`). It and a success have the page read its list.
 */
const emit = defineEmits<{ imported: [answer: ImportedFlow]; unread: [] }>()

const ids = useId()
const modal = useModal()
// The contents exist only while the dialog is open, so each opening starts with an empty form.
const { busy, dismiss } = modal
const fileInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const openLink = ref<{ $el: HTMLElement } | null>(null)
const missing = ref(false)
const refusal = ref<{ message: string; problems: string[] } | null>(null)
const done = ref<ImportedFlow | null>(null)

const words = computed(() => (done.value === null ? [] : importedWords(done.value)))
const described = computed(() => ariaDescribedBy(`${ids}-help`, missing.value ? `${ids}-missing` : '') ?? '')

async function open(): Promise<void> {
  missing.value = false
  refusal.value = null
  done.value = null
  await modal.show(() => fileInput.value)
}

function chosen(): void {
  missing.value = false
}

/** Following "Open version": the page moves on, and focus goes where it puts it. */
function followed(): void {
  modal.leave()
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
    await focusDrawn(fileInput)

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

    if (mayBeImported(error)) {
      emit('unread')
    }

    await focusDrawn(alertBox)
  }
}

defineExpose({ open })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="import-flow"
    :labelled-by="`${ids}-heading`"
  >
    <div class="flex min-w-0 flex-col gap-4 p-5">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7">Import a flow file</h2>

      <!-- There from the opening and filled once a file was imported, so that a screen reader hears the words. -->
      <div role="status" :class="words.length === 0 ? 'sr-only' : 'flex min-w-0 flex-col gap-1'">
        <p v-for="(line, index) in words" :key="index" class="m-0" :class="wrapClass">{{ line }}</p>
      </div>

      <DialogFoot v-if="done !== null" cancel="Close" @cancel="dismiss">
        <RouterLink
          ref="openLink"
          :to="canvasPlace(done.flow.slug, done.version.number)"
          class="primary-action h-8 px-3"
          @click="followed"
        >
          Open version {{ done.version.number }}
        </RouterLink>
      </DialogFoot>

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
          <ErrorLine v-if="missing" :id="`${ids}-missing`">Choose a flow file.</ErrorLine>
        </div>

        <div v-if="refusal !== null" ref="alertBox" role="alert" tabindex="-1" class="flex min-w-0 flex-col gap-1 text-[13px] text-fail-ink">
          <p class="m-0" :class="wrapClass">{{ refusal.message }}</p>
          <!-- A long list scrolls on its own, about ten lines high, and is reached by keyboard. -->
          <ul
            v-if="refusal.problems.length > 0"
            tabindex="0"
            :aria-label="`Problems in the file (${refusal.problems.length})`"
            class="m-0 max-h-[12.5rem] min-w-0 list-disc overflow-y-auto pl-5"
          >
            <li v-for="(problem, index) in refusal.problems" :key="index" :class="wrapClass">{{ problem }}</li>
          </ul>
        </div>

        <DialogFoot cancel="Cancel" :disabled="busy" @cancel="dismiss">
          <button
            type="submit"
            :aria-disabled="busy ? 'true' : undefined"
            :class="accentButtonClass"
          >
            {{ busy ? 'Importing…' : 'Import the file' }}
          </button>
        </DialogFoot>
      </form>
    </div>
  </ModalDialog>
</template>
