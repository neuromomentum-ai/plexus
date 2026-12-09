<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ApiError, get, post, put } from '../api'
import PageState from '../components/PageState.vue'
import WideEditor from '../components/fields/WideEditor.vue'
import { borderOf, errorClass } from '../components/fields/style'
import { useLeaving } from '../leaving'
import { boxed, FILE_REFUSALS, type FileRefusal, phpTrim, readFile } from '../knowledge/files'
import { basePageRoute } from '../knowledge/library'
import {
  brokenFields,
  DOCUMENT,
  documentBody,
  fillOfFile,
  formPlace,
  goneOf,
  hasPage,
  isEdited,
  leaveQuestion,
  NOT_HERE,
  overName,
  savedSentence,
  saveFailure,
  saveOutcome,
  sentPreview,
  textCount,
  useSay,
  whoseName,
  WRITE,
} from '../knowledge/write'
import { useResource } from '../resource'
import { announceSkill } from '../skills/write'
import type { BaseAnswer, BaseDocument, DocumentAnswer, KnowledgeAnswer, WriteAnswer } from '../types'

/**
 * The form of a document of a base: a new one at `/knowledge/:name/documents/new` (no `id`), an edit at
 * `/knowledge/:name/documents/:id/edit`. An edit reads that one document (`knowledge/{name}/documents/{id}`), not the whole
 * base: a 404 that says the document is gone says so, one that says the base is gone says the base is not there.
 * Both fields are sent as typed; the server trims the name, stores the text as `files.ts` says and holds every rule, and says
 * each problem under its field. An edit sends the stamp the page read the document with, so a save after another's is refused
 * and what was typed stays: the form then offers the base as it is now, in a new tab, and to save the text over it.
 * "Fill from a file" reads a file in the browser, as the server would store it, into the box. Leaving with edits asks first.
 */
const props = defineProps<{ name: string; id?: string }>()

type Field = 'name' | 'text'
const FIELDS: readonly Field[] = ['name', 'text']

const router = useRouter()
const ids = useId()
const editing = computed(() => props.id !== undefined)
// A base named `new` has no page, and nothing under its address is written: that address reads only the library, which says
// whether the reader may write it.
const named = computed(() => hasPage(props.name))
// An id is digits without a leading zero, at most 18: anything else names no document, and is never sent.
const validId = computed(() => props.id !== undefined && /^[1-9][0-9]{0,17}$/.test(props.id))

// An edit with an id that may name a document reads that one document; the base's read is for a new document, and for an id
// that is no document number (which names none, and which the base's read says the base of).
const readsOne = computed(() => named.value && editing.value && validId.value)
const addressOf = computed(() => `knowledge/${encodeURIComponent(props.name)}`)
const detail = useResource<BaseAnswer>(() => (named.value && !readsOne.value ? addressOf.value : null))
const one = useResource<DocumentAnswer>(() => (readsOne.value ? `${addressOf.value}/documents/${props.id}` : null))
const library = useResource<KnowledgeAnswer>(() => (named.value ? null : 'knowledge'))

const answer = computed(() => (named.value ? (readsOne.value ? one.data.value : detail.data.value) : library.data.value))
const document = computed<BaseDocument | null>(() => (readsOne.value ? (one.data.value?.document ?? null) : null))
const canEdit = computed(() => answer.value?.can?.edit === true)
const refusal = computed(() => (!named.value ? NOT_HERE.newName : editing.value && document.value === null ? DOCUMENT.noSuchDocument : null))
const place = computed(() =>
  formPlace({
    reads: [detail.state.value, one.state.value, library.state.value],
    canEdit: canEdit.value,
    refusal: refusal.value,
    gone: goneOf(one.refusal.value),
  }),
)
const blocked = computed(() => place.value.sentence !== null)

const none = (): Record<Field, string[]> => ({ name: [], text: [] })
const problems = ref<Record<Field, string[]>>(none())
const alert = ref<string | null>(null)
const busy = ref(false)
// After a save refused because another saved meanwhile: the way to read the base now, and to save over it.
const stale = ref(false)
const overwriting = ref(false)
// The form goes on to the base it saved: leaving then asks nothing.
let own = false

const opened = ref({ name: '', text: '' })
const draft = ref({ name: '', text: '' })
const stamp = ref<number | null>(null)

// An edit's form starts from the document as read; another document's address starts it again.
watch(
  document,
  (read) => {
    if (read === null || !editing.value) {
      return
    }

    // A text that begins with a mark is boxed with one more, as a save is sent: the server drops one, and an unedited form
    // stores what it opened with. Both the opened text and the draft, so that nothing is said to be edited.
    opened.value = { name: read.name, text: boxed(read.text) }
    draft.value = { name: read.name, text: boxed(read.text) }
    stamp.value = read.stamp
    problems.value = none()
    alert.value = null
    stale.value = false
  },
  { immediate: true },
)

const count = computed(() => textCount(draft.value.text))
const preview = computed(() => sentPreview(draft.value.name, draft.value.text))
/** The base's page, as the stale refusal links it, in a new tab. */
const pageHref = computed(() => (named.value ? router.resolve(basePageRoute(props.name)).href : null))
const whose = computed(() => whoseName(answer.value?.actor))

// What "Fill from a file" says: the reason a file was refused, under the text; or the file read, on the status line.
const fileProblem = ref<string | null>(null)
const filled = ref<string | null>(null)
const say = useSay(filled)

const idOf = (part: string) => `${ids}-${part}`
const described = (field: Field) => {
  const helps = field === 'name' ? [idOf('name-help')] : [idOf('text-help'), idOf('text-count'), fileProblem.value === null ? '' : idOf('file')]

  return [...helps, problems.value[field].length > 0 ? idOf(`${field}-error`) : ''].filter((part) => part !== '').join(' ')
}
const invalid = (field: Field) => (problems.value[field].length > 0 || (field === 'text' && fileProblem.value !== null) ? 'true' : undefined)

const nameInput = ref<HTMLInputElement | null>(null)
const textArea = ref<HTMLTextAreaElement | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const wide = ref<InstanceType<typeof WideEditor> | null>(null)

/** A field typed in again loses what was said of it. */
function typed(field: Field): void {
  if (problems.value[field].length > 0) {
    problems.value = { ...problems.value, [field]: [] }
  }

  if (field === 'text') {
    fileProblem.value = null
  }
}

function focusFirst(): void {
  const first = FIELDS.find((field) => problems.value[field].length > 0)
  const targets: Record<Field, () => HTMLElement | null> = { name: () => nameInput.value, text: () => textArea.value }

  ;(first === undefined ? alertBox.value : targets[first]())?.focus()
}

/** What a refused save says: under the fields and in the alert, the focus on the first. */
async function said(outcome: ReturnType<typeof saveOutcome>): Promise<void> {
  problems.value = { name: outcome.fields.name, text: outcome.fields.text }
  alert.value = outcome.alert
  await nextTick()
  focusFirst()
}

// The last file chosen is the one read: a slow read of an earlier one does not land over it.
let choice = 0

/** A file read as the server will store it, in place of the text; refused, it says why under the text and changes nothing. */
async function chosen(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  // So the same file chosen again is a change, and is read again.
  input.value = ''

  if (file === undefined) {
    return
  }

  const mine = ++choice
  // A file that cannot be read (removed since the choice, a placeholder that is offline) is said as the upload says it.
  const read = await readFile(file).catch(() => ({ name: file.name, size: file.size, text: null, refusal: 'unread' as FileRefusal | null }))

  if (mine !== choice) {
    return
  }

  // A name already typed is the one used, so a file's own name that is too long is no reason to refuse it.
  const filling = fillOfFile(read, draft.value.name)

  if (filling.refusal !== null || read.text === null) {
    fileProblem.value = FILE_REFUSALS[filling.refusal ?? 'encoding']
    say(null)

    return
  }

  fileProblem.value = null
  problems.value = { ...problems.value, text: [] }
  // A text that still begins with a mark (a file of two) is boxed with one more, so what is stored is the file's stored text.
  const text = boxed(read.text)
  draft.value = { name: filling.name, text }
  say(DOCUMENT.read(read.name))
  await nextTick()
  textArea.value?.focus()
}

/** Saves the form's text over the document as it is now: the document is read again, and its stamp is the one sent. */
async function overwrite(): Promise<void> {
  if (busy.value) {
    return
  }

  busy.value = true
  overwriting.value = true
  let found: BaseDocument

  try {
    found = (await get<DocumentAnswer>(`${addressOf.value}/documents/${props.id}`)).document
  } catch (error) {
    busy.value = false
    overwriting.value = false
    // Only a 404 takes the two ways away: for any other failure the document may still be there, and they stay.
    if (error instanceof ApiError && error.status === 404) {
      stale.value = false
    }
    await said(error instanceof ApiError ? saveOutcome(error.status, error.body, 'document') : saveOutcome(0, null, 'document'))

    return
  }

  busy.value = false
  overwriting.value = false
  // A name left as it was opened follows a rename made meanwhile; a typed one is kept.
  const over = overName(opened.value.name, draft.value.name, found.name)

  if (draft.value.name === opened.value.name) {
    draft.value.name = over.name
    opened.value = { ...opened.value, name: over.name }
  }

  stamp.value = found.stamp
  await submit(true, over.said)
}

async function submit(over = false, overSaid: string | null = null): Promise<void> {
  if (busy.value) {
    return
  }

  problems.value = none()

  // Half of a character is refused here, in the server's own sentence under its field: nothing is sent, and what an earlier
  // answer said (the stale refusal, with its two ways) is still true, so it stands.
  const broken = brokenFields({ name: draft.value.name, text: draft.value.text })

  if (broken.name.length > 0 || broken.text.length > 0) {
    problems.value = { name: broken.name, text: broken.text }
    await nextTick()
    focusFirst()

    return
  }

  alert.value = null
  say(null)

  busy.value = true
  overwriting.value = over
  const body = documentBody(draft.value, editing.value ? { stamp: stamp.value } : null)
  const what = editing.value ? 'document' : 'new-document'
  const address = `knowledge/${encodeURIComponent(props.name)}/documents`
  let outcome: ReturnType<typeof saveOutcome>
  let saved: WriteAnswer | null = null

  try {
    saved = editing.value ? await put<WriteAnswer>(`${address}/${props.id}`, body) : await post<WriteAnswer>(address, body)
    outcome = saveOutcome(editing.value ? 200 : 201, saved, what)
  } catch (error) {
    outcome = saveFailure(error, what)
  }

  // The link and the button stand after the stale refusal and only it: any other answer takes them away.
  stale.value = outcome.stale
  busy.value = false
  overwriting.value = false

  if (outcome.saved) {
    // The name as the server stored it (trimmed), from the answer when it carries the document.
    const stored = editing.value ? saved?.document?.name : saved?.documents?.[0]?.name
    const name = typeof stored === 'string' && stored !== '' ? stored : phpTrim(draft.value.name)

    own = true
    stale.value = false
    announceSkill(`base:${props.name}`, overSaid ?? savedSentence(name))
    await router.push(basePageRoute(props.name))

    return
  }

  await said(outcome)
}

function cancel(): void {
  void router.push(named.value ? basePageRoute(props.name) : { name: 'knowledge' })
}

useLeaving(() => leaveQuestion('document', { edited: isEdited(opened.value, draft.value), own }))

const labelClass = 'font-semibold'
const helpClass = 'm-0 min-w-0 text-muted [overflow-wrap:anywhere]'
const inputClass = 'box-border h-10 w-full min-w-0 rounded-lg border border-solid bg-surface px-3 text-ink'
</script>

<template>
  <!-- The form keeps to the skill form's measure (880 px) from the frame's left edge, as the library keeps to its own. -->
  <div class="flex w-full max-w-[880px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/knowledge" class="text-muted no-underline">Knowledge</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <!-- A base named `new` has no page (its address is the form's): its name stands as text. -->
        <RouterLink v-if="named" :to="basePageRoute(name)" class="min-w-0 font-mono text-[13px] text-muted no-underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
        <span v-else class="min-w-0 font-mono text-[13px] text-muted [overflow-wrap:anywhere]">{{ name }}</span>
        <template v-if="editing && document !== null && !blocked">
          <span aria-hidden="true" class="text-line-strong">/</span>
          <span aria-current="page" class="min-w-0 font-semibold text-ink [overflow-wrap:anywhere]">{{ opened.name }}</span>
        </template>
        <span v-else aria-hidden="true" class="text-line-strong">/</span>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8">{{ editing ? DOCUMENT.editHeading : DOCUMENT.newHeading }}</h1>
      <p v-if="!blocked" class="m-0 max-w-[80ch] text-muted [overflow-wrap:anywhere]">{{ DOCUMENT.lead(name) }}</p>
    </div>

    <PageState :state="place.state" :missing="place.sentence" :forbidden="place.sentence" :done="filled">
      <form class="m-0 flex min-w-0 flex-col gap-5" novalidate @submit.prevent="submit()">
        <div class="flex min-w-0 flex-col gap-5 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4">
          <div class="flex min-w-0 max-w-[560px] flex-col gap-1.5">
            <label :for="idOf('name')" :class="labelClass">{{ DOCUMENT.nameLabel }}</label>
            <input
              :id="idOf('name')"
              ref="nameInput"
              v-model="draft.name"
              type="text"
              aria-required="true"
              spellcheck="false"
              autocomplete="off"
              :aria-describedby="described('name')"
              :aria-invalid="invalid('name')"
              :class="[inputClass, borderOf(problems.name.length > 0), 'font-mono text-[13px]']"
              @input="typed('name')"
            />
            <p :id="idOf('name-help')" :class="helpClass">{{ DOCUMENT.nameHelp }}</p>
            <div v-if="problems.name.length > 0" :id="idOf('name-error')" class="flex flex-col gap-1">
              <p v-for="(line, at) in problems.name" :key="at" :class="errorClass">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
              </p>
            </div>
          </div>

          <div class="flex min-w-0 flex-col gap-1.5">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
              <label :for="idOf('text')" :class="[labelClass, 'flex-[1_1_200px]']">{{ DOCUMENT.textLabel }}</label>
              <!-- A file input kept out of sight: the button presses it. It is chosen from, and never sent. -->
              <input
                ref="fileInput"
                type="file"
                hidden
                accept=".txt,.md,text/plain,text/markdown"
                :aria-label="DOCUMENT.fill"
                tabindex="-1"
                @change="chosen"
              />
              <button
                type="button"
                class="h-[34px] flex-none cursor-pointer rounded-lg border border-solid border-ink bg-ink px-3 text-[13px] font-semibold text-surface"
                @click="fileInput?.click()"
              >
                {{ DOCUMENT.fill }}
              </button>
              <!-- Named by its visible words first, then by the field: "Open wide, Text". -->
              <button
                type="button"
                :aria-label="`${DOCUMENT.openWide}, ${DOCUMENT.textLabel}`"
                class="h-[34px] flex-none cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 text-[13px] font-semibold text-ink"
                @click="wide?.open()"
              >
                {{ DOCUMENT.openWide }}
              </button>
            </div>
            <textarea
              :id="idOf('text')"
              ref="textArea"
              v-model="draft.text"
              rows="16"
              aria-required="true"
              spellcheck="false"
              :aria-describedby="described('text')"
              :aria-invalid="invalid('text')"
              :class="['box-border block w-full min-w-0 resize-y rounded-lg border border-solid bg-surface px-3.5 py-3 font-mono text-[13px] leading-5 text-ink', borderOf(problems.text.length > 0 || fileProblem !== null)]"
              @input="typed('text')"
            ></textarea>
            <div class="flex flex-wrap gap-x-6 gap-y-1">
              <p :id="idOf('text-help')" :class="[helpClass, 'max-w-[80ch] flex-[1_1_420px]']">{{ DOCUMENT.textHelp }}</p>
              <!-- Past 256 KiB it is said in the failing ink, its number saying it too. -->
              <p :id="idOf('text-count')" :class="['m-0 whitespace-nowrap', count.over ? 'font-medium text-fail-ink' : 'text-muted']">{{ count.text }}</p>
            </div>
            <p v-if="fileProblem !== null" :id="idOf('file')" role="alert" :class="errorClass">
              <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
              <span class="min-w-0 [overflow-wrap:anywhere]">{{ fileProblem }}</span>
            </p>
            <div v-if="problems.text.length > 0" :id="idOf('text-error')" class="flex flex-col gap-1">
              <p v-for="(line, at) in problems.text" :key="at" :class="errorClass">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
              </p>
            </div>
            <WideEditor
              ref="wide"
              :heading="DOCUMENT.textLabel"
              :help="DOCUMENT.textHelp"
              :changed="null"
              mono
              :error="problems.text[0] ?? fileProblem"
              :text="draft.text"
              :count="textCount"
              @input="(text: string) => { draft.text = text; typed('text') }"
            />
          </div>
        </div>

        <div v-if="alert !== null" ref="alertBox" role="alert" tabindex="-1" class="flex min-w-0 items-start gap-1.5 text-fail-ink">
          <svg aria-hidden="true" width="16" height="16" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ alert }}</span>
        </div>

        <!-- After a save refused because another saved meanwhile: the base as it is now, in a new tab, and the way to save
             this text over it. Beside the alert, not in it: the alert is said once, these stay to be used. -->
        <div v-if="stale" class="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2">
          <a v-if="pageHref" :href="pageHref" target="_blank" rel="noopener" class="min-w-0 text-ink underline [overflow-wrap:anywhere]">
            {{ WRITE.readNow }}{{ ' ' }}<span class="text-muted">{{ WRITE.newTab }}</span>
          </a>
          <button
            type="button"
            :aria-disabled="busy ? 'true' : undefined"
            class="h-10 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-medium text-ink"
            @click="overwrite"
          >
            {{ overwriting ? WRITE.saving : DOCUMENT.saveOver }}
          </button>
        </div>

        <div class="flex min-w-0 flex-wrap items-center gap-3">
          <button
            type="submit"
            :aria-disabled="busy ? 'true' : undefined"
            class="h-10 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-4 font-semibold text-surface"
          >
            {{ busy && !overwriting ? WRITE.saving : DOCUMENT.save }}
          </button>
          <button type="button" class="h-10 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-medium text-ink" @click="cancel">
            {{ WRITE.cancel }}
          </button>
          <p class="m-0 min-w-0 flex-[1_1_240px] text-muted [overflow-wrap:anywhere]">{{ whose }}</p>
        </div>

        <!-- What a node is sent of this document, once the form holds a name and a text. -->
        <div role="note" class="flex min-w-0 flex-col gap-1 rounded-xl border border-line bg-surface px-5 py-4">
          <h2 class="m-0 text-sm font-semibold leading-5">{{ DOCUMENT.noteHeading }}</h2>
          <p class="m-0 max-w-[80ch] text-muted">{{ DOCUMENT.noteLead }}</p>
          <pre
            v-if="preview !== null"
            class="m-0 mt-1 whitespace-pre-wrap rounded-lg border border-line bg-ground px-3.5 py-3 font-mono text-[13px] leading-5 [overflow-wrap:anywhere]"
          >{{ preview }}</pre>
        </div>
      </form>
    </PageState>

    <p v-if="blocked" class="m-0">
      <RouterLink to="/knowledge" class="text-ink underline">{{ WRITE.backToLibrary }}</RouterLink>
    </p>
  </div>
</template>
