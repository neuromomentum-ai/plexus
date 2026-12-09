<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ApiError, get, post, put } from '../api'
import PageState from '../components/PageState.vue'
import WideEditor from '../components/fields/WideEditor.vue'
import { borderOf, errorClass } from '../components/fields/style'
import { useLeaving } from '../leaving'
import { useResource } from '../resource'
import {
  announceSkill,
  editNote,
  editRefusal,
  FIELDS,
  flattenLines,
  formPlace,
  isEdited,
  isStale,
  leaveSkillQuestion,
  lineBreaksNote,
  lineCount,
  nameRefusal,
  refusedTools,
  saveBody,
  savedSentence,
  saveOutcome,
  skillPageOf,
  toolChoices,
  whoseName,
  WRITE,
  type Draft,
  type SkillField,
} from '../skills/write'
import type { Registry, SkillAnswer, SkillsAnswer } from '../types'

/**
 * The form of a skill of the library, as S3 draws it: a new one at `/skills/new` (no `name`), an edit at
 * `/skills/:name/edit`. Every field is sent as typed, but for a description read with line breaks, which the one-line
 * field holds flattened (each run of breaks one space) from the start; the server holds the rules and says each problem,
 * which is said under its field. An edit sends the time the page read the skill, so a save after another's is refused
 * and what was typed stays: the form then offers the skill as it is now, in a new tab, and to save the text over it.
 * Leaving with edits not saved asks first, on a link, the browser's back and closing the tab.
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

const none = (): Record<SkillField, string[]> => ({ name: [], description: [], instructions: [], tools: [] })
const problems = ref<Record<SkillField, string[]>>(none())
const alert = ref<string | null>(null)
const busy = ref(false)
// After a save refused because another saved meanwhile: the way to read the skill now, and to save over it.
const stale = ref(false)
const overwriting = ref(false)
// The form goes on to the skill it saved: leaving then asks nothing.
let own = false

const empty = (): Draft => ({ name: '', description: '', instructions: '', tools: [] })
const opened = ref<Draft>(empty())
const draft = ref<Draft>(empty())
const savedAt = ref<string | null>(null)
const rowId = ref<number | null>(null)

// An edit's form starts from the skill as read; another skill's address starts it again.
watch(
  skill,
  (read) => {
    if (read === null || !editing.value) {
      return
    }

    // The line is one line: it holds a description read with line breaks flattened, so what it shows, counts and sends
    // is one text, and the form is not edited by being opened.
    const start = {
      name: read.name,
      description: flattenLines(read.description),
      instructions: read.instructions,
      tools: [...new Set(read.tools.map((tool) => tool.name))],
    }
    opened.value = { ...start, tools: [...start.tools] }
    draft.value = { ...start, tools: [...start.tools] }
    savedAt.value = read.saved_at
    rowId.value = read.id
    problems.value = none()
    alert.value = null
    stale.value = false
  },
  { immediate: true },
)

const choices = computed(() => {
  const read = registry.data.value
  const registered = read === null ? [] : Array.isArray(read.tool_details) ? read.tool_details : read.tools.map((name) => ({ name, description: null }))

  return toolChoices(registered, opened.value.tools)
})

const count = computed(() => lineCount(draft.value.description))
// The line is one line: a description read with line breaks loses them on a save, which is said before any.
const breaks = computed(() => (editing.value && skill.value !== null ? lineBreaksNote(skill.value.description) : null))
/** The skill's page, as the stale refusal links it, in a new tab. */
const pageHref = computed(() => (props.name === undefined ? null : router.resolve({ name: 'skill', params: { name: props.name } }).href))
const lineDescribed = computed(() => [described('description'), breaks.value === null ? '' : `${ids}-breaks`].filter((part) => part).join(' '))
const note = computed(() => (editing.value ? editNote(skill.value?.versions ?? []) : [WRITE.newNote]))
const whose = computed(() => whoseName(answer.value?.actor))

const idOf = (field: SkillField, part: 'help' | 'error') => `${ids}-${field}-${part}`
const described = (field: SkillField, help = true) =>
  [help ? idOf(field, 'help') : '', problems.value[field].length > 0 ? idOf(field, 'error') : ''].filter((part) => part !== '').join(' ') || undefined
/** The tools a problem of the tools names: their boxes are invalid, drawn with the failing outline. */
const refused = computed(() => new Set(refusedTools(problems.value.tools)))
/** Each box is described by what its tool does, and by the tools' problem while there is one. */
const boxDescribed = (at: number) => [`${ids}-tool-${at}-text`, problems.value.tools.length > 0 ? idOf('tools', 'error') : ''].filter((part) => part !== '').join(' ')
const invalid = (field: SkillField) => (problems.value[field].length > 0 ? 'true' : undefined)

const nameInput = ref<HTMLInputElement | null>(null)
const lineInput = ref<HTMLInputElement | null>(null)
const textArea = ref<HTMLTextAreaElement | null>(null)
const toolSet = ref<HTMLFieldSetElement | null>(null)
const alertBox = ref<HTMLElement | null>(null)
const wide = ref<InstanceType<typeof WideEditor> | null>(null)

/** A field typed in again loses what was said of it. */
function typed(field: SkillField): void {
  if (problems.value[field].length > 0) {
    problems.value = { ...problems.value, [field]: [] }
  }
}

function focusFirst(): void {
  const first = FIELDS.find((field) => problems.value[field].length > 0)
  const targets: Record<SkillField, () => HTMLElement | null | undefined> = {
    name: () => nameInput.value,
    description: () => lineInput.value,
    instructions: () => textArea.value,
    // The first box of a tool the problem names; the first box when none can be told.
    tools: () => {
      const boxes = [...(toolSet.value?.querySelectorAll('input') ?? [])]

      return boxes.find((box) => refused.value.has(box.value)) ?? boxes[0]
    },
  }

  ;(first === undefined ? alertBox.value : targets[first]())?.focus()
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
    busy.value = false
    overwriting.value = false
    if (error instanceof ApiError && error.status === 404) {
      stale.value = false
    }
    await said(error instanceof ApiError ? saveOutcome(error.status, error.body, true) : saveOutcome(0, null, true))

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

  problems.value = none()
  alert.value = null

  const refused = editing.value ? null : nameRefusal(draft.value.name)

  if (refused !== null) {
    problems.value = { ...none(), name: [refused] }
    await nextTick()
    focusFirst()

    return
  }

  busy.value = true
  overwriting.value = over
  const body = saveBody(draft.value, editing.value ? { savedAt: savedAt.value, id: rowId.value } : null)
  let outcome: ReturnType<typeof saveOutcome>

  try {
    const saved = editing.value ? await put<SkillAnswer>(`skills/${encodeURIComponent(props.name ?? '')}`, body) : await post<SkillAnswer>('skills', body)
    outcome = saveOutcome(editing.value ? 200 : 201, saved, editing.value)
  } catch (error) {
    outcome = error instanceof ApiError ? saveOutcome(error.status, error.body, editing.value) : saveOutcome(0, null, editing.value)
    // The link and the button stand after the stale refusal and only it: any other answer takes them away.
    stale.value = error instanceof ApiError && isStale(error.status, error.body, editing.value)
  }

  busy.value = false
  overwriting.value = false

  if (outcome.go !== null) {
    own = true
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

useLeaving(() => leaveSkillQuestion({ edited: isEdited(opened.value, draft.value), own }))

const labelClass = 'font-semibold'
const helpClass = 'm-0 min-w-0 text-muted [overflow-wrap:anywhere]'
const inputClass = 'box-border h-10 w-full min-w-0 rounded-lg border border-solid bg-surface px-3 text-ink'
</script>

<template>
  <!-- The form keeps to S3's measure (880 px) from the frame's left edge, as the library keeps to its own. -->
  <div class="flex w-full max-w-[880px] min-w-0 flex-col gap-5">
    <div class="flex flex-col gap-1.5">
      <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
        <RouterLink to="/skills" class="text-muted no-underline">Skills</RouterLink>
        <span aria-hidden="true" class="text-line-strong">/</span>
        <template v-if="name !== undefined">
          <!-- A skill named `new` has no page (its address is this form's): its name stands as text. -->
          <RouterLink v-if="skillPageOf(name)" :to="skillPageOf(name)!" class="min-w-0 font-mono text-[13px] text-muted no-underline [overflow-wrap:anywhere]">{{ name }}</RouterLink>
          <span v-else class="min-w-0 font-mono text-[13px] text-muted [overflow-wrap:anywhere]">{{ name }}</span>
          <span aria-hidden="true" class="text-line-strong">/</span>
        </template>
      </nav>
      <h1 class="m-0 text-2xl font-bold leading-8">{{ editing ? WRITE.editHeading : WRITE.newHeading }}</h1>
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
              aria-required="true"
              autocomplete="off"
              :aria-describedby="lineDescribed"
              :aria-invalid="invalid('description')"
              :class="[inputClass, borderOf(problems.description.length > 0)]"
              @input="typed('description')"
            />
            <!-- The count follows the text; past 1024 it is said in the failing ink, its number saying it too. -->
            <p :id="idOf('description', 'help')" :class="helpClass">
              {{ WRITE.descriptionHelp }}{{ ' ' }}<span :class="count.over ? 'font-medium text-fail-ink' : ''">{{ count.text }}</span>
            </p>
            <p v-if="breaks !== null" :id="`${ids}-breaks`" class="m-0 flex min-w-0 items-start gap-1.5 text-warn-ink">
              <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-[3px] flex-none"><circle cx="7" cy="7" r="3.5" class="fill-warn" /></svg>
              <span class="min-w-0 [overflow-wrap:anywhere]">{{ breaks }}</span>
            </p>
            <div v-if="problems.description.length > 0" :id="idOf('description', 'error')" class="flex flex-col gap-1">
              <p v-for="(line, at) in problems.description" :key="at" :class="errorClass">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
              </p>
            </div>
          </div>

          <div class="flex min-w-0 flex-col gap-1.5">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
              <label :for="`${ids}-instructions`" :class="[labelClass, 'flex-[1_1_200px]']">{{ WRITE.instructionsLabel }}</label>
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
            <div v-if="problems.instructions.length > 0" :id="idOf('instructions', 'error')" class="flex flex-col gap-1">
              <p v-for="(line, at) in problems.instructions" :key="at" :class="errorClass">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
              </p>
            </div>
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
            <div v-if="problems.tools.length > 0" :id="idOf('tools', 'error')" class="flex flex-col gap-1">
              <p v-for="(line, at) in problems.tools" :key="at" :class="errorClass">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
                <span class="min-w-0 [overflow-wrap:anywhere]">{{ line }}</span>
              </p>
            </div>
          </fieldset>
        </div>

        <!-- What a save changes, and what it does not: no version, whatever holds the skill. -->
        <div role="note" class="flex min-w-0 items-start gap-2.5 rounded-xl border border-warn-line bg-warn-tint px-[18px] py-3.5">
          <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" class="mt-0.5 flex-none fill-none stroke-warn-ink stroke-[1.5] [stroke-linecap:round] [stroke-linejoin:round]">
            <circle cx="8" cy="8" r="6" />
            <path d="M8 7.3v3.4M8 5v.2" />
          </svg>
          <p class="m-0 min-w-0 max-w-[72ch] [overflow-wrap:anywhere]">{{ note.join(' ') }}</p>
        </div>

        <div v-if="alert !== null" ref="alertBox" role="alert" tabindex="-1" class="flex min-w-0 items-start gap-1.5 text-fail-ink">
          <svg aria-hidden="true" width="16" height="16" viewBox="0 0 14 14" class="mt-0.5 flex-none fill-none stroke-current stroke-2 [stroke-linecap:round]"><path d="M7 2.5v5M7 10.5v.5" /></svg>
          <span class="min-w-0 [overflow-wrap:anywhere]">{{ alert }}</span>
        </div>

        <!-- After a save refused because another saved meanwhile: the skill as it is now, in a new tab, and the way to save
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
      <RouterLink to="/skills" class="text-ink underline">{{ WRITE.backToLibrary }}</RouterLink>
    </p>
  </div>
</template>
