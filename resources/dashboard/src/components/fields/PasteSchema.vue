<script setup lang="ts">
import { focusDrawn } from '../../navigation'
import { computed, ref, useId } from 'vue'
import { useModal } from '../modal'
import ModalDialog from '../ModalDialog.vue'
import { ANSWER, listed, type Answer } from './answer'
import { borderOf, inertClass, noteClass } from './style'
import { secondaryButton28Class } from '../../style'
import { parseJson } from './values'
import ErrorLine from '../ErrorLine.vue'

/**
 * The dialog that reads a pasted JSON Schema into an answer's rows. The text is read, never run. One that is no JSON, that
 * the rows cannot hold or that names no field is refused inside and the dialog stays open; one read is said in `read` and the dialog closes.
 */
const emit = defineEmits<{ read: [answer: Answer] }>()

const ids = useId()
const modal = useModal()
// The contents exist only while the dialog is open; open() empties the box and the refusal.
const { dismiss } = modal
const area = ref<HTMLTextAreaElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const text = ref('')
const refusal = ref<string | null>(null)

const empty = computed(() => text.value.trim() === '')
const described = computed(() => (refusal.value === null ? `${ids}-help` : `${ids}-refusal`))

/** Both buttons of the dialog, drawn alike; off in the muted grey on the badge's ground. */
const buttonClass = `${secondaryButton28Class} ${inertClass}`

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

  if (answer === null || 'reason' in answer || answer.fields.length === 0) {
    refusal.value = answer === null ? ANSWER.notJson : 'reason' in answer ? ANSWER.cannotHold(answer.reason) : ANSWER.noFields
    await focusDrawn(alertBox)

    return
  }

  emit('read', answer)
  modal.close()
}

defineExpose({ open })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="paste-schema"
    :labelled-by="`${ids}-heading`"
    :described-by="refusal === null ? `${ids}-help` : undefined"
    width="w-[min(calc(100vw-2rem),520px)]"
  >
    <form class="flex min-w-0 flex-col gap-3.5 px-[18px] py-4" novalidate @submit.prevent="read">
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
        <ErrorLine>{{ refusal }}</ErrorLine>
      </div>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="buttonClass" @click="dismiss">{{ ANSWER.cancel }}</button>
        <button type="submit" :aria-disabled="empty ? 'true' : undefined" :class="buttonClass">{{ ANSWER.readIn }}</button>
      </div>
    </form>
  </ModalDialog>
</template>
