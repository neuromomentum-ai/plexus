<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ApiError, get, post, put } from '../api'
import PageState from '../components/PageState.vue'
import { borderOf, errorClass } from '../components/fields/style'
import { useLeaving } from '../leaving'
import { useResource } from '../resource'
import { announceSkill, flattenLines } from '../skills/write'
import { basePageRoute } from '../knowledge/library'
import {
  baseBody,
  brokenFields,
  descriptionCount,
  formPlace,
  hasPage,
  isEdited,
  leaveQuestion,
  nameRefusal,
  NOT_HERE,
  savedSentence,
  saveFailure,
  saveOutcome,
  whoseName,
  WRITE,
} from '../knowledge/write'
import type { BaseAnswer, KnowledgeAnswer, WriteAnswer } from '../types'

/**
 * The form of a base of the library: a new one at `/knowledge/new` (no `name`), an edit of its description at
 * `/knowledge/:name/edit`. The name is typed once and fixed after: an edit shows it as text. Every field is sent as typed;
 * the server holds the rules and says each problem, under its field. An edit sends the stamp the page read the base with,
 * so a save after another's is refused and what was typed stays: the form then offers the base as it is now, in a new tab,
 * and to save the description over it. Leaving with edits not saved asks first.
 */
const props = defineProps<{ name?: string }>()

type Field = 'name' | 'description'
const FIELDS: readonly Field[] = ['name', 'description']

const router = useRouter()
const ids = useId()
const editing = computed(() => props.name !== undefined)
// A base named `new` has no page and no form: its address reads the library, which says whether the reader may write.
const named = computed(() => props.name !== undefined && hasPage(props.name))

const detail = useResource<BaseAnswer>(() => (named.value && props.name !== undefined ? `knowledge/${encodeURIComponent(props.name)}` : null))
// A new base reads the library for whether the reader may write it and whose name a save takes.
const library = useResource<KnowledgeAnswer>(() => (named.value ? null : 'knowledge'))

const answer = computed(() => (named.value ? detail.data.value : library.data.value))
const base = computed(() => detail.data.value?.base ?? null)
const canEdit = computed(() => answer.value?.can?.edit === true)
const refusal = computed(() => (editing.value && !named.value ? NOT_HERE.newName : null))
const place = computed(() => formPlace({ reads: [detail.state.value, library.state.value], canEdit: canEdit.value, refusal: refusal.value }))
const blocked = computed(() => place.value.sentence !== null)

const none = (): Record<Field, string[]> => ({ name: [], description: [] })
const problems = ref<Record<Field, string[]>>(none())
const alert = ref<string | null>(null)
const busy = ref(false)
// After a save refused because another saved meanwhile: the way to read the base now, and to save over it.
const stale = ref(false)
const overwriting = ref(false)
// The form goes on to the base it saved: leaving then asks nothing.
let own = false

const opened = ref({ name: '', description: '' })
const draft = ref({ name: '', description: '' })
const stamp = ref<number | null>(null)
const baseId = ref<number | null>(null)

// An edit's form starts from the base as read; another base's address starts it again.
watch(
  base,
  (read) => {
    if (read === null || !editing.value) {
      return
    }

    // The line is one line: it holds a description read with line breaks flattened, so what it shows, counts and sends is
    // one text, and the form is not edited by being opened.
    const start = { name: read.name, description: flattenLines(read.description ?? '') }
    opened.value = { ...start }
    draft.value = { ...start }
    stamp.value = read.stamp
    baseId.value = read.id
    problems.value = none()
    alert.value = null
    stale.value = false
  },
  { immediate: true },
)

const count = computed(() => descriptionCount(draft.value.description))
/** The base's page, as the stale refusal links it, in a new tab. */
const pageHref = computed(() => (props.name === undefined || !hasPage(props.name) ? null : router.resolve(basePageRoute(props.name)).href))
const whose = computed(() => whoseName(answer.value?.actor))

const idOf = (field: Field, part: 'help' | 'error') => `${ids}-${field}-${part}`
const described = (field: Field) => [idOf(field, 'help'), problems.value[field].length > 0 ? idOf(field, 'error') : ''].filter((part) => part !== '').join(' ')
const invalid = (field: Field) => (problems.value[field].length > 0 ? 'true' : undefined)

const nameInput = ref<HTMLInputElement | null>(null)
const lineInput = ref<HTMLInputElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)

/** A field typed in again loses what was said of it. */
function typed(field: Field): void {
  if (problems.value[field].length > 0) {
    problems.value = { ...problems.value, [field]: [] }
  }
}

function focusFirst(): void {
  const first = FIELDS.find((field) => problems.value[field].length > 0)
  const targets: Record<Field, () => HTMLElement | null> = { name: () => nameInput.value, description: () => lineInput.value }

  ;(first === undefined ? alertBox.value : targets[first]())?.focus()
}

/** What a refused save says: under the fields and in the alert, the focus on the first. */
async function said(outcome: ReturnType<typeof saveOutcome>): Promise<void> {
  problems.value = { name: outcome.fields.name, description: outcome.fields.description }
  alert.value = outcome.alert
  await nextTick()
  focusFirst()
}

/** Saves the form's text over the base as it is now: it is read again, and its stamp is the one sent. */
async function overwrite(): Promise<void> {
  if (busy.value || props.name === undefined) {
    return
  }

  busy.value = true
  overwriting.value = true

  try {
    // The stamp is read inside the try: an answer that holds no base is a failed read, said as one.
    const now = (await get<BaseAnswer>(`knowledge/${encodeURIComponent(props.name)}`)).base
    stamp.value = now.stamp
    baseId.value = now.id
  } catch (error) {
    busy.value = false
    overwriting.value = false
    if (error instanceof ApiError && error.status === 404) {
      stale.value = false
    }
    await said(error instanceof ApiError ? saveOutcome(error.status, error.body, 'description') : saveOutcome(0, null, 'description'))

    return
  }

  overwriting.value = false
  busy.value = false
  await submit(true)
}

async function submit(over = false): Promise<void> {
  if (busy.value) {
    return
  }

  problems.value = none()

  // Only a new base's name is refused by its address, and a stale refusal is only an edit's.
  const refused = editing.value ? null : nameRefusal(draft.value.name)

  if (refused !== null) {
    alert.value = null
    problems.value = { ...none(), name: [refused] }
    await nextTick()
    focusFirst()

    return
  }

  // Half of a character is refused here, in the server's own sentence under its field: nothing is sent, and what an earlier
  // answer said (the stale refusal, with its two ways) is still true, so it stands.
  const broken = brokenFields(editing.value ? { description: draft.value.description } : { name: draft.value.name, description: draft.value.description })

  if (broken.name.length > 0 || broken.description.length > 0) {
    problems.value = { name: broken.name, description: broken.description }
    await nextTick()
    focusFirst()

    return
  }

  alert.value = null

  busy.value = true
  overwriting.value = over
  const body = baseBody(draft.value, editing.value ? { stamp: stamp.value, id: baseId.value } : null)
  const what = editing.value ? 'description' : 'base'
  let outcome: ReturnType<typeof saveOutcome>
  let saved: WriteAnswer | null = null

  try {
    saved = editing.value ? await put<WriteAnswer>(`knowledge/${encodeURIComponent(props.name ?? '')}`, body) : await post<WriteAnswer>('knowledge', body)
    outcome = saveOutcome(editing.value ? 200 : 201, saved, what)
  } catch (error) {
    outcome = saveFailure(error, what)
  }

  // The link and the button stand after the stale refusal and only it: any other answer takes them away.
  stale.value = outcome.stale
  busy.value = false
  overwriting.value = false

  if (outcome.saved) {
    const name = typeof saved?.written?.name === 'string' && saved.written.name !== '' ? saved.written.name : editing.value ? (props.name ?? '') : draft.value.name

    own = true
    stale.value = false
    announceSkill(`base:${name}`, savedSentence(name))
    await router.push(basePageRoute(name))

    return
  }

  await said(outcome)
}

function cancel(): void {
  void router.push(props.name !== undefined && named.value ? basePageRoute(props.name) : { name: 'knowledge' })
}

useLeaving(() => leaveQuestion('base', { edited: isEdited(opened.value, draft.value), own }))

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
        <template v-if="name !== undefined">
          <!-- A base named `new` has no page (its address is the form's): its name stands as text. -->
          <RouterLink v-if="hasPage(name)" :to="basePageRoute(name)" class="min-w-0 font-mono text-[13px] text-muted no-underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
          <span v-else class="min-w-0 font-mono text-[13px] text-muted [overflow-wrap:anywhere]">{{ name }}</span>
          <span aria-hidden="true" class="text-line-strong">/</span>
        </template>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8">{{ editing ? WRITE.editHeading : WRITE.newBase }}</h1>
    </div>

    <PageState :state="place.state" :missing="place.sentence" :forbidden="place.sentence">
      <form class="m-0 flex min-w-0 flex-col gap-5" novalidate @submit.prevent="submit()">
        <div class="flex min-w-0 flex-col gap-5 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4">
          <div v-if="editing" class="flex min-w-0 flex-col gap-1">
            <span :class="labelClass">{{ WRITE.nameLabel }}</span>
            <span class="min-w-0 font-mono [overflow-wrap:anywhere]">{{ name }}</span>
            <p :class="helpClass">{{ WRITE.nameFixed }}</p>
          </div>
          <div v-else class="flex min-w-0 flex-col gap-1.5">
            <label :for="`${ids}-name`" :class="labelClass">{{ WRITE.nameLabel }}</label>
            <input
              :id="`${ids}-name`"
              ref="nameInput"
              v-model="draft.name"
              type="text"
              aria-required="true"
              spellcheck="false"
              autocomplete="off"
              autocapitalize="off"
              :aria-describedby="described('name')"
              :aria-invalid="invalid('name')"
              :class="[inputClass, borderOf(problems.name.length > 0), 'font-mono text-[13px]']"
              @input="typed('name')"
            />
            <p :id="idOf('name', 'help')" :class="helpClass">{{ WRITE.nameHelp }}</p>
            <div v-if="problems.name.length > 0" :id="idOf('name', 'error')" class="flex flex-col gap-1">
              <p v-for="(line, at) in problems.name" :key="at" :class="errorClass">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
              </p>
            </div>
          </div>

          <div class="flex min-w-0 flex-col gap-1.5">
            <label :for="`${ids}-description`" :class="labelClass">{{ WRITE.descriptionLabel }}</label>
            <input
              :id="`${ids}-description`"
              ref="lineInput"
              v-model="draft.description"
              type="text"
              autocomplete="off"
              :aria-describedby="described('description')"
              :aria-invalid="invalid('description')"
              :class="[inputClass, borderOf(problems.description.length > 0)]"
              @input="typed('description')"
            />
            <!-- The count follows the text; past 255 it is said in the failing ink, its number saying it too. -->
            <p :id="idOf('description', 'help')" :class="helpClass">
              {{ WRITE.descriptionHelp }}{{ ' ' }}<span :class="count.over ? 'font-medium text-fail-ink' : ''">{{ count.text }}</span>
            </p>
            <div v-if="problems.description.length > 0" :id="idOf('description', 'error')" class="flex flex-col gap-1">
              <p v-for="(line, at) in problems.description" :key="at" :class="errorClass">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
              </p>
            </div>
          </div>
        </div>

        <!-- What a save changes, and what it does not: no version, whatever holds the base. -->
        <div role="note" class="flex min-w-0 items-start gap-2.5 rounded-xl border border-warn-line bg-warn-tint px-[18px] py-3.5">
          <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="mt-0.5 flex-none fill-none stroke-warn-ink stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
            <circle cx="8" cy="8" r="6" />
            <path d="M8 7.3v3.4M8 5v.2" />
          </svg>
          <p class="m-0 min-w-0 max-w-[72ch] [overflow-wrap:anywhere]">{{ editing ? WRITE.editNote : WRITE.newNote }}</p>
        </div>

        <div v-if="alert !== null" ref="alertBox" role="alert" tabindex="-1" class="flex min-w-0 items-start gap-1.5 text-fail-ink">
          <svg aria-hidden="true" width="16" height="16" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ alert }}</span>
        </div>

        <!-- After a save refused because another saved meanwhile: the base as it is now, in a new tab, and the way to save
             this description over it. Beside the alert, not in it: the alert is said once, these stay to be used. -->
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
            {{ overwriting ? WRITE.saving : WRITE.saveOver }}
          </button>
        </div>

        <div class="flex min-w-0 flex-wrap items-center gap-3">
          <button
            type="submit"
            :aria-disabled="busy ? 'true' : undefined"
            class="h-10 cursor-pointer rounded-lg border border-solid border-accent bg-accent px-4 font-semibold text-surface"
          >
            {{ busy && !overwriting ? WRITE.saving : WRITE.save }}
          </button>
          <button type="button" class="h-10 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3.5 font-medium text-ink" @click="cancel">
            {{ WRITE.cancel }}
          </button>
          <p class="m-0 min-w-0 flex-[1_1_240px] text-muted [overflow-wrap:anywhere]">{{ whose }}</p>
        </div>
      </form>
    </PageState>

    <p v-if="blocked" class="m-0">
      <RouterLink to="/knowledge" class="text-ink underline">{{ WRITE.backToLibrary }}</RouterLink>
    </p>
  </div>
</template>
