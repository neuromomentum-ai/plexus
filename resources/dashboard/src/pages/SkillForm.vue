<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { get, outcomeOfSend, post, put } from '../api'
import CrumbSlash from '../components/CrumbSlash.vue'
import AlertLine from '../components/AlertLine.vue'
import KeptFields from '../components/KeptFields.vue'
import KeptFoot from '../components/KeptFoot.vue'
import KeptPage from '../components/KeptPage.vue'
import StaleRow from '../components/StaleRow.vue'
import SaveFoot from '../components/SaveFoot.vue'
import LibraryBack from '../components/LibraryBack.vue'
import WideEditor from '../components/fields/WideEditor.vue'
import { borderOf } from '../components/fields/style'
import { useKeptForm } from '../drafts/form'
import { useSaveState } from '../saveState'
import { focusFirstProblem } from '../navigation'
import { useResource } from '../resource'
import {
  announceSkill,
  editNote,
  editRefusal,
  FIELDS,
  flattenLines,
  formPlace,
  isStale,
  lineBreaksNote,
  lineCount,
  noProblems,
  refusedTools,
  saveBody,
  saveOutcome,
  SKILL_SHAPE,
  skillPageOf,
  toolChoices,
  toolsAs,
  WRITE,
  type Draft,
  type SkillField,
} from '../skills/write'
import { sentence, withoutSaid } from '../plain'
import { brokenNamed, keptName, nameRefusal, savedSentence, whoseName } from '../writing'
import type { Registry, SkillAnswer, SkillsAnswer } from '../types'
import { ariaDescribedBy, ariaInvalid, pathId } from '../components/fields/ids'
import { formLabelClass, helpClass, wrapClass } from '../style'
import FieldFaults from '../components/FieldFaults.vue'
import WarnDot from '../components/WarnDot.vue'
import InfoNote from '../components/InfoNote.vue'
import NameInput from '../components/NameInput.vue'
import DescriptionField from '../components/DescriptionField.vue'

/**
 * The form of a skill of the library: a new one at `/skills/new`, an edit at `/skills/:name/edit`. Every field is
 * sent as typed, but a description with line breaks is held flattened (each run one space) from the start. The server
 * says each problem under its field. After a refused stale save what was typed stays. Edits not saved are kept in the browser.
 */
const props = defineProps<{ name?: string }>()

const router = useRouter()
const ids = useId()
const editing = computed(() => props.name !== undefined)

const detail = useResource<SkillAnswer>(() => (props.name === undefined ? null : `skills/${encodeURIComponent(props.name)}`))
// A new skill reads the library for whether the reader may write it and whose name a save takes; an edit of a file's
// skill reads it to know whether a row written here hides under the file.
const library = useResource<SkillsAnswer>(() =>
  props.name === undefined ? 'skills' : detail.data.value?.skill.origin === 'files' ? 'skills' : null,
)
const registry = useResource<Registry>(() => 'registry')

const answer = computed(() => (editing.value ? detail.data.value : library.data.value))
const skill = computed(() => detail.data.value?.skill ?? null)
const canEdit = computed(() => answer.value?.can?.edit === true)
const refusal = computed(() => (editing.value && skill.value !== null ? editRefusal(skill.value, library.data.value?.skills ?? null) : null))
const place = computed(() =>
  formPlace({
    reads: editing.value ? [detail.state.value, library.state.value, registry.state.value] : [library.state.value, registry.state.value],
    canEdit: canEdit.value,
    refusal: refusal.value,
  }),
)
const blocked = computed(() => place.value.sentence !== null)

const problems = ref<Record<SkillField, string[]>>(noProblems())
const { alert, busy, stale, overwriting, readRefused } = useSaveState()
const empty = (): Draft => ({ name: '', description: '', instructions: '', tools: [] })
const opened = ref<Draft>(empty())
const draft = ref<Draft>(empty())
const savedAt = ref<string | null>(null)
const rowId = ref<number | null>(null)

const kept = useKeptForm<Draft>({
  place: 'skill',
  shape: SKILL_SHAPE,
  id: () => keptName(props.name),
  state: () => place.value.state,
  name: () => sentence(draft.value.name) ?? props.name ?? null,
  of: () => null,
  to: () => router.resolve(props.name === undefined ? { name: 'skill-new' } : { name: 'skill-edit', params: { name: props.name } }).fullPath,
  against: () => savedAt.value,
  opened: () => toolsAs(opened.value, draft.value),
  now: () => draft.value,
  put: (held) => (draft.value = held),
  question: WRITE.leaveQuestion,
  ids,
})

// The form starts from the skill as read, or empty for a new one; another skill's address starts it again.
watch(
  [skill, () => props.name],
  ([read]) => {
    if (editing.value && read === null) {
      return
    }

    // The line is one line: it holds a description read with line breaks flattened, so what it shows, counts and sends
    // is one text, and the form is not edited by being opened.
    const start =
      editing.value && read !== null
        ? {
            name: read.name,
            description: flattenLines(read.description),
            instructions: read.instructions,
            tools: [...new Set(read.tools.map((tool) => tool.name))],
          }
        : empty()
    opened.value = { ...start, tools: [...start.tools] }
    draft.value = { ...start, tools: [...start.tools] }
    savedAt.value = editing.value ? (read?.saved_at ?? null) : null
    rowId.value = editing.value ? (read?.id ?? null) : null
    problems.value = noProblems()
    alert.value = null
    stale.value = false
    kept.begun()
  },
  { immediate: true },
)

const choices = computed(() => {
  const read = registry.data.value
  const registered = read === null ? [] : Array.isArray(read.tool_details) ? read.tool_details : read.tools.map((name) => ({ name, description: null }))

  // A kept tool that is no longer registered has its box too, to be unticked.
  return toolChoices(registered, [...new Set([...opened.value.tools, ...draft.value.tools])])
})

const count = computed(() => lineCount(draft.value.description))
// The line is one line: a description read with line breaks loses them on a save, which is said before any.
const breaks = computed(() => (editing.value && skill.value !== null ? lineBreaksNote(skill.value.description) : null))
/** The skill's page, as the stale refusal links it, in a new tab. */
const pageHref = computed(() => (props.name === undefined ? null : router.resolve({ name: 'skill', params: { name: props.name } }).href))
const note = computed(() => (editing.value ? editNote(skill.value?.versions ?? []) : [WRITE.newNote]))
const whose = computed(() => whoseName(answer.value?.actor, 'the skill'))

const idOf = (field: SkillField, part: 'help' | 'error') => pathId(ids, `${field}-${part}`)
const described = (field: SkillField, help = true) =>
  ariaDescribedBy(help ? idOf(field, 'help') : null, problems.value[field].length > 0 ? idOf(field, 'error') : null)
/** The tools a problem of the tools names: their boxes are invalid, drawn with the failing outline. */
const refused = computed(() => new Set(refusedTools(problems.value.tools)))
/** Each box is described by what its tool does, and by the tools' problem while there is one. */
const boxDescribed = (at: number) => ariaDescribedBy(`${ids}-tool-${at}-text`, problems.value.tools.length > 0 ? idOf('tools', 'error') : null)
const invalid = (field: SkillField) => ariaInvalid(problems.value[field])

const nameInput = ref<InstanceType<typeof NameInput> | null>(null)
const lineInput = ref<InstanceType<typeof DescriptionField> | null>(null)
const textArea = ref<HTMLTextAreaElement | null>(null)
const toolSet = ref<HTMLFieldSetElement | null>(null)
const alertBox = ref<InstanceType<typeof AlertLine> | null>(null)
const wide = ref<InstanceType<typeof WideEditor> | null>(null)

/** A field typed in again loses what was said of it. */
function typed(field: SkillField): void {
  problems.value = withoutSaid(problems.value, field)
}

function focusFirst(): void {
  focusFirstProblem(FIELDS, problems.value, {
    name: () => nameInput.value,
    description: () => lineInput.value,
    instructions: () => textArea.value,
    // The first box of a tool the problem names; the first box when none can be told.
    tools: () => {
      const boxes = [...(toolSet.value?.querySelectorAll('input') ?? [])]

      return boxes.find((box) => refused.value.has(box.value)) ?? boxes[0]
    },
  }, alertBox.value?.$el ?? null)
}

/** Saves the form's text over the skill as it is now: it is read again, and its saved time is the one sent. */
async function overwrite(): Promise<void> {
  if (busy.value || props.name === undefined) {
    return
  }

  busy.value = true
  overwriting.value = true
  let read: SkillAnswer | null = null

  try {
    read = await get<SkillAnswer>(`skills/${encodeURIComponent(props.name)}`)
  } catch (error) {
    const fault = readRefused(error)
    await said(saveOutcome(fault.status, fault.body, true, false))

    return
  }

  overwriting.value = false
  busy.value = false
  savedAt.value = read.skill.saved_at
  rowId.value = read.skill.id
  await submit(true)
}

/** What a refused save says: under the fields and in the alert, the focus on the first. */
async function said(outcome: ReturnType<typeof saveOutcome>): Promise<void> {
  problems.value = outcome.fields
  alert.value = outcome.alert
  await nextTick()
  focusFirst()
}

async function submit(over = false): Promise<void> {
  if (busy.value) {
    return
  }

  problems.value = noProblems()

  const refused = editing.value ? null : nameRefusal(draft.value.name)

  if (refused !== null) {
    alert.value = null
    problems.value = { ...noProblems(), name: [refused] }
    await nextTick()
    focusFirst()

    return
  }

  // Half of a character is refused here, in the server's own sentence under its field, which for a name is the rule of names:
  // nothing is sent, and what an earlier answer said (the stale refusal, with its two ways) is still true, so it stands. An
  // edit sends no name.
  const { name, description, instructions } = draft.value
  const broken = brokenNamed({ name: editing.value ? '' : name, description, instructions })

  if (Object.values(broken).some((lines) => lines.length > 0)) {
    problems.value = { ...noProblems(), ...broken }
    await nextTick()
    focusFirst()

    return
  }

  alert.value = null

  busy.value = true
  overwriting.value = over
  const sent = kept.sending()
  const body = saveBody(draft.value, editing.value ? { savedAt: savedAt.value, id: rowId.value } : null)
  const success = editing.value ? 200 : 201
  const outcome = await outcomeOfSend(
    () => (editing.value ? put<SkillAnswer>(`skills/${encodeURIComponent(props.name ?? '')}`, body) : post<SkillAnswer>('skills', body)),
    (status, answer) => {
      // The link and the button stand after the stale refusal and only it: any other refusal takes them away.
      if (status !== success) {
        stale.value = isStale(status, answer, editing.value)
      }

      return saveOutcome(status, answer, editing.value)
    },
    success,
  )

  busy.value = false
  overwriting.value = false

  if (outcome.go !== null) {
    kept.saved(sent)
    stale.value = false
    announceSkill(`skill:${outcome.go}`, savedSentence(outcome.go))
    await router.push({ name: 'skill', params: { name: outcome.go } })

    return
  }

  await said(outcome)
}

function cancel(): void {
  void router.push(editing.value ? { name: 'skill', params: { name: props.name } } : { name: 'skills' })
}

</script>

<template>
  <!-- The form keeps to the 880 px measure from the frame's left edge, as the library keeps to its own. -->
  <div class="flex w-full max-w-[880px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/skills" class="text-muted no-underline">Skills</RouterLink>
        <CrumbSlash />
        <template v-if="name !== undefined">
          <!-- A skill named `new` has no page (its address is this form's): its name stands as text. -->
          <RouterLink v-if="skillPageOf(name)" :to="skillPageOf(name)!" class="font-mono text-[13px] text-muted no-underline" :class="wrapClass">{{ name }}</RouterLink>
          <span v-else class="font-mono text-[13px] text-muted" :class="wrapClass">{{ name }}</span>
          <CrumbSlash />
        </template>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8">{{ editing ? WRITE.editHeading : WRITE.newHeading }}</h1>
    </div>

    <KeptPage :form="kept" :state="place.state" :missing="place.sentence" :forbidden="place.sentence">
      <form v-if="!kept.alone.value" :key="kept.drawn.value" class="m-0 min-w-0" novalidate @submit.prevent="submit()">
        <KeptFields :form="kept">
          <div class="flex min-w-0 flex-col gap-5 rounded-xl border border-line bg-surface px-6 py-5 max-sm:px-4">
            <NameInput ref="nameInput" v-model="draft.name" :ids="ids" :editing="editing" :name="name" :faults="problems.name" :words="WRITE" @typed="typed('name')" />

            <DescriptionField
              ref="lineInput"
              v-model="draft.description"
              :ids="ids"
              :words="WRITE"
              :count="count"
              :faults="problems.description"
              required
              :after="breaks === null ? null : `${ids}-breaks`"
              @typed="typed('description')"
            >
              <p v-if="breaks !== null" :id="`${ids}-breaks`" class="m-0 flex min-w-0 items-start gap-1.5 text-warn-ink">
                <WarnDot class="mt-[3px] flex-none" />
                <span :class="wrapClass">{{ breaks }}</span>
              </p>
            </DescriptionField>

            <div class="flex min-w-0 flex-col gap-1.5">
              <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <label :for="`${ids}-instructions`" :class="[formLabelClass, 'flex-[1_1_200px]']">{{ WRITE.instructionsLabel }}</label>
                <!-- Named by its visible words first, then by the field: "Open wide, Instructions". -->
                <button
                  type="button"
                  :aria-label="`Open wide, ${WRITE.instructionsLabel}`"
                  class="h-[30px] flex-none cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 text-[13px] font-medium text-ink"
                  @click="wide?.open()"
                >
                  Open wide
                </button>
              </div>
              <!-- Tall, and kept as typed: nothing is trimmed, and Tab leaves it. -->
              <textarea
                :id="`${ids}-instructions`"
                ref="textArea"
                v-model="draft.instructions"
                rows="13"
                aria-required="true"
                :aria-describedby="described('instructions')"
                :aria-invalid="invalid('instructions')"
                :class="['box-border block w-full min-w-0 resize-y rounded-lg border border-solid bg-surface px-3 py-2.5 leading-[22px] text-ink', borderOf(problems.instructions.length > 0)]"
                @input="typed('instructions')"
              ></textarea>
              <p :id="idOf('instructions', 'help')" :class="helpClass">{{ WRITE.instructionsHelp }}</p>
              <FieldFaults :id="idOf('instructions', 'error')" :lines="problems.instructions" />
              <WideEditor
                ref="wide"
                :heading="WRITE.instructionsLabel"
                :help="WRITE.instructionsHelp"
                :changed="null"
                :error="problems.instructions[0] ?? null"
                :text="draft.instructions"
                @input="(text: string) => { draft.instructions = text; typed('instructions') }"
              />
            </div>

            <fieldset ref="toolSet" class="m-0 flex min-w-0 flex-col gap-2 border-0 p-0" :aria-describedby="described('tools')">
              <legend class="mb-1 p-0 font-semibold">{{ WRITE.toolsLegend }}</legend>
              <!-- Each tool is a target of at least 44 px; the box is named by the tool, and described by what it does. -->
              <label
                v-for="(tool, at) in choices"
                :key="tool.name"
                class="box-border flex min-h-11 min-w-0 cursor-pointer items-start gap-2.5 rounded-lg border border-solid px-3 py-2.5"
                :class="refused.has(tool.name) ? 'border-fail' : 'border-line'"
              >
                <input
                  v-model="draft.tools"
                  type="checkbox"
                  :value="tool.name"
                  :aria-labelledby="`${ids}-tool-${at}`"
                  :aria-describedby="boxDescribed(at)"
                  :aria-invalid="refused.has(tool.name) ? 'true' : undefined"
                  class="m-0 mt-px size-[18px] flex-none cursor-pointer accent-ink"
                  @change="typed('tools')"
                />
                <span class="flex min-w-0 flex-col gap-0.5">
                  <span :id="`${ids}-tool-${at}`" class="font-mono text-[13px] font-medium [overflow-wrap:anywhere]">{{ tool.name }}</span>
                  <span :id="`${ids}-tool-${at}-text`" class="whitespace-pre-wrap [overflow-wrap:anywhere]" :class="tool.missing ? 'text-warn-ink' : 'text-muted'">{{ tool.text }}</span>
                </span>
              </label>
              <p :id="idOf('tools', 'help')" :class="helpClass">{{ choices.length === 0 ? WRITE.noTool : WRITE.toolsHelp }}</p>
              <FieldFaults :id="idOf('tools', 'error')" :lines="problems.tools" />
            </fieldset>
          </div>

          <!-- What a save changes, and what it does not: no version, whatever holds the skill. -->
          <InfoNote>{{ note.join(' ') }}</InfoNote>

          <AlertLine v-if="alert !== null" ref="alertBox">{{ alert }}</AlertLine>

          <!-- After a save refused because another saved meanwhile: the skill as it is now, in a new tab, and the way to save
               this text over it. Beside the alert, not in it: the alert is said once, these stay to be used. -->
          <StaleRow v-if="stale" :href="pageHref" :busy="busy" :overwriting="overwriting" :words="WRITE" @overwrite="overwrite" />

          <template #foot>
            <SaveFoot :off="kept.waits.value" :busy="busy" :overwriting="overwriting" :whose="whose" :words="WRITE" @cancel="kept.cancel(cancel)">
              <KeptFoot :form="kept" />
            </SaveFoot>
          </template>
        </KeptFields>
      </form>
    </KeptPage>

    <LibraryBack v-if="blocked" to="/skills" :text="WRITE.backToLibrary" />
  </div>
</template>
