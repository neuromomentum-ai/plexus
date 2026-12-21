<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { DIALOG_CLASS, useModal } from '../modal'
import { ANSWER, listed, type Answer } from './answer'
import { borderOf, errorClass, noteClass } from './style'
import { parseJson } from './values'

/**
 * The dialog that reads a pasted JSON Schema into an answer's rows. The text is read, never run. One that is no JSON, or
 * that the rows cannot hold, is refused inside and the dialog stays open; one read is said in `read` and the dialog closes.
 */
const emit = defineEmits<{ read: [answer: Answer] }>()

const ids = useId()
const modal = useModal()
// The contents exist only while the dialog is open; open() empties the box and the refusal.
const { dialog, shown, dismiss } = modal
const area = ref<HTMLTextAreaElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const text = ref('')
const refusal = ref<string | null>(null)

const empty = computed(() => text.value.trim() === '')
const described = computed(() => (refusal.value === null ? `${ids}-help` : `${ids}-refusal`))

/** Both buttons of the dialog, drawn alike; off in the muted grey on the badge's ground. */
const buttonClass =
  'h-7 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 text-[13px] font-medium leading-[18px] text-ink aria-disabled:cursor-not-allowed aria-disabled:bg-badge aria-disabled:text-muted'

async function open(from?: Element | null): Promise<void> {
  text.value = ''
  refusal.value = null
  await modal.show(() => area.value, from)
}

async function read(): Promise<void> {
  if (empty.value) {
    return
  }

  const parsed = parseJson(text.value)
  const answer = parsed.ok ? listed(parsed.value) : null

  if (answer === null || 'reason' in answer) {
    refusal.value = answer === null ? ANSWER.notJson : ANSWER.cannotHold(answer.reason)
    await nextTick()
    alertBox.value?.focus()

    return
  }

  emit('read', answer)
  modal.close()
}

defineExpose({ open })
</script>

<template>
  <dialog
    ref="dialog"
    class="paste-schema"
    :class="[DIALOG_CLASS, 'w-[min(calc(100vw-2rem),520px)]']"
    :aria-labelledby="`${ids}-heading`"
    :aria-describedby="refusal === null ? `${ids}-help` : undefined"
    @cancel="modal.cancel"
    @close="modal.closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-3.5 px-[18px] py-4" novalidate @submit.prevent="read">
      <h2 :id="`${ids}-heading`" class="m-0 text-lg font-bold leading-[26px]">{{ ANSWER.paste }}</h2>
      <p v-if="refusal === null" :id="`${ids}-help`" :class="[noteClass, 'text-muted']">{{ ANSWER.pasteHelp }}</p>
      <textarea
        ref="area"
        v-model="text"
        rows="5"
        spellcheck="false"
        autocomplete="off"
        autocapitalize="off"
        :aria-labelledby="`${ids}-heading`"
        :aria-describedby="described"
        :aria-invalid="refusal === null ? undefined : 'true'"
        :class="[
          'block w-full min-w-0 resize-y rounded-lg border bg-surface px-2 py-1.5 font-mono text-[13px] leading-5 text-ink [font-variant-ligatures:none]',
          borderOf(refusal !== null),
        ]"
      ></textarea>
      <div v-if="refusal !== null" :id="`${ids}-refusal`" ref="alertBox" role="alert" tabindex="-1" class="min-w-0">
        <p :class="errorClass">
          <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]"><path d="M7 1.5L13 12.5H1ZM7 5.5v3.2M7 10.6v.1" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ refusal }}</span>
        </p>
      </div>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="buttonClass" @click="dismiss">{{ ANSWER.cancel }}</button>
        <button type="submit" :aria-disabled="empty ? 'true' : undefined" :class="buttonClass">{{ ANSWER.readIn }}</button>
      </div>
    </form>
  </dialog>
</template>
