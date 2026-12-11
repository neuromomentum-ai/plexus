<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useRouter } from 'vue-router'
import ActivateVersion from './ActivateVersion.vue'
import EvaluateVersion from './EvaluateVersion.vue'
import { activateReason, useActivate } from '../versions/activate'
import { DRAFT_BUTTON, draftEditsReason, mayDraft as documentsBehind } from '../versions/documents'
import { useDraft } from '../versions/draft'
import { editsReason } from '../evaluations/evaluate'
import { VERSION_STATE } from '../evaluations/names'
import type { VersionDetail } from '../types'

/**
 * The canvas's actions on the version it shows: Evaluate, Activate, "Draft with the current documents", the status line
 * above them and the two dialogs. The default slot is what saving draws, placed last in the group.
 */
const props = defineProps<{
  slug: string
  /** The address's number: what is said is taken back when it changes, as the page did. */
  number: string
  version: VersionDetail | null
  flowName: string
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
}>()
const router = useRouter()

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

/** An evaluation started: its page is where it is watched. */
function wasStarted(id: number): void {
  void router.push({ name: 'evaluation', params: { id: String(id) } })
}

// Activate is for one who may activate, whether or not they may edit, and not on the version that answers now. The
// button is never `disabled`, as "Save as version N" is not: its reason is its own line, which it is described by.
const mayActivate = computed(() => props.version?.can.activate === true && props.version.state !== VERSION_STATE.active)
const activateWhy = computed(() => (props.version === null ? null : activateReason(props.version, props.isEdited)))
const activateReasonId = useId()
// Evaluate and Activate stand in one group. While edits are not saved the group says so once, before both buttons, and
// both are described by it; else Activate's own reason (the version's) stands between the two, and only Activate is.
const editsWhy = computed(() => editsReason(props.isEdited, mayEvaluate.value, mayActivate.value))
const editsReasonId = useId()
const ownWhy = computed(() => (mayActivate.value && !props.isEdited ? (props.version?.why_not_activatable ?? null) : null))
const activateDialog = ref<InstanceType<typeof ActivateVersion> | null>(null)
/** Activate reads the version and the list again first. What the page says of an activation is taken back by the first edit and by another version. */
const { activated, reading, activate, wasActivated, forget: forgetActivation } = useActivate({
  readAgain: () => props.readAgain(),
  read: () => ({
    version: props.version,
    may: props.version?.can.activate === true,
    why: activateWhy.value,
    flow: props.flowName,
    active: props.version?.flow.active_version?.number ?? null,
  }),
  open: (shown, flow, active) => void activateDialog.value?.open(shown, flow, active),
})

function activateNow(): Promise<void> {
  return props.version === null ? Promise.resolve() : activate(props.version, activateWhy.value)
}

watch(
  () => [props.slug, props.number, props.isEdited] as const,
  () => {
    forgetActivation()
    forgetDraft()
  },
)

// "Draft with the current documents" is for one who may edit a version this application can run whose documents differ
// from what their source gives now or from what the library holds now, and whose every source can be read; like
// Activate it is never `disabled`, and while edits are not saved it is inert with its own reason, since what would be
// drafted is the stored version.
const mayDraft = computed(() => props.mayEdit && props.version !== null && documentsBehind(props.version.documents))
const draftWhy = computed(() => (mayDraft.value && props.isEdited ? draftEditsReason : null))
const draftReasonId = useId()
const { drafting, draftSaid, draft, forget: forgetDraft } = useDraft({
  slug: () => props.slug,
  readAgain: () => props.readAgain(),
  offered: () => mayDraft.value,
  // The new version's page says what it is; it is the canvas page with other parameters, as after a save.
  go: (number) => router.push({ name: 'canvas', params: { slug: props.slug, number: String(number) } }),
  beforeGo: () => props.readList(),
})

function draftNow(): Promise<void> {
  const shown = props.version

  return shown === null || draftWhy.value !== null ? Promise.resolve() : draft(shown)
}
</script>

<template>
  <!-- The group of the version's actions, and of what saving draws in the slot: drawn for one who may edit a version
       this application can run. Drawn for one who may activate even once the version is the active one: the status
       line that says it was activated is in here, and one who may not edit would otherwise lose it with the save
       button. Drawn as well for one who may only evaluate. Drawn too while the page has words about an activation:
       one who lost every right meanwhile is told so here, though nothing else in the group is left to draw. Kept
       through Activate's read too: the read may take every right away before those words are set, and a status line
       drawn anew already holding its words is not heard as one that was there when they came. -->
  <div v-if="mayEdit || version?.can.activate || mayEvaluate || draftSaid !== null || activated !== '' || reading" class="ml-auto flex min-w-0 flex-wrap items-center justify-end gap-x-5 gap-y-2">
    <p role="status" :class="activated === '' && said === '' && otherAnswer === null ? 'sr-only' : ['m-0 min-w-0 break-words text-[13px]', activated === '' && saidFailing ? 'text-fail-ink' : 'text-muted']">
      {{ activated === '' ? said : activated }}
      <RouterLink v-if="otherAnswer !== null" :to="{ name: 'canvas', params: { slug, number: String(otherAnswer) } }" class="font-medium text-ink underline">
        Open version {{ otherAnswer }}
      </RouterLink>
    </p>
    <!-- Each reason stands with its own button, in a group that wraps as one: the reason, then the button, so that
         a narrow bar puts the reason directly above its button and never beside the other. The groups stand farther
         apart than a reason from its button. Evaluate and Activate share one group: unsaved edits are said once,
         before both. Activate's own reason stands between the two, in a group of its own with Activate that stands
         farther from Evaluate than from its reason, so that it reads as Activate's and never as Evaluate's. -->
    <div v-if="mayEvaluate || mayActivate" class="flex min-w-0 flex-wrap items-center justify-end gap-x-3 gap-y-2">
      <p v-if="editsWhy !== null" :id="editsReasonId" class="m-0 min-w-0 break-words text-[13px] text-muted">{{ editsWhy }}</p>
      <button
        v-if="mayEvaluate"
        type="button"
        :aria-disabled="isEdited ? 'true' : undefined"
        :aria-describedby="isEdited ? editsReasonId : undefined"
        class="h-8 rounded-lg border border-solid px-3 font-medium"
        :class="isEdited ? 'cursor-not-allowed border-line-strong bg-badge text-muted' : 'cursor-pointer border-line-strong bg-surface text-ink'"
        @click="evaluateNow"
      >
        Evaluate
      </button>
      <div v-if="mayActivate" class="flex min-w-0 flex-wrap items-center justify-end gap-x-2 gap-y-1">
        <p v-if="ownWhy !== null" :id="activateReasonId" class="m-0 min-w-0 break-words text-[13px] text-muted">{{ ownWhy }}</p>
        <button
          type="button"
          :aria-disabled="activateWhy !== null ? 'true' : undefined"
          :aria-describedby="editsWhy !== null ? editsReasonId : ownWhy !== null ? activateReasonId : undefined"
          class="h-8 rounded-lg border border-solid px-3 font-medium"
          :class="activateWhy === null ? 'cursor-pointer border-line-strong bg-surface text-ink' : 'cursor-not-allowed border-line-strong bg-badge text-muted'"
          @click="activateNow"
        >
          Activate
        </button>
      </div>
    </div>
    <!-- "Draft with the current documents" beside Evaluate and Activate, in a group of its own with its reason, as
         Activate has: inert while edits are not saved. What a press that made nothing says stands after it, a refusal
         as an alert. -->
    <!-- Kept while the page says what the press answered, even once the button is gone. -->
    <div v-if="mayDraft || draftSaid !== null" class="flex min-w-0 flex-wrap items-center justify-end gap-x-2 gap-y-1">
      <p v-if="draftWhy !== null" :id="draftReasonId" class="m-0 min-w-0 break-words text-[13px] text-muted">{{ draftWhy }}</p>
      <button
        v-if="mayDraft"
        type="button"
        :aria-disabled="draftWhy !== null || drafting !== null ? 'true' : undefined"
        :aria-describedby="draftWhy !== null ? draftReasonId : undefined"
        class="h-8 rounded-lg border border-solid px-3 font-medium"
        :class="draftWhy === null && drafting === null ? 'cursor-pointer border-line-strong bg-surface text-ink' : 'cursor-not-allowed border-line-strong bg-badge text-muted'"
        @click="draftNow"
      >
        {{ drafting !== null ? 'Drafting…' : DRAFT_BUTTON }}
      </button>
      <p role="status" :class="draftSaid !== null && !draftSaid.failed ? 'm-0 min-w-0 break-words text-[13px] text-muted' : 'sr-only'">
        <template v-if="draftSaid !== null && !draftSaid.failed">
          {{ draftSaid.sentence }}
          <RouterLink v-if="draftSaid.number !== null" :to="{ name: 'canvas', params: { slug, number: String(draftSaid.number) } }" class="font-medium text-ink underline">
            Open version {{ draftSaid.number }}
          </RouterLink>
        </template>
      </p>
      <p v-if="draftSaid !== null && draftSaid.failed" role="alert" class="m-0 min-w-0 break-words text-[13px] text-fail-ink">{{ draftSaid.sentence }}</p>
    </div>
    <slot />
  </div>

  <!-- Kept while the version may be activated by this reader, not only while it is not active: a refusal that says the
       version was activated meanwhile is read again behind the dialog, and must not take the dialog away. -->
  <ActivateVersion v-if="version?.can.activate" ref="activateDialog" @activated="wasActivated" @refused="readAgain" />

  <EvaluateVersion v-if="version?.can.evaluate" ref="evaluateDialog" @started="wasStarted" />
</template>
