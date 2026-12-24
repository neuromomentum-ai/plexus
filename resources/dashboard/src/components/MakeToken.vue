<script setup lang="ts">
import { focusDrawn } from '../navigation'
import { secondaryButtonClass, wrapClass } from '../style'
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import { failureOf, post } from '../api'
import { copyText } from '../clipboard'
import { useLeaving } from '../leaving'
import { madeOutcome, TOKEN } from '../tokens'
import { borderOf, controlClass, labelClass, noteClass } from './fields/style'
import { DIALOG_WIDTH_WIDE, useModal } from './modal'
import DialogAlert from './DialogAlert.vue'
import ModalDialog from './ModalDialog.vue'
import DialogFoot from './DialogFoot.vue'
import { ariaDescribedBy, ariaInvalid, pathId } from './fields/ids'
import ErrorLine from './ErrorLine.vue'

/**
 * The dialog that makes a webhook token and shows it once, in one `<dialog>` of two steps. The token exists only in
 * `token`, one `ref` of this component: emptied on every closing, on `pagehide` and on unmount, and never put in a
 * store, a prop, an emit, the address, `history.state`, web storage, a console line or an error message.
 */
const props = defineProps<{ slug: string }>()
const emit = defineEmits<{ made: [name: string]; failed: [] }>()

const ids = useId()
const idOf = (part: string): string => pathId(ids, part)
// Escape while the request is in flight, or while the token is shown: the one way out is the button. A closing a browser lets
// through then is undone: held open until the answer, and while the token is shown.
const holds = (): boolean => busy.value || shownToken.value
const modal = useModal({
  stays: holds,
  reopens: holds,
  held: () => {
    if (shownToken.value) {
      said.value = TOKEN.onlyNow
    }
  },
  closing: forget,
})
// The contents exist only while the dialog is open, so each opening starts empty.
const { shown, busy, dismiss } = modal
const nameInput = ref<HTMLInputElement | null>(null)
const copyButton = ref<HTMLButtonElement | null>(null)
const codeBlock = ref<HTMLElement | null>(null)
const alertBox = ref<InstanceType<typeof DialogAlert> | null>(null)
const name = ref('')
const problems = ref<string[]>([])
const alert = ref<string | null>(null)
// The one place the token is kept: set from the answer, emptied on every closing.
const token = ref('')
const madeName = ref('')
const said = ref('')

const shownToken = computed(() => token.value !== '')

useLeaving(() => (shownToken.value ? TOKEN.leave(madeName.value) : null))

function forget(): void {
  token.value = ''
}

async function open(): Promise<void> {
  forget()
  name.value = ''
  madeName.value = ''
  said.value = ''
  problems.value = []
  alert.value = null
  await modal.show(() => nameInput.value)
}

async function submit(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  problems.value = []
  alert.value = null
  const asked = name.value
  let outcome: ReturnType<typeof madeOutcome>

  try {
    outcome = madeOutcome(201, await post<unknown>(`flows/${encodeURIComponent(props.slug)}/hook-tokens`, { name: asked }))
  } catch (error) {
    const fault = failureOf(error)
    outcome = madeOutcome(fault.status, fault.body)
  }

  busy.value = false

  if (outcome.token !== null) {
    madeName.value = outcome.made?.name ?? asked
    token.value = outcome.token
    await focusDrawn(copyButton)

    return
  }

  problems.value = outcome.fields.name
  alert.value = outcome.alert
  // A lost answer may have made the token: the page reads the flow again, so its list shows one that was.
  emit('failed')
  await nextTick()

  if (problems.value.length > 0) {
    nameInput.value?.focus()
  } else {
    alertBox.value?.focus()
  }
}

async function copy(): Promise<void> {
  said.value = (await copyText(token.value, codeBlock.value)) ? TOKEN.copied : TOKEN.notCopied
}

function finish(): void {
  const name = madeName.value

  forget()
  modal.close()
  emit('made', name)
}

// A page the browser keeps to go back to holds no token.
window.addEventListener('pagehide', forget)
onBeforeUnmount(() => {
  window.removeEventListener('pagehide', forget)
  forget()
})

// `isOpen` keeps the dialog mounted while it is open, whatever the page reads of the ability meanwhile.
defineExpose({ open, isOpen: computed(() => shown.value) })
</script>

<template>
  <ModalDialog
    :modal="modal"
    class="make-token"
    :labelled-by="idOf('heading')"
    :described-by="shownToken ? idOf('text') : undefined"
    :width="DIALOG_WIDTH_WIDE"
  >
    <form v-if="!shownToken && madeName === ''" class="flex min-w-0 flex-col gap-3.5 p-5" novalidate @submit.prevent="submit">
      <h2 :id="idOf('heading')" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ TOKEN.nameHeading(slug) }}</h2>

      <div class="flex min-w-0 flex-col gap-1">
        <label :for="idOf('name')" :class="labelClass">{{ TOKEN.name }}</label>
        <input
          :id="idOf('name')"
          ref="nameInput"
          v-model="name"
          type="text"
          spellcheck="false"
          autocomplete="off"
          autocapitalize="off"
          :aria-describedby="ariaDescribedBy(idOf('help'), problems.length > 0 ? idOf('error') : '')"
          :aria-invalid="ariaInvalid(problems)"
          :class="[controlClass, 'box-border', borderOf(problems.length > 0), 'font-mono text-[13px]']"
        />
        <p :id="idOf('help')" :class="[noteClass, 'text-muted']">{{ TOKEN.nameHelp }}</p>
        <div v-if="problems.length > 0" :id="idOf('error')" class="flex flex-col gap-1">
          <ErrorLine v-for="line in problems" :key="line">{{ line }}</ErrorLine>
        </div>
      </div>

      <DialogAlert v-if="alert !== null" ref="alertBox">{{ alert }}</DialogAlert>

      <DialogFoot :cancel="TOKEN.cancel" :disabled="busy" @cancel="dismiss">
        <button type="submit" :aria-disabled="busy ? 'true' : undefined" class="primary-action h-8 px-3">{{ busy ? TOKEN.making : TOKEN.makeButton }}</button>
      </DialogFoot>
    </form>

    <div v-else class="flex min-w-0 flex-col gap-3.5 p-5">
      <h2 :id="idOf('heading')" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ TOKEN.madeHeading(madeName) }}</h2>
      <p :id="idOf('text')" class="m-0" :class="wrapClass">{{ TOKEN.madeText(slug) }}</p>
      <code ref="codeBlock" class="block min-h-[2.25rem] max-w-full select-all whitespace-pre-wrap rounded-lg border border-line bg-badge px-2.5 py-1.5 font-mono text-[13px] [overflow-wrap:anywhere]">{{ token }}</code>
      <p role="status" class="m-0 min-h-[18px] text-[13px]" :class="wrapClass">{{ said }}</p>
      <div class="flex flex-wrap justify-end gap-2">
        <button
          ref="copyButton"
          type="button"
          :class="secondaryButtonClass"
          @click="copy"
        >
          {{ TOKEN.copy }}
        </button>
        <button type="button" class="primary-action h-8 px-3" @click="finish">{{ TOKEN.close }}</button>
      </div>
    </div>
  </ModalDialog>
</template>
