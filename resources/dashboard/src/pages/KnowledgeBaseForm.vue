<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { get, post, put } from '../api'
import CrumbSlash from '../components/CrumbSlash.vue'
import HeadedPanel from '../components/HeadedPanel.vue'
import HoldersPanel from '../components/HoldersPanel.vue'
import WritingForm from '../components/WritingForm.vue'
import { useKeptForm } from '../drafts/form'
import { useSaveState } from '../saveState'
import { focusFirstProblem } from '../navigation'
import { useResource } from '../resource'
import { announceSkill, flattenLines } from '../skills/write'
import { BASE_HOLDERS, BASE_PAGE, basePageRoute, documentsWords, NO_DOCUMENT } from '../knowledge/library'
import {
  BASE_SHAPE,
  baseBody,
  descriptionCount,
  formPlace,
  NOT_HERE,
  saveOutcome,
  sendSave,
  WRITE,
} from '../knowledge/write'
import { sentence, withoutSaid } from '../plain'
import { brokenNamed, hasPage, keptName, nameRefusal, savedSentence, whoseName } from '../writing'
import type { BaseAnswer, KnowledgeAnswer, WriteAnswer } from '../types'
import NameInput from '../components/NameInput.vue'
import DescriptionField from '../components/DescriptionField.vue'
import NameCrumb from '../components/NameCrumb.vue'

/**
 * The form of a new base at `/knowledge/new`, and of a base's description at `/knowledge/:name/edit`. The server says each
 * problem under its field. After a refused stale save what was typed stays and the base as it is now is offered in a new
 * tab. Edits not saved are kept in the browser.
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
const { alert, busy, stale, overwriting, readRefused, settled } = useSaveState()
const opened = ref({ name: '', description: '' })
const draft = ref({ name: '', description: '' })
const stamp = ref<number | null>(null)
const baseId = ref<number | null>(null)

const kept = useKeptForm<typeof draft.value>({
  place: 'knowledge-base',
  shape: BASE_SHAPE,
  id: () => keptName(props.name),
  state: () => place.value.state,
  name: () => sentence(draft.value.name) ?? props.name ?? null,
  of: () => null,
  to: () => router.resolve(props.name === undefined ? { name: 'knowledge-new' } : { name: 'knowledge-edit', params: { name: props.name } }).fullPath,
  against: () => stamp.value,
  opened: () => opened.value,
  now: () => draft.value,
  put: (held) => (draft.value = held),
  question: WRITE.leaveQuestion,
  ids,
})

// The form starts from the base as read, or empty for a new one; another base's address starts it again.
watch(
  [base, () => props.name],
  ([read]) => {
    if (editing.value && read === null) {
      return
    }

    // The line is one line: it holds a description read with line breaks flattened, so what it shows, counts and sends is
    // one text, and the form is not edited by being opened.
    const start = editing.value && read !== null ? { name: read.name, description: flattenLines(read.description ?? '') } : { name: '', description: '' }
    opened.value = { ...start }
    draft.value = { ...start }
    stamp.value = editing.value ? (read?.stamp ?? null) : null
    baseId.value = editing.value ? (read?.id ?? null) : null
    problems.value = none()
    alert.value = null
    stale.value = false
    kept.begun()
  },
  { immediate: true },
)

const count = computed(() => descriptionCount(draft.value.description))
/** The base's page, as the stale refusal links it, in a new tab. */
const pageHref = computed(() => (props.name === undefined || !hasPage(props.name) ? null : router.resolve(basePageRoute(props.name)).href))
const whose = computed(() => whoseName(answer.value?.actor, 'it'))
/** What stands beside an edited base's form under its note: its documents and the versions that hold it. */
const column = computed(() => {
  const shown = editing.value ? base.value : null

  return shown === null ? null : { documents: shown.documents === 0 ? NO_DOCUMENT : documentsWords(shown.documents, shown.bytes), holders: shown.versions }
})

const nameInput = ref<InstanceType<typeof NameInput> | null>(null)
const lineInput = ref<InstanceType<typeof DescriptionField> | null>(null)
const writing = ref<InstanceType<typeof WritingForm> | null>(null)

/** A field typed in again loses what was said of it. */
function typed(field: Field): void {
  problems.value = withoutSaid(problems.value, field)
}

function focusFirst(): void {
  focusFirstProblem(FIELDS, problems.value, { name: () => nameInput.value, description: () => lineInput.value }, writing.value?.alertElement() ?? null)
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
    const fault = readRefused(error)
    await said(saveOutcome(fault.status, fault.body, 'description', false))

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

  // Half of a character is refused here, in the server's own sentence under its field, which for a name is the rule of names:
  // nothing is sent, and what an earlier answer said (the stale refusal, with its two ways) is still true, so it stands. An
  // edit sends no name.
  const broken = brokenNamed({ name: editing.value ? '' : draft.value.name, description: draft.value.description })

  if (broken.name.length > 0 || broken.description.length > 0) {
    problems.value = broken
    await nextTick()
    focusFirst()

    return
  }

  alert.value = null

  busy.value = true
  overwriting.value = over
  const sent = kept.sending()
  const body = baseBody(draft.value, editing.value ? { stamp: stamp.value, id: baseId.value } : null)
  const what = editing.value ? 'description' : 'base'
  const outcome = await sendSave(() => (editing.value ? put<WriteAnswer>(`knowledge/${encodeURIComponent(props.name ?? '')}`, body) : post<WriteAnswer>('knowledge', body)), what)

  // The link and the button stand after the stale refusal and only it: any other answer takes them away.
  settled(outcome.stale)

  if (outcome.saved) {
    const name = sentence(outcome.answer?.written?.name) ?? (editing.value ? (props.name ?? '') : draft.value.name)

    kept.saved(sent)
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

</script>

<template>
  <WritingForm
    ref="writing"
    :kept="kept"
    :place="place"
    :heading="editing ? WRITE.editHeading : WRITE.newBase"
    :note="editing ? WRITE.editNote : WRITE.newNote"
    :alert="alert"
    :stale="stale"
    :page-href="pageHref"
    :busy="busy"
    :overwriting="overwriting"
    :whose="whose"
    :save-words="WRITE"
    :stale-words="WRITE"
    :back="blocked ? { to: '/knowledge', text: WRITE.backToLibrary } : null"
    @submit="submit()"
    @overwrite="overwrite"
    @cancel="kept.cancel(cancel)"
  >
    <template #crumbs>
      <RouterLink to="/knowledge" class="text-muted no-underline">Knowledge</RouterLink>
      <CrumbSlash />
      <template v-if="name !== undefined">
        <NameCrumb :name="name" :to="hasPage(name) ? basePageRoute(name) : null" />
        <CrumbSlash />
      </template>
    </template>
    <template v-if="column" #side>
      <HeadedPanel :id="`${ids}-documents`" :heading="BASE_PAGE.documents">
        <p class="m-0 px-6 py-4">{{ column.documents }}</p>
      </HeadedPanel>
      <HoldersPanel :id="`${ids}-held`" v-bind="BASE_HOLDERS" :holders="column.holders" />
    </template>

    <NameInput ref="nameInput" v-model="draft.name" :ids="ids" :editing="editing" :name="name" :faults="problems.name" :words="WRITE" @typed="typed('name')" />

    <DescriptionField ref="lineInput" v-model="draft.description" :ids="ids" :words="WRITE" :count="count" :faults="problems.description" @typed="typed('description')" />
  </WritingForm>
</template>
