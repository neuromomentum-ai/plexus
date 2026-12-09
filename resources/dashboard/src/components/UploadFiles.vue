<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { post } from '../api'
import { boxed, FILE_REFUSALS, type FileRefusal, readFile, refusalsOfFiles, storedBytes } from '../knowledge/files'
import { addFailure, addOutcome, brokenFile, named, UPLOAD, uploadWords, useSay, WRITE } from '../knowledge/write'
import { size } from '../format'

/**
 * The upload of files into a base (K4), in the pattern DeleteSkill has. `open()` takes the base's name and the names it holds.
 * Each file chosen is read once, as the server will store it (`readFile`), and all are weighed together against the names
 * the base holds; none is sent while one is refused, and the server asks all again: a name another took meanwhile comes
 * back under its file. All are added, or none. While the request is in flight Cancel and Escape do nothing, so an add is
 * never lost to a dismissed dialog. A success closes it, gives the focus back to the button that opened it and says `added`
 * with how many files were added: the page reads the base again.
 */
const emit = defineEmits<{ added: [count: number] }>()

interface Entry {
  key: number
  name: string
  size: number
  /** The text as the server will store it; null for a file that was not read. */
  text: string | null
  own: FileRefusal | null
}

const ids = useId()
const dialog = ref<HTMLDialogElement | null>(null)
const picker = ref<HTMLInputElement | null>(null)
const chooseButton = ref<HTMLButtonElement | null>(null)
const list = ref<HTMLElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
// The contents exist only while the dialog is open, so each opening starts empty.
const shown = ref(false)
const busy = ref(false)
const base = ref({ name: '', held: [] as string[] })
const files = ref<Entry[]>([])
// What the server said of a file after the page let it through, by the file: kept while the others are taken out.
const fromServer = ref<Record<number, string>>({})
// A refusal that is of no file: the host's limit, a base gone, a failure.
const failure = ref<string | null>(null)
let opener: Element | null = null
let keys = 0
// The last choice is the list: a slow read of an earlier one does not land over it.
let choice = 0

const weighed = computed(() => refusalsOfFiles(files.value.map((file) => ({ name: file.name, refusal: file.own })), base.value.held))
const reasons = computed(() =>
  files.value.map((file, at) => {
    const own = weighed.value[at] ?? null

    return fromServer.value[file.key] ?? (own === null ? null : FILE_REFUSALS[own])
  }),
)
const refused = computed(() => reasons.value.filter((reason) => reason !== null).length)
const words = computed(() => uploadWords(files.value.length, refused.value))
const alert = computed(() => failure.value ?? words.value.alert)
// Said to one who does not see the list, while every file listed is sound: when one is refused the alert speaks instead. It is
// said through `say`, so a new choice of the same count is said again.
const listedLine = ref<string | null>(null)
const say = useSay(listedLine)

/** The line after the list has changed: how many files are listed while all are sound, else nothing. */
function announce(): void {
  say(files.value.length > 0 && alert.value === null ? UPLOAD.listedSentence(files.value.length) : null)
}

async function open(what: { name: string; held: string[] }): Promise<void> {
  opener = document.activeElement
  base.value = { name: what.name, held: [...what.held] }
  files.value = []
  fromServer.value = {}
  failure.value = null
  busy.value = false
  say(null)
  choice++
  shown.value = true
  await nextTick()
  dialog.value?.showModal()
  chooseButton.value?.focus()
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

function pick(): void {
  if (!busy.value) {
    picker.value?.click()
  }
}

async function chosen(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const picked = Array.from(input.files ?? [])
  // So the same files chosen again are a change, and are read again.
  input.value = ''

  if (picked.length === 0 || busy.value) {
    return
  }

  const mine = ++choice
  const read = await Promise.all(
    picked.map((file) =>
      readFile(file).catch(() => ({ name: file.name, size: file.size, text: null, refusal: 'unread' as FileRefusal | null })),
    ),
  )

  // A read that ends while the files are being added does not replace the list the request holds the places of.
  if (mine !== choice || busy.value) {
    return
  }

  files.value = read.map((one) => ({ key: ++keys, name: one.name, size: one.size, text: one.text, own: one.refusal }))
  fromServer.value = {}
  failure.value = null
  announce()
}

async function takeOut(key: number): Promise<void> {
  if (busy.value) {
    return
  }

  const at = files.value.findIndex((file) => file.key === key)

  files.value = files.value.filter((file) => file.key !== key)
  failure.value = null
  announce()
  // The button pressed is gone and the dialog is modal: the focus goes to the file now at that place, else the one before it,
  // else where a choice is made, so a reader of a screen is not left at the top of the page.
  await nextTick()

  const buttons = list.value?.querySelectorAll<HTMLElement>('button') ?? []

  ;(buttons[at] ?? buttons[at - 1] ?? chooseButton.value)?.focus()
}

async function submit(): Promise<void> {
  if (busy.value || files.value.length === 0 || refused.value > 0) {
    return
  }

  // A name or a text that holds half of a character is listed with the server's sentence for it, and nothing is sent.
  const halves: Record<number, string> = {}

  for (const file of files.value) {
    const reason = brokenFile({ name: file.name, text: file.text })

    if (reason !== null) {
      halves[file.key] = reason
    }
  }

  if (Object.keys(halves).length > 0) {
    fromServer.value = halves
    failure.value = null
    announce()
    await nextTick()
    alertBox.value?.focus()

    return
  }

  busy.value = true
  failure.value = null
  const listed = [...files.value]
  let outcome: ReturnType<typeof addOutcome>

  try {
    outcome = addOutcome(201, await post(`knowledge/${encodeURIComponent(base.value.name)}/documents`, { documents: listed.map((file) => ({ name: file.name, text: boxed(file.text ?? '') })) }))
  } catch (error) {
    outcome = addFailure(error)
  }

  busy.value = false

  if (outcome.alert === null && Object.keys(outcome.places).length === 0) {
    dialog.value?.close()
    emit('added', listed.length)

    return
  }

  const said: Record<number, string> = {}

  for (const [place, reason] of Object.entries(outcome.places)) {
    const file = listed[Number(place)]

    if (file !== undefined) {
      said[file.key] = reason
    }
  }

  fromServer.value = said
  failure.value = outcome.alert
  announce()
  await nextTick()
  alertBox.value?.focus()
}

defineExpose({ open })
</script>

<template>
  <dialog
    ref="dialog"
    class="upload-files m-auto box-border max-h-[calc(100dvh-2rem)] w-[min(calc(100vw-2rem),480px)] max-w-none overflow-y-auto rounded-xl border border-solid border-line-strong bg-surface p-0 text-ink backdrop:bg-[rgb(24_24_27/0.6)]"
    :aria-labelledby="`${ids}-heading`"
    :aria-describedby="`${ids}-lead`"
    @cancel="cancel"
    @close="closed"
  >
    <form v-if="shown" class="flex min-w-0 flex-col gap-3.5 p-5" novalidate @submit.prevent="submit">
      <h2 :id="`${ids}-heading`" class="m-0 text-xl font-bold leading-7 [overflow-wrap:anywhere]">{{ UPLOAD.heading(base.name) }}</h2>
      <p :id="`${ids}-lead`" class="m-0 min-w-0 text-muted [overflow-wrap:anywhere]">{{ UPLOAD.lead }}</p>
      <!-- Kept out of sight: "Choose files" presses it, so the page's own button is the one that is seen and named. -->
      <input ref="picker" type="file" hidden multiple accept=".txt,.md,text/plain,text/markdown" :aria-label="UPLOAD.choose" @change="chosen" />

      <ul v-if="files.length > 0" ref="list" role="list" class="m-0 flex list-none flex-col rounded-lg border border-solid border-line p-0">
        <li v-for="(file, at) in files" :key="file.key" class="flex min-w-0 flex-col gap-0.5 border-t border-line px-3 py-2.5 first:border-t-0">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
            <span class="min-w-0 flex-[1_1_160px] font-mono text-[13px] [overflow-wrap:anywhere]">{{ file.name }}</span>
            <span class="flex-none text-muted">{{ size(file.text === null ? file.size : storedBytes(file.text)) }}</span>
            <button
              type="button"
              :aria-label="named(UPLOAD.takeOut, file.name)"
              :aria-disabled="busy ? 'true' : undefined"
              class="h-7 flex-none cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 text-[13px] font-medium text-ink"
              @click="takeOut(file.key)"
            >
              {{ UPLOAD.takeOut }}
            </button>
          </div>
          <span v-if="reasons[at] !== null" class="min-w-0 text-[13px] text-fail-ink [overflow-wrap:anywhere]">{{ reasons[at] }}</span>
        </li>
      </ul>

      <p role="status" class="sr-only">{{ listedLine }}</p>

      <div v-if="alert !== null" :id="`${ids}-alert`" ref="alertBox" role="alert" tabindex="-1" class="min-w-0 rounded-lg border border-solid border-fail-line bg-fail-tint px-3 py-2.5 text-fail-ink [overflow-wrap:anywhere]">
        {{ alert }}
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <button
          v-if="files.length > 0"
          type="submit"
          :aria-disabled="busy || refused > 0 ? 'true' : undefined"
          :aria-describedby="refused > 0 ? `${ids}-alert` : undefined"
          class="h-9 rounded-lg border border-solid px-4 font-semibold"
          :class="refused > 0 ? 'cursor-not-allowed border-line-strong bg-badge text-muted' : 'cursor-pointer border-accent bg-accent text-surface'"
        >
          {{ busy ? UPLOAD.adding : words.add }}
        </button>
        <button
          ref="chooseButton"
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-9 cursor-pointer rounded-lg border border-solid border-ink bg-ink px-3.5 font-semibold text-surface"
          @click="pick"
        >
          {{ files.length > 0 ? UPLOAD.chooseAgain : UPLOAD.choose }}
        </button>
        <button
          type="button"
          :aria-disabled="busy ? 'true' : undefined"
          class="h-9 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-medium text-ink"
          @click="dismiss"
        >
          {{ WRITE.cancel }}
        </button>
      </div>
    </form>
  </dialog>
</template>
