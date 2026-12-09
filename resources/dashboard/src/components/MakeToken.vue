<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import { ApiError, post } from '../api'
import { copyText } from '../clipboard'
import { useLeaving } from '../leaving'
import { madeOutcome, TOKEN } from '../tokens'
import { borderOf, controlClass, errorClass, labelClass, noteClass } from './fields/style'

/**
 * The dialog that makes a webhook token and shows it once, in one `<dialog>` of two steps, so the focus never leaves it
 * between the name and the token. `open()` asks the name; the answer that makes the token is the only place it exists: it is
 * set in `token`, one `ref` of this component, shown in a `code` block and emptied on every closing, on `pagehide` and when
 * the component unmounts. It is never in a store, a prop, an emit (`made` carries the name), the address, `history.state`,
 * `localStorage`, `sessionStorage`, a console line or an error's message. While it is shown, Escape closes nothing and says
 * why, `I have it, close` is the one way out, and leaving the page asks first.
 */
const props = defineProps<{ slug: string }>()
const emit = defineEmits<{ made: [name: string]; failed: [] }>()

const ids = useId()
const idOf = (part: string): string => `${ids}-${part}`
const dialog = ref<HTMLDialogElement | null>(null)
const nameInput = ref<HTMLInputElement | null>(null)
const copyButton = ref<HTMLButtonElement | null>(null)
const codeBlock = ref<HTMLElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
// The contents exist only while the dialog is open, so each opening starts empty.
const shown = ref(false)
const busy = ref(false)
const name = ref('')
const problems = ref<string[]>([])
const alert = ref<string | null>(null)
// The one place the token is kept: set from the answer, emptied on every closing.
const token = ref('')
const madeName = ref('')
const said = ref('')
let opener: Element | null = null
// A closing the dialog's own buttons make; any other, while the token is shown, is undone.
let leaving = false

const shownToken = computed(() => token.value !== '')

useLeaving(() => (shownToken.value ? TOKEN.leave(madeName.value) : null))

function forget(): void {
  token.value = ''
}

async function open(): Promise<void> {
  opener = document.activeElement
  forget()
  name.value = ''
  madeName.value = ''
  said.value = ''
  problems.value = []
  alert.value = null
  busy.value = false
  leaving = false
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  nameInput.value?.focus()
}

function cancel(event: Event): void {
  // Escape while the request is in flight, or while the token is shown: the one way out is the button.
  if (busy.value || shownToken.value) {
    event.preventDefault()

    if (shownToken.value) {
      said.value = TOKEN.onlyNow
    }
  }
}

function closed(): void {
  // The event of a closing comes a moment after it: a dialog opened again meanwhile is open now, and has nothing to do.
  if (dialog.value?.open === true) {
    return
  }

  if (!leaving && (busy.value || shownToken.value)) {
    // A browser that lets a second Escape through: the dialog is held open until the answer, and while the token is shown.
    if (shownToken.value) {
      said.value = TOKEN.onlyNow
    }

    dialog.value?.showModal()

    return
  }

  forget()
  shown.value = false

  if (opener instanceof HTMLElement && opener.isConnected) {
    opener.focus()
  }

  opener = null
}

function dismiss(): void {
  if (!busy.value) {
    leaving = true
    dialog.value?.close()
  }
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
    outcome = error instanceof ApiError ? madeOutcome(error.status, error.body) : madeOutcome(0, null)
  }

  busy.value = false

  if (outcome.token !== null) {
    madeName.value = outcome.made?.name ?? asked
    token.value = outcome.token
    await nextTick()
    copyButton.value?.focus()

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
  leaving = true
  dialog.value?.close()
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
  <dialog
    ref="dialog"
    class="make-token m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),496px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
    :aria-labelledby="idOf('heading')"
    :aria-describedby="shownToken ? idOf('text') : undefined"
    @cancel="cancel"
    @close="closed"
  >
    <template v-if="shown">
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
            :aria-describedby="problems.length > 0 ? `${idOf('help')} ${idOf('error')}` : idOf('help')"
            :aria-invalid="problems.length > 0 ? 'true' : undefined"
            :class="[controlClass, 'box-border', borderOf(problems.length > 0), 'font-mono text-[13px]']"
          />
          <p :id="idOf('help')" :class="[noteClass, 'text-muted']">{{ TOKEN.nameHelp }}</p>
          <div v-if="problems.length > 0" :id="idOf('error')" class="flex flex-col gap-1">
            <p v-for="line in problems" :key="line" :class="errorClass">
              <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]">
                <path d="M7 2.5v5M7 10.5v.5" />
              </svg>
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
            {{ TOKEN.cancel }}
          </button>
          <button type="submit" :aria-disabled="busy ? 'true' : undefined" class="primary-action h-8 px-3">{{ busy ? TOKEN.making : TOKEN.makeButton }}</button>
        </div>
      </form>

      <div v-else class="flex min-w-0 flex-col gap-3.5 p-5">
        <h2 :id="idOf('heading')" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ TOKEN.madeHeading(madeName) }}</h2>
        <p :id="idOf('text')" class="m-0 min-w-0 [overflow-wrap:anywhere]">{{ TOKEN.madeText(slug) }}</p>
        <code ref="codeBlock" class="block min-h-[2.25rem] max-w-full select-all whitespace-pre-wrap rounded-lg border border-line bg-badge px-2.5 py-1.5 font-mono text-[13px] [overflow-wrap:anywhere]">{{ token }}</code>
        <p role="status" class="m-0 min-h-[18px] min-w-0 text-[13px] [overflow-wrap:anywhere]">{{ said }}</p>
        <div class="flex flex-wrap justify-end gap-2">
          <button
            ref="copyButton"
            type="button"
            class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
            @click="copy"
          >
            {{ TOKEN.copy }}
          </button>
          <button type="button" class="primary-action h-8 px-3" @click="finish">{{ TOKEN.close }}</button>
        </div>
      </div>
    </template>
  </dialog>
</template>
