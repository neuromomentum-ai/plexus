<script setup lang="ts">
import { borderedOffClass, borderedOnClass } from './fields/style'
import { computed, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import ActivateVersion from './ActivateVersion.vue'
import EvaluateVersion from './EvaluateVersion.vue'
import RunNow from './RunNow.vue'
import { get } from '../api'
import { FLOW_UNREAD } from '../runNow'
import { activateReason, useActivate } from '../versions/activate'
import { draftEditsReason } from '../versions/documents'
import { type DraftKind, DRAFTS, offeredDrafts, useDraft } from '../versions/draft'
import { editsReason } from '../evaluations/evaluate'
import { VERSION_STATE } from '../evaluations/names'
import type { Callers, RunNowRead, VersionDetail } from '../types'
import { canvasPlace, evaluationPlace } from '../navigation'
import { versionButtonClass, endRowClass } from '../style'

/**
 * The canvas's actions on the version it shows: Run, Evaluate, Activate, the buttons that draft it anew, the status line
 * above them and their dialogs. The default slot is what saving draws, placed last in the group.
 */
const props = defineProps<{
  slug: string
  /** The address's number: what is said is taken back when it changes. */
  number: string
  version: VersionDetail | null
  flowName: string
  /** The versions of other flows that call this one, as the list was read; null while it is not. */
  callers: Callers | null
  isEdited: boolean
  mayEdit: boolean
  /** What a save says, or what the page says on arriving at a version a save or a draft made; '' for nothing. */
  said: string
  saidFailing: boolean
  /** The version a save answered when it is not the one shown, or null. */
  otherAnswer: number | null
  /**
   * Reads the list, the version and the flow again; whether the list and the version came back. By the time it answers the
   * page's data are set and this component's props drawn from them: Activate's `read()` and the draft's `offered()` read
   * these props after it.
   */
  readAgain: () => Promise<boolean>
  /** Reads the list again: before going to a version a draft made. */
  readList: () => Promise<unknown>
  /** The kind of the flow's trigger and who a run is credited to, as the window of a run says them. */
  flowKind: string | null
  actor: string | null
}>()
const emit = defineEmits<{ asked: [run: number, of: { id: number; number: number }] }>()
const router = useRouter()

// Run is for one who may run, on every version this application can run, and as inert as Evaluate while edits are not saved.
const mayRun = computed(() => props.version?.can.run === true && props.version.readable)

const runDialog = ref<InstanceType<typeof RunNow> | null>(null)
const runButton = ref<HTMLButtonElement | null>(null)
const runUnread = ref(false)
const alertClass = 'm-0 min-w-0 break-words text-[13px] text-fail-ink'
let readingRun = false
/** Whether the graph was edited since the press: the version shown is then no longer what was pressed for. */
let editedSince = false
/** The version whose window is open. */
let asking = { id: 0, number: 0 }

/** A press reads the page's data and what the version's run would meet, both anew: which version is active may have moved. */
async function askToRun(): Promise<void> {
  const pressed = props.version

  if (pressed === null || props.isEdited || readingRun) {
    return
  }

  readingRun = true
  editedSince = false
  runUnread.value = false

  try {
    await openRun(pressed)
  } finally {
    readingRun = false
  }
}

async function openRun(pressed: VersionDetail): Promise<void> {
  let read: RunNowRead | null = null

  try {
    const [came, answer] = await Promise.all([props.readAgain(), get<RunNowRead>(`versions/${pressed.id}/run`)])
    read = came ? answer : null
  } catch {
    // Said below, as a read of the page that did not come back is.
  }

  const shown = props.version

  if (shown?.id !== pressed.id || props.isEdited || editedSince) {
    return
  }

  if (read === null) {
    runUnread.value = true

    return
  }

  asking = shown
  await runDialog.value?.open(read, props.flowKind, props.actor, { state: shown.state })
}

/** The page stays, so the window that closed gives the focus back to its button. */
function wasAsked(run: number): void {
  if (props.version?.id === asking.id) {
    runButton.value?.focus()
  }

  emit('asked', run, asking)
}

// Evaluate is for one who may evaluate, on every version this application can run, the active one included. Like
// Activate it is never `disabled`: while edits are not saved it is inert, since what would be evaluated is the stored
// version. Every other reason is the server's, said in the dialog once it has read the estimate.
const mayEvaluate = computed(() => props.version?.can.evaluate === true && props.version.readable)
const evaluateDialog = ref<InstanceType<typeof EvaluateVersion> | null>(null)

function evaluateNow(): void {
  const shown = props.version

  if (shown === null || props.isEdited) {
    return
  }

  void evaluateDialog.value?.open({ version: { id: shown.id, number: shown.number }, flow: props.slug })
}

function wasStarted(id: number): void {
  void router.push(evaluationPlace(id))
}

// Activate is for one who may activate, whether or not they may edit, and not on the version that answers now. The
// button is never `disabled`, as "Save as version N" is not: its reason is its own line, which it is described by.
const mayActivate = computed(() => props.version?.can.activate === true && props.version.state !== VERSION_STATE.active)
const activateWhy = computed(() => (props.version === null ? null : activateReason(props.version, props.isEdited)))
const activateReasonId = useId()
// Run, Evaluate and Activate stand in one group. While edits are not saved the group says so once, before its buttons, and
// each is described by it; else Activate's own reason (the version's) stands before Activate, and only Activate is.
const editsWhy = computed(() => editsReason(props.isEdited, { run: mayRun.value, evaluate: mayEvaluate.value, activate: mayActivate.value }))
const editsReasonId = useId()
const ownWhy = computed(() => (mayActivate.value && !props.isEdited ? (props.version?.why_not_activatable ?? null) : null))
const activateDialog = ref<InstanceType<typeof ActivateVersion> | null>(null)
/** Activate reads the version and the list again first. What the page says of an activation is taken back by the first edit and by another version. */
const { activated, activatedAfter, reading, activate, wasActivated, forget: forgetActivation } = useActivate({
  readAgain: () => props.readAgain(),
  read: () => ({
    version: props.version,
    may: props.version?.can.activate === true,
    why: activateWhy.value,
    flow: props.flowName,
    active: props.version?.flow.active_version?.number ?? null,
    callers: props.callers,
  }),
  open: (...asked) => void activateDialog.value?.open(...asked),
})

function activateNow(): Promise<void> {
  return props.version === null ? Promise.resolve() : activate(props.version, activateWhy.value)
}

// A window opened for one version does not stay over another.
watch(
  () => [props.slug, props.number] as const,
  () => runDialog.value?.leave(),
)

watch(
  () => props.isEdited,
  (edited) => {
    if (edited && readingRun) {
      editedSince = true
      runDialog.value?.leave()
    }
  },
)

watch(
  () => [props.slug, props.number, props.isEdited] as const,
  () => {
    runUnread.value = false
    forgetActivation()
    forgetDraft()
  },
)

// For one who may edit a version this application can run: a draft with the current documents where these differ and
// can all be read, and one with the versions active now where a called flow has another. Like Activate they are never
// `disabled`: while edits are not saved they are inert, each with its reason, since the stored version is drafted.
const drafts = computed(() => (props.mayEdit && props.version !== null ? offeredDrafts(props.version) : []))
const draftReasonId = useId()
const { drafting, isDrafting, draftSaid, draft, forget: forgetDraft } = useDraft({
  slug: () => props.slug,
  readAgain: () => props.readAgain(),
  offered: (_, kind) => drafts.value.includes(kind),
  // The new version's page says what it is; it is the canvas page with other parameters, as after a save.
  go: (number) => router.push(canvasPlace(props.slug, number)),
  beforeGo: () => props.readList(),
})

function draftNow(kind: DraftKind): Promise<void> {
  return props.version === null || props.isEdited ? Promise.resolve() : draft(props.version, kind)
}
</script>

<template>
  <!-- The version's actions, and what saving draws in the slot. Drawn while the reader may do any of them, and while
       the page speaks of an activation or reads for one, though every right is gone: the status line is in here, and
       one drawn anew already holding its words is not heard. -->
  <div v-if="mayEdit || version?.can.activate || mayRun || mayEvaluate || draftSaid !== null || activated !== '' || reading" class="ml-auto flex min-w-0 flex-wrap items-center justify-end gap-x-5 gap-y-2">
    <p role="status" :class="activated === '' && said === '' && otherAnswer === null ? 'sr-only' : ['m-0 min-w-0 break-words text-[13px]', activated === '' && saidFailing ? 'text-fail-ink' : 'text-muted']">
      {{ activated === '' ? said : activated }}
      <span v-if="activatedAfter !== null" class="block">{{ activatedAfter }}</span>
      <RouterLink v-if="otherAnswer !== null" :to="canvasPlace(slug, otherAnswer)" class="font-medium text-ink underline">
        Open version {{ otherAnswer }}
      </RouterLink>
    </p>
    <!-- Each reason stands with its own button, in a group that wraps as one. Run, Evaluate and Activate share a group:
         unsaved edits are said once, before them. Activate's own reason stands between them, farther from Evaluate than
         from Activate, so that it is never read as Evaluate's. -->
    <div v-if="mayRun || mayEvaluate || mayActivate" class="flex min-w-0 flex-wrap items-center justify-end gap-x-3 gap-y-2">
      <p v-if="editsWhy !== null" :id="editsReasonId" class="m-0 min-w-0 break-words text-[13px] text-muted">{{ editsWhy }}</p>
      <button
        v-if="mayRun"
        ref="runButton"
        type="button"
        :aria-disabled="isEdited ? 'true' : undefined"
        :aria-describedby="isEdited ? editsReasonId : undefined"
        :class="[versionButtonClass, isEdited ? borderedOffClass : borderedOnClass]"
        @click="askToRun"
      >
        Run version {{ version?.number }}
      </button>
      <button
        v-if="mayEvaluate"
        type="button"
        :aria-disabled="isEdited ? 'true' : undefined"
        :aria-describedby="isEdited ? editsReasonId : undefined"
        :class="[versionButtonClass, isEdited ? borderedOffClass : borderedOnClass]"
        @click="evaluateNow"
      >
        Evaluate
      </button>
      <div v-if="mayActivate" :class="endRowClass">
        <p v-if="ownWhy !== null" :id="activateReasonId" class="m-0 min-w-0 break-words text-[13px] text-muted">{{ ownWhy }}</p>
        <button
          type="button"
          :aria-disabled="activateWhy !== null ? 'true' : undefined"
          :aria-describedby="editsWhy !== null ? editsReasonId : ownWhy !== null ? activateReasonId : undefined"
          :class="[versionButtonClass, activateWhy === null ? borderedOnClass : borderedOffClass]"
          @click="activateNow"
        >
          Activate
        </button>
      </div>
      <p v-if="runUnread" role="alert" :class="alertClass">{{ FLOW_UNREAD }}</p>
    </div>
    <!-- The buttons that draft anew beside Evaluate and Activate, in a group of their own, each with its reason before it,
         as Activate has: inert while edits are not saved. What a press that made nothing says stands after them, a
         refusal as an alert. -->
    <!-- Kept while the page says what the press answered, even once its button is gone. -->
    <div v-if="drafts.length > 0 || draftSaid !== null" :class="endRowClass">
      <template v-for="kind in drafts" :key="kind">
        <p v-if="isEdited" :id="`${draftReasonId}-${kind}`" class="m-0 min-w-0 break-words text-[13px] text-muted">{{ draftEditsReason(DRAFTS[kind].button) }}</p>
        <button
          type="button"
          :aria-disabled="isEdited || drafting !== null ? 'true' : undefined"
          :aria-describedby="isEdited ? `${draftReasonId}-${kind}` : undefined"
          :class="[versionButtonClass, !isEdited && drafting === null ? borderedOnClass : borderedOffClass]"
          @click="draftNow(kind)"
        >
          {{ version !== null && isDrafting(version.id, kind) ? 'Drafting…' : DRAFTS[kind].button }}
        </button>
      </template>
      <p role="status" :class="draftSaid !== null && !draftSaid.failed ? 'm-0 min-w-0 break-words text-[13px] text-muted' : 'sr-only'">
        <template v-if="draftSaid !== null && !draftSaid.failed">
          {{ draftSaid.sentence }}
          <RouterLink v-if="draftSaid.number !== null" :to="canvasPlace(slug, draftSaid.number)" class="font-medium text-ink underline">
            Open version {{ draftSaid.number }}
          </RouterLink>
        </template>
      </p>
      <p v-if="draftSaid !== null && draftSaid.failed" role="alert" :class="alertClass">{{ draftSaid.sentence }}</p>
    </div>
    <slot />
  </div>

  <!-- Kept while the version may be activated by this reader, not only while it is not active: a refusal that says the
       version was activated meanwhile is read again behind the dialog, and must not take the dialog away. -->
  <ActivateVersion v-if="version?.can.activate" ref="activateDialog" @activated="wasActivated" @refused="readAgain" />

  <EvaluateVersion v-if="version?.can.evaluate" ref="evaluateDialog" @started="wasStarted" />

  <RunNow v-if="mayRun || runDialog?.isOpen" ref="runDialog" :slug="slug" @asked="wasAsked" @already="emit('asked', $event, asking)" @failed="readAgain" />
</template>
