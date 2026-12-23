<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { get, post, put } from '../api'
import CrumbSlash from '../components/CrumbSlash.vue'
import AlertLine from '../components/AlertLine.vue'
import KeptFields from '../components/KeptFields.vue'
import KeptFoot from '../components/KeptFoot.vue'
import KeptPage from '../components/KeptPage.vue'
import StaleRow from '../components/StaleRow.vue'
import SaveFoot from '../components/SaveFoot.vue'
import { useKeptForm } from '../drafts/form'
import { useSaveState } from '../saveState'
import { focusFirstProblem } from '../navigation'
import { useResource } from '../resource'
import { announceSkill, flattenLines } from '../skills/write'
import { basePageRoute } from '../knowledge/library'
import {
  BASE_SHAPE,
  baseBody,
  brokenFields,
  descriptionCount,
  formPlace,
  NOT_HERE,
  saveFailure,
  saveOutcome,
  WRITE,
} from '../knowledge/write'
import { sentence, withoutSaid } from '../plain'
import { hasPage, keptName, nameRefusal, savedSentence, whoseName } from '../writing'
import type { BaseAnswer, KnowledgeAnswer, WriteAnswer } from '../types'
import { wrapClass } from '../style'
import InfoNote from '../components/InfoNote.vue'
import NameInput from '../components/NameInput.vue'
import LibraryBack from '../components/LibraryBack.vue'
import DescriptionField from '../components/DescriptionField.vue'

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

const nameInput = ref<InstanceType<typeof NameInput> | null>(null)
const lineInput = ref<InstanceType<typeof DescriptionField> | null>(null)
const alertBox = ref<InstanceType<typeof AlertLine> | null>(null)

/** A field typed in again loses what was said of it. */
function typed(field: Field): void {
  problems.value = withoutSaid(problems.value, field)
}

function focusFirst(): void {
  focusFirstProblem(FIELDS, problems.value, { name: () => nameInput.value, description: () => lineInput.value }, alertBox.value?.$el ?? null)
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
    await said(saveOutcome(fault.status, fault.body, 'description'))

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
  const sent = kept.sending()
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
  settled(outcome.stale)

  if (outcome.saved) {
    const name = sentence(saved?.written?.name) ?? (editing.value ? (props.name ?? '') : draft.value.name)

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
  <!-- The form keeps to the skill form's measure (880 px) from the frame's left edge, as the library keeps to its own. -->
  <div class="flex w-full max-w-[880px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/knowledge" class="text-muted no-underline">Knowledge</RouterLink>
        <CrumbSlash />
        <template v-if="name !== undefined">
          <!-- A base named `new` has no page (its address is the form's): its name stands as text. -->
          <RouterLink v-if="hasPage(name)" :to="basePageRoute(name)" class="font-mono text-[13px] text-muted no-underline" :class="wrapClass">{{ name }}</RouterLink>
          <span v-else class="font-mono text-[13px] text-muted" :class="wrapClass">{{ name }}</span>
          <CrumbSlash />
        </template>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8">{{ editing ? WRITE.editHeading : WRITE.newBase }}</h1>
    </div>

    <KeptPage :form="kept" :state="place.state" :missing="place.sentence" :forbidden="place.sentence">
      <form v-if="!kept.alone.value" :key="kept.drawn.value" class="m-0 min-w-0" novalidate @submit.prevent="submit()">
        <KeptFields :form="kept">
          <div class="flex min-w-0 flex-col gap-5 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4">
            <NameInput ref="nameInput" v-model="draft.name" :ids="ids" :editing="editing" :name="name" :faults="problems.name" :words="WRITE" @typed="typed('name')" />

            <DescriptionField ref="lineInput" v-model="draft.description" :ids="ids" :words="WRITE" :count="count" :faults="problems.description" @typed="typed('description')" />
          </div>

          <!-- What a save changes, and what it does not: no version, whatever holds the base. -->
          <InfoNote>{{ editing ? WRITE.editNote : WRITE.newNote }}</InfoNote>

          <AlertLine v-if="alert !== null" ref="alertBox">{{ alert }}</AlertLine>

          <!-- After a save refused because another saved meanwhile: the base as it is now, in a new tab, and the way to save
               this description over it. Beside the alert, not in it: the alert is said once, these stay to be used. -->
          <StaleRow v-if="stale" :href="pageHref" :busy="busy" :overwriting="overwriting" :words="WRITE" @overwrite="overwrite" />

          <template #foot>
            <SaveFoot :off="kept.waits.value" :busy="busy" :overwriting="overwriting" :whose="whose" :words="WRITE" @cancel="kept.cancel(cancel)">
              <KeptFoot :form="kept" />
            </SaveFoot>
          </template>
        </KeptFields>
      </form>
    </KeptPage>

    <LibraryBack v-if="blocked" to="/knowledge" :text="WRITE.backToLibrary" />
  </div>
</template>
