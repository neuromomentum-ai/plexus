<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import ActivateVersion from '../components/ActivateVersion.vue'
import CanvasMenu from '../components/CanvasMenu.vue'
import ChosenNodes from '../components/ChosenNodes.vue'
import ContextMenu from '../components/ContextMenu.vue'
import EditBar from '../components/EditBar.vue'
import EvaluateVersion from '../components/EvaluateVersion.vue'
import GraphCanvas from '../components/GraphCanvas.vue'
import NodeForm from '../components/NodeForm.vue'
import NodeList from '../components/NodeList.vue'
import NodePalette from '../components/NodePalette.vue'
import NodePanel from '../components/NodePanel.vue'
import NothingChosen from '../components/NothingChosen.vue'
import PageState from '../components/PageState.vue'
import StateBadge from '../components/StateBadge.vue'
import VersionHash from '../components/VersionHash.vue'
import Unreadable from '../components/Unreadable.vue'
import {
  afterSave,
  anyInvalid,
  editedSinceWords,
  checkProblems,
  checkSentence,
  firstSelected,
  formUnread,
  markInvalid,
  nextNumber,
  noteAfterSave,
  opensAsList,
  panelFoot,
  refusalShown,
  saveReason,
  shownVersion,
  standing,
  versionOption,
  WIDE,
  withProblems,
} from '../canvas'
import { focusHeading, leaveQuestion } from '../navigation'
import { useGraphCheck, withChecked } from '../graph/check'
import { useCanvasEdits } from '../graph/canvasEdits'
import { toggled } from '../graph/choice'
import { clipOf, useClipboard, type Clip } from '../graph/clipboard'
import { afterLosses } from '../graph/drawingFocus'
import {
  barName,
  CHOOSE_FIRST,
  CONNECTING,
  copiedWords,
  copyTip,
  deleteTip,
  duplicateTip,
  keyWords,
  NOTHING_COPIED,
  nothingCopiedKey,
  pasteName,
  REFUSED,
  RENAME_ONE,
  sourceWords,
} from '../graph/editWords'
import { keyCommand, keyTargetOf } from '../graph/keys'
import type { Entry } from '../graph/history'
import { menuName, nodeMenu, type CanvasAction, type CloseHow, type MenuRequest, type NodeAction, type Reader } from '../graph/menus'
import { pastedInto } from '../graph/paste'
import { missing, place, placeAdded, tidy } from '../graph/place'
import { layoutWords, useLayoutSave } from '../graph/save'
import { renamedWords } from '../graph/panelWords'
import { readersOf } from '../graph/reads'
import { announce, callsModel, savedWords, saveWords, takeAnnouncement, useVersionSave } from '../graph/saveVersion'
import { CARD_BASE, CARD_PORT_ROW, CARD_WIDTH, cardSize, compare, drawable, type Positions } from '../graph/shape'
import { labelClass, controlClass, borderOf, noteClass } from '../components/fields/style'
import { useResource, type ResourceState } from '../resource'
import { canvasLine, type CanvasLine } from '../trigger'
import { activatedWords, activateGone, activateReason, unopenedWords, VERSIONS_UNREAD } from '../versions/activate'
import { announceDrafted, DRAFT_BUTTON, draftEditsReason, mayDraft as documentsBehind, takeDrafted } from '../versions/documents'
import { draftWithCurrentDocuments } from '../versions/draft'
import { editsReason } from '../evaluations/evaluate'
import { fieldsOf, startingConfig } from '../registry'
import type { ActivatedVersion, FlowShown, Registry, VersionDetail, VersionSummary } from '../types'

const props = defineProps<{ slug: string; number: string }>()
const router = useRouter()

// The address names the version by its number; the API by its id, which the flow's list of versions gives.
const list = useResource<{ flow: { slug: string; name: string }; versions: VersionSummary[] }>(
  () => `flows/${encodeURIComponent(props.slug)}/versions`,
)
const summary = computed(() => shownVersion(list.state.value, list.data.value, props.slug, props.number))
const detail = useResource<{ version: VersionDetail }>(() => (summary.value === null ? null : `versions/${summary.value.id}`))
const version = computed(() => detail.data.value?.version ?? null)

const state = computed<ResourceState>(() => {
  if (list.state.value !== 'ready') {
    return list.state.value
  }

  return summary.value === null ? 'missing' : detail.state.value
})

const flowName = computed(() => list.data.value?.flow.name ?? props.slug)
const versionsPath = computed(() => `/flows/${encodeURIComponent(props.slug)}/versions`)
// How the flow is started now, which is the flow's and not a version's: read beside the list. A read that fails draws no line.
const flowShown = useResource<FlowShown>(() => `flows/${encodeURIComponent(props.slug)}`)
/** Whether the reader may set the flow's times: the line's link says "Set on" and not "See" the flow's page. */
const mayTrigger = computed(() => flowShown.data.value?.can.trigger === true)
const pickerId = useId()

// The picker opens a version only when the reader presses "Open": a change of the select alone, which an arrow key
// makes in some browsers, must not take the page and focus away from it.
const picked = ref('')
watch(
  () => summary.value?.number ?? null,
  (number) => {
    picked.value = number === null ? '' : String(number)
  },
  { immediate: true },
)

async function open(): Promise<void> {
  if (picked.value !== '' && picked.value !== props.number) {
    const failure = await router.push({ name: 'canvas', params: { slug: props.slug, number: picked.value } })

    // The reader stayed (the question on leaving was answered "no"): the picker shows the version it is on again.
    if (failure) {
      picked.value = summary.value === null ? '' : String(summary.value.number)
    }
  }
}

const layout = useLayoutSave(() => version.value?.id ?? null)
const canChange = computed(() => version.value?.can.change === true)

// The registry is read once, and only for one who may edit a version this application can run. Until it has arrived,
// and if it cannot be read, the panel is the read-only one.
const mayEdit = computed(() => version.value?.can.edit === true && version.value.readable)

/** `⌘Z` and `⇧⌘Z` are drawn on a Mac, Ctrl+Z and Ctrl+Shift+Z elsewhere. */
const mac = /Mac|iPhone|iPad/.test(navigator.platform)
const keys = keyWords(mac)

// The stored graph is what was read and is never changed; the copy beside it is a whole graph (nodes, settings and
// connections) that a person edits, and what the drawing, the list and the panel show. Nothing is sent by an edit.
// Every edit of it, of the cards' places and of the choice is a command of `edits`, recorded for Undo and Redo.
const edits = useCanvasEdits({
  stored: () => version.value?.graph ?? null,
  mayEdit: () => editing.value,
  mayArrange: () => canChange.value,
  layout,
  mac,
})
const positions = edits.positions
/**
 * The node the panel shows and the commands of one node act on: the one chosen, or null with none or several chosen (the
 * panel then shows `ChosenNodes` for several and `NothingChosen` for none).
 */
const selected = computed(() => (edits.chosen.value.length === 1 ? edits.chosen.value[0]! : null))

// The edited copy is sent to be checked after each edit; for one who may not edit there is no edit, so nothing is sent.
const isEdited = computed(() => mayEdit.value && edits.isEdited.value)
const check = useGraphCheck({ graph: () => edits.graph.value, from: () => version.value?.id ?? null, edited: () => isEdited.value })
/** The state of the check: what the line under the graph says, and whether the save may go on. */
const checkState = check.state
/** Whether the last check that settled gave no answer and none has answered since: the readings are as stored, or as the edited copy holds them, and may be out of date. */
const checkUnanswered = check.unanswered
/** Whether the server answered that the edited graph is valid; false until it answers. */
const checkValid = check.valid

/** The note a save carries (optional, typed in the row "Add a note" opens). It is no graph edit: no `edits` call holds it and "edited" does not read it. */
const note = ref('')
const noteOpen = ref(false)
const noteId = useId()
const noteInput = ref<HTMLInputElement | null>(null)

async function openNote(): Promise<void> {
  noteOpen.value = true
  await nextTick()
  noteInput.value?.focus()
}

function closeNote(): void {
  note.value = ''
  noteOpen.value = false
}

// A save the server refused with problems speaks for the graph that was sent, until the next edit; then the check does.
const save = useVersionSave({
  slug: () => props.slug,
  from: () => (mayEdit.value ? (version.value?.id ?? null) : null),
  graph: () => edits.graph.value,
  positions: () => positions.value,
  note: () => note.value,
})
const refused = computed(() => refusalShown(save.refusal.value, edits.graph.value))

// What is drawn and shown: the stored graph, or the edited copy with what the check answered about its nodes, or with
// what the refusal of a save said of them.
const shownGraph = computed(() => {
  const base = edits.graph.value ?? version.value?.graph ?? { nodes: [], edges: [] }
  const checked = isEdited.value && check.answer.value !== null ? withChecked(base, check.answer.value) : base

  return refused.value === null ? checked : withProblems(checked, refused.value.nodes)
})
const registry = useResource<Registry>(() => (mayEdit.value ? 'registry' : null))
const editing = computed(() => mayEdit.value && registry.state.value === 'ready' && registry.data.value !== null)
/**
 * The column of node types, from which a node is added: for one who may edit, while the registry is read and once it
 * has been; it goes if the registry cannot be read, as the panel's controls do.
 */
const typesColumn = computed(() => mayEdit.value && (registry.state.value === 'loading' || editing.value))
/** Narrower than 1024 px the list of types is folded under a button, closed at first. */
const typesOpen = ref(false)
const typesId = useId()
/** Said beside the read-only panel of one who may edit when the form could not be drawn: the registry failed or was refused. */
const unread = computed(() => formUnread(mayEdit.value, registry.state.value))

// The fields of each node's form that hold what cannot be sent; the whole set goes with the edits.
const unsendable = shallowRef<ReadonlyMap<string, ReadonlySet<string>>>(new Map())

function flag(node: string, key: string, invalid: boolean): void {
  unsendable.value = markInvalid(unsendable.value, node, key, invalid)
}

/** Changes when the page forgets which fields hold what cannot be sent: the form is then drawn again from the config, so what the fields show and what the page holds agree. */
const formEpoch = ref(0)

watch(
  () => version.value?.id ?? null,
  () => {
    unsendable.value = new Map()
    formEpoch.value++
  },
)

const nextN = computed(() => nextNumber(list.data.value?.versions ?? []))
/** What "Save as version N" cannot save for, in a sentence; null when it can. While the check is under way it can. */
const reason = computed(() =>
  saveReason({
    edited: isEdited.value,
    saving: save.state.value === 'saving' || settling.value,
    unsendable: anyInvalid(unsendable.value),
    problems: refused.value !== null || (checkState.value === 'checked' && !checkValid.value),
    unread: unread.value !== null,
  }),
)
const reasonId = useId()

// Evaluate is for one who may evaluate, on every version this application can run, the active one included. Like
// Activate it is never `disabled`: while edits are not saved it is inert, since what would be evaluated is the stored
// version. Every other reason is the server's, said in the dialog once it has read the estimate.
const mayEvaluate = computed(() => version.value?.can.evaluate === true && version.value.readable)
const evaluateDialog = ref<InstanceType<typeof EvaluateVersion> | null>(null)

function evaluateNow(): void {
  const shown = version.value

  if (shown === null || isEdited.value) {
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
const mayActivate = computed(() => version.value?.can.activate === true && version.value.state !== 'active')
const activateWhy = computed(() => (version.value === null ? null : activateReason(version.value, isEdited.value)))
const activateReasonId = useId()
// Evaluate and Activate stand in one group. While edits are not saved the group says so once, before both buttons, and
// both are described by it; else Activate's own reason (the version's) stands between the two, and only Activate is.
const editsWhy = computed(() => editsReason(isEdited.value, mayEvaluate.value, mayActivate.value))
const editsReasonId = useId()
const ownWhy = computed(() => (mayActivate.value && !isEdited.value ? (version.value?.why_not_activatable ?? null) : null))
const activateDialog = ref<InstanceType<typeof ActivateVersion> | null>(null)
/** What the page says of an activation: that a version was activated, or why the question was not asked. The first edit, or another version, takes it back. */
const activated = ref('')

/** Whether the version and the list are being read for Activate: a second press meanwhile opens nothing more. */
const reading = ref(false)

/**
 * The version and the list are read again first: the page may be hours old, and the dialog names the version that
 * answers now. When the version is by then the active one, or may no longer be activated, nothing opens and the page
 * says why; where that took the button away, the focus it held goes to the page's heading. When either read got no
 * answer, nothing opens either: the page says the versions could not be read again, and the focus stays on the button.
 */
async function activateNow(): Promise<void> {
  if (reading.value || version.value === null || activateWhy.value !== null) {
    return
  }

  // Taken back as another activation starts: the same words said again are heard again.
  activated.value = ''
  reading.value = true

  let came = false

  try {
    came = await readAgain()
  } finally {
    reading.value = false
  }

  // Not the page as it was left: what it shows may be hours old, so no question is asked of it.
  if (!came) {
    activated.value = VERSIONS_UNREAD

    return
  }

  const shown = version.value
  const may = shown?.can.activate === true
  const words = unopenedWords(shown, may, activateWhy.value)

  if (shown === null || words !== '') {
    activated.value = words

    if (activateGone(shown, may)) {
      await toHeading()
    }

    return
  }

  void activateDialog.value?.open(shown, flowName.value, shown.flow.active_version?.number ?? null)
}

/** The focus goes to the page's heading: after an activation, and when the button that held it is gone. */
async function toHeading(): Promise<void> {
  const main = document.querySelector('main')

  if (main !== null) {
    await focusHeading(main)
  }
}

/**
 * The version and the list are read again on any answer: after an activation, and after a refusal, which says the page
 * was stale. Whether the list and the version both came back; the flow's read beside them may fail on its own.
 */
async function readAgain(): Promise<boolean> {
  const [listed, shown] = await Promise.all([list.reload(true), detail.reload(true), flowShown.reload(true)])

  return listed && shown
}

async function wasActivated(answer: ActivatedVersion): Promise<void> {
  await readAgain()
  activated.value = activatedWords(answer.version.number, answer.notes)
  await toHeading()
}

watch(
  () => [props.slug, props.number, isEdited.value] as const,
  () => {
    activated.value = ''
    draftSaid.value = null
  },
)

// "Draft with the current documents" is for one who may edit a version this application can run whose documents differ
// from what their source gives now or from what the library holds now, and whose every source can be read; like
// Activate it is never `disabled`, and while edits are not saved it is inert with its own reason, since what would be
// drafted is the stored version.
const mayDraft = computed(() => mayEdit.value && version.value !== null && documentsBehind(version.value.documents))
const draftWhy = computed(() => (mayDraft.value && isEdited.value ? draftEditsReason : null))
const draftReasonId = useId()
const drafting = ref(false)
/** What a press that made nothing said here: why, or the version that already holds the documents. */
const draftSaid = ref<{ sentence: string; number: number | null; failed: boolean } | null>(null)
/** The words of the press that made the version this page shows, as a save's are said on arrival; the first edit takes them back. */
const draftedArrival = ref<string | null>(null)

async function draftNow(): Promise<void> {
  const shown = version.value

  if (drafting.value || shown === null || draftWhy.value !== null) {
    return
  }

  drafting.value = true
  draftSaid.value = null

  try {
    const drafted = await draftWithCurrentDocuments(shown.id)

    if (drafted.made) {
      // The new version's page says what it is; it is this component with other parameters, as after a save.
      announceDrafted(props.slug, drafted.number, shown.number, shown.documents.behind.length, (shown.documents.library?.behind.length ?? 0) > 0)
      await list.reload(true)
      const failure = await router.push({ name: 'canvas', params: { slug: props.slug, number: String(drafted.number) } })

      if (failure) {
        takeDrafted('', '')
      }

      return
    }

    // Said first, in the status region that is there while the press is offered; then the version is read again, as after
    // a refused activation, so the page never says "behind" and offers the press beside what the press answered.
    // The press stays in flight until the version has been read again: a second press meanwhile does nothing.
    draftSaid.value = { sentence: drafted.sentence, number: drafted.number, failed: drafted.failed }

    if (drafted.stale) {
      await readAgain()

      // The button that was pressed is gone: the focus it held goes to the page's heading, as Activate's does.
      if (!mayDraft.value) {
        await toHeading()
      }
    }
  } finally {
    drafting.value = false
  }
}

// What a save said, or what the page the last save led to says on arrival; the first edit after it takes it back.
const arrival = ref<number | null>(null)
watch(
  () => [props.slug, props.number] as const,
  ([slug, number]) => {
    arrival.value = takeAnnouncement(slug, number)
    draftedArrival.value = takeDrafted(slug, number)
  },
  { immediate: true },
)
watch(
  () => edits.graph.value,
  () => {
    // What a save said spoke for the graph that was sent: once the graph shown is another object (an edit, or an edit
    // undone by hand) it is taken back. The words of arriving on a saved version go with the first edit only.
    if (['same', 'again', 'failed', 'problems'].includes(save.state.value)) {
      save.clear()
    }

    if (isEdited.value) {
      arrival.value = null
      draftedArrival.value = null
    }
  },
)
const saidOfSave = computed(() => {
  if (save.state.value === 'idle') {
    // The version the press of "Draft with the current documents" made says what it is, in the place a save's would.
    if (draftedArrival.value !== null) {
      return draftedArrival.value
    }

    // Said of the version the page shows, once it is the one the save made: its graph says whether it calls a model.
    return arrival.value !== null && version.value?.number === arrival.value ? savedWords(arrival.value, callsModel(shownGraph.value)) : ''
  }

  const answered = save.answer.value

  return editedSince.value && save.state.value === 'created' && answered !== null
    ? editedSinceWords(answered.version.number)
    : saveWords(save.state.value, answered, save.sentence.value)
})
/** A save that answered another version than the one shown (or one the picker does not know yet) says where it is. */
const otherAnswer = computed(() => {
  const answered = save.answer.value

  return ['same', 'created'].includes(save.state.value) && answered !== null && answered.version.number !== version.value?.number ? answered.version.number : null
})
const saidFailing = computed(() => ['refused', 'ended', 'failed', 'again', 'problems'].includes(save.state.value))

/** Set while the page moves itself to the version it has just saved: that is not leaving, and asks nothing. */
let going = false

/** False once the page has been left. */
let here = true
/** From the click until the page has gone to the new version or decided to stay: the button says "Saving…" throughout. */
const settling = ref(false)
/** A version was made from a graph that has been edited since: the page stays and says so. */
const editedSince = ref(false)
const route = useRoute()
const onThisVersion = (): boolean => route.name === 'canvas' && route.params.slug === props.slug && route.params.number === props.number

async function saveNow(): Promise<void> {
  const from = version.value?.id

  if (reason.value !== null || from === undefined) {
    return
  }

  settling.value = true
  editedSince.value = false

  try {
    const sent = edits.graph.value
    const sentNote = note.value
    const made = await save.save()

    if (made === null || !made.created) {
      return
    }

    // The new version is in the flow's list before the page goes there, and "Save as version N" counts from it.
    await list.reload(true)

    const known = (list.data.value?.versions ?? []).some((one) => one.number === made.version.number)
    const stillHere = here && onThisVersion() && version.value?.id === from
    const next = afterSave({ created: true, sent, current: edits.graph.value, here: stillHere })

    if (next === 'stay') {
      editedSince.value = true
    }

    // On `go` the note goes with the copy (`giveUp`); a note typed since the click is kept on `stay`, and a save that made no version here keeps it.
    if (next !== 'go') {
      note.value = noteAfterSave(next, sentNote, note.value)
    }

    if (next === 'go' && !known) {
      // The version is made and cannot be opened from here yet: what was edited is in it, so the copy and the record of
      // fields that held what could not be sent are given up, and the form is drawn again from the stored settings.
      giveUp()
      unsendable.value = new Map()
      formEpoch.value++

      return
    }

    if (next !== 'go') {
      return
    }

    // The copy goes first: nothing is left to ask about while the new version loads, and the old page is not "edited".
    giveUp()
    unsendable.value = new Map()
    going = true
    announce(props.slug, made.version.number)
    const failure = await router.push({ name: 'canvas', params: { slug: props.slug, number: String(made.version.number) } })
    going = false

    if (failure) {
      takeAnnouncement('', '')
    }
  } finally {
    settling.value = false
  }
}

function discard(): void {
  if (version.value === null || !window.confirm(`Discard your edits to version ${version.value.number}?`)) {
    return
  }

  giveUp()
  unsendable.value = new Map()
  formEpoch.value++
  save.clear()
  const main = document.querySelector('main')

  if (main !== null) {
    void focusHeading(main)
  }
}

// Leaving with edits asks: another page, another version in the picker (the same component, other parameters), and
// closing or reloading the tab. "No" cancels the move and every edit stays.
function leaveAsked(): boolean {
  const question = leaveQuestion({ edited: isEdited.value, own: going, number: version.value?.number ?? 0 })

  return question === null || window.confirm(question)
}

onBeforeRouteLeave(() => leaveAsked())
onBeforeRouteUpdate(() => {
  const leave = leaveAsked()

  // The reader agreed to give the edits up: they are gone now, not when the other version has loaded (the page keeps
  // this version's data until then, and would go on asking about edits nobody wants).
  if (leave) {
    giveUp()
    unsendable.value = new Map()
    formEpoch.value++
  }

  return leave
})

function warnOnUnload(event: BeforeUnloadEvent): void {
  if (isEdited.value) {
    event.preventDefault()
    event.returnValue = ''
  }
}

window.addEventListener('beforeunload', warnOnUnload)
onBeforeUnmount(() => {
  here = false
  window.removeEventListener('beforeunload', warnOnUnload)
  takeAnnouncement('', '')
  takeDrafted('', '')
})
const drawing = ref<InstanceType<typeof GraphCanvas> | null>(null)

/** Before the copy is given up: the places are the stored graph's again, both lists are empty, the panel's rename note goes, and so does the save's note with its row. It saves nothing. */
function giveUp(): void {
  edits.discard()
  renamed.value = null
  closeNote()
}

// The stored positions, and the rest placed here. One who may change stores what was placed, so the next reader sees
// the same; the save starts after the page is drawn, so the status region is there before its words change.
watch(version, (opened) => {
  if (opened === null) {
    return
  }

  const placed = place(opened.graph.nodes, opened.graph.edges, opened.positions)
  edits.arrive(placed, firstSelected(opened.graph.nodes))
  renamed.value = null

  if (opened.can.change && missing(opened.graph.nodes, opened.positions).length > 0) {
    void nextTick(() => {
      if (version.value?.id === opened.id) {
        layout.save(edits.toStore())
      }
    })
  }
})

// A node the copy has and the page has no place for (one in the copy again) is placed as a node without a position is
// when a version opens, beside its neighbours or under everything. Nothing is saved for it, and it is no edit.
watch(
  () => [edits.graph.value, positions.value] as const,
  ([graph, now]) => {
    if (graph !== null && missing(graph.nodes, now).length > 0) {
      edits.place(place(graph.nodes, graph.edges, now))
    }
  },
)

/** After a drag the cards stay where the reader put them; the save's answer does not move them. */
function moved(next: Positions): void {
  edits.moved(next)
}

function tidyUp(): void {
  if (version.value === null || !canChange.value) {
    return
  }

  edits.tidy(tidy(shownGraph.value.nodes, shownGraph.value.edges))
  fitAfterDraw()
}

/** The view fitted to the cards once they are drawn where they now are. */
function fitAfterDraw(): void {
  void nextTick(() => drawing.value?.fit())
}

const selectedNode = computed(() => shownGraph.value.nodes.find((node) => node.id === selected.value) ?? null)
/** The nodes of a choice of several, in the choice's order: what the panel for several lists. */
const chosenNodes = computed(() => edits.chosen.value.flatMap((id) => shownGraph.value.nodes.find((node) => node.id === id) ?? []))

/** The line beside each schedule or webhook trigger of the shown graph (the stored one or the edited copy), by node id; the same beside every version. */
const startedLines = computed(() => {
  const found = new Map<string, CanvasLine>()
  const trigger = flowShown.state.value === 'ready' ? flowShown.data.value?.trigger : undefined
  const active = flowShown.data.value?.flow.active_version?.number ?? null

  if (trigger !== undefined) {
    for (const node of shownGraph.value.nodes) {
      const line = canvasLine(trigger, node.type, active)

      if (line !== null) {
        found.set(node.id, line)
      }
    }
  }

  return found
})
const selectedStarted = computed(() => {
  const line = selectedNode.value === null ? undefined : startedLines.value.get(selectedNode.value.id)

  return line === undefined ? null : { line, to: versionsPath.value }
})

// A node the reader chose takes focus to the panel's heading, which also brings the panel into view on a narrow screen.
const panel = ref<InstanceType<typeof NodePanel> | null>(null)
const nothing = ref<InstanceType<typeof NothingChosen> | null>(null)
const rows = ref<InstanceType<typeof NodeList> | null>(null)

function choose(id: string): void {
  edits.choose([id])
  void nextTick(() => panel.value?.focus())
}

/**
 * The drawing's Space and click: chooses the node alone, or with `add` (Shift+Space, Ctrl+Space, a Shift-, Ctrl- or
 * Meta-click) adds it to the choice or takes it out; the focus stays where it is, on the drawing.
 */
function pick(id: string, add: boolean): void {
  edits.choose(add ? toggled(edits.chosen.value, id) : [id])
}

/**
 * The cards a box on the drawing held join the choice, after what was chosen and in the order the box gives (along the
 * route), each once. A box that held none new leaves the choice as it was.
 */
function boxed(ids: string[]): void {
  const now = edits.chosen.value
  const added = ids.filter((id) => !now.includes(id))

  if (added.length > 0) {
    edits.choose([...now, ...added])
  }
}

/**
 * A row of the list: chosen alone, with the focus sent to the panel as before; with `add` (a Shift-, Ctrl- or Meta-click)
 * added to the choice or taken out, the focus left on the row, so that more rows may be added.
 */
function chooseRow(id: string, add: boolean): void {
  if (add) {
    edits.choose(toggled(edits.chosen.value, id))
  } else {
    choose(id)
  }
}

// What changes the graph's shape. Each is one function: the list of types calls `addNode`, the canvas's menu `addAt`, the
// panel the port's, the id's and the node's (below).

/** A card of one port: the size a node about to be added is placed by. */
const ADDED_SIZE = { width: CARD_WIDTH, height: CARD_BASE + CARD_PORT_ROW }

/**
 * Adds a node of the type: it gets the next free id, is placed right of the chosen node (or, with none chosen, in the
 * middle of what the drawing shows) clear of the other cards, and is chosen; the drawing brings it into view, and the
 * fold of the list of types, on a narrow screen, closes. It starts with the settings `startingConfig` gives its type (the
 * default model, for a type with the Model field). Nothing is saved: its place travels with the save of the version.
 */
function addNode(type: string): void {
  if (!editing.value) {
    return
  }

  added(edits.add(type, placeOf(selected.value), startingConfig(registry.data.value, type)))
}

/**
 * Adds a node of the type with its card's middle at the point of the drawing, moved down until clear of the other cards
 * (6.6): the canvas's "Add a node here", and a type dropped on the drawing. Then as `addNode`.
 */
function addAt(type: string, point: { x: number; y: number }): void {
  if (!editing.value) {
    return
  }

  const at = placeAdded(ADDED_SIZE, [...drawnBoxes().values()], null, point)

  added(edits.add(type, at, startingConfig(registry.data.value, type)))
}

/** After an add: the fold of the list of types closes, the panel has the focus, and the drawing brings the card into view. */
function added(id: string): void {
  if (id === '') {
    return
  }

  typesOpen.value = false
  void nextTick(() => {
    panel.value?.focus()
    drawing.value?.reveal(id)
  })
}

/** The box of each card as it is drawn, by node id; a card with no place is not drawn. */
function drawnBoxes(): Map<string, { x: number; y: number; width: number; height: number }> {
  return new Map(
    drawable(shownGraph.value).nodes.flatMap((node) => {
      const at = Object.hasOwn(positions.value, node.id) ? positions.value[node.id] : undefined

      return at === undefined ? [] : [[node.id, { x: at.x, y: at.y, ...cardSize(node) }] as const]
    }),
  )
}

/**
 * Where a node about to be added goes: by the cards as they are drawn (graph/place.ts), of the size given (a copy's is
 * its original's), else of a card of one port.
 */
function placeOf(beside: string | null, size: { width: number; height: number } = ADDED_SIZE): { x: number; y: number } {
  const boxes = drawnBoxes()

  return placeAdded(size, [...boxes.values()], beside === null ? null : (boxes.get(beside) ?? null), drawing.value?.centre() ?? middleOf([...boxes.values()]))
}

/** The middle of the cards, for a node added while the graph is shown as a list and nothing is chosen; 0, 0 with none. */
function middleOf(boxes: { x: number; y: number; width: number; height: number }[]): { x: number; y: number } {
  if (boxes.length === 0) {
    return { x: 0, y: 0 }
  }

  const left = Math.min(...boxes.map((box) => box.x))
  const top = Math.min(...boxes.map((box) => box.y))
  const right = Math.max(...boxes.map((box) => box.x + box.width))
  const bottom = Math.max(...boxes.map((box) => box.y + box.height))

  return { x: (left + right) / 2, y: (top + bottom) / 2 }
}

/** Makes the port lead to the node (replacing where it led), or nowhere. */
function connectPort(from: string, port: string, to: string): void {
  edits.connect(from, port, to)
}

/** The id a node has just been renamed to and the one it had before; said by the panel until another node is chosen. */
const renamed = ref<{ from: string; to: string } | null>(null)
watch(selected, (now) => {
  if (renamed.value !== null && renamed.value.to !== now) {
    renamed.value = null
  }
})
const renameSaid = computed(() => (renamed.value !== null && renamed.value.to === selected.value ? renamedWords(renamed.value.from) : ''))

/** The panel's rename: the sentence when the id is refused; else the node has its new id and focus is on its field, made anew. */
function renameSelected(to: string): string | null {
  const from = selected.value

  if (from === null || !editing.value) {
    return null
  }

  const problem = edits.rename(from, to)

  if (problem === null && from !== to) {
    renamed.value = { from, to }
    void nextTick(() => panel.value?.focusId())
  }

  return problem
}

function connectSelected(port: string, to: string): void {
  if (selected.value !== null) {
    edits.connect(selected.value, port, to)
  }
}

function disconnectSelected(port: string): void {
  if (selected.value !== null) {
    edits.disconnect(selected.value, port)
  }
}

/**
 * The nodes outside the group that read any node of it, each once, by id (`readersOf` for each, as for one node): what a delete
 * of the group leaves broken.
 */
function readersOfAll(ids: readonly string[]): string[] {
  const nodes = shownGraph.value.nodes

  return [...new Set(ids.flatMap((id) => readersOf(nodes, id)))].filter((id) => !ids.includes(id)).sort(compare)
}

/**
 * Deletes the chosen nodes (or those given: a menu's) at once, without a question: the status line says what went with them
 * and that Undo brings them back, and nothing is chosen. The focus: from the bar it stays on Delete; from the panel or a node's
 * menu it goes to the drawing (its active card the first left after the first lost along the route, which the drawing keeps),
 * where the key the status line names acts; from a key it stays where it was, and where the element that held it is gone goes
 * the same way. With no drawing (the list is shown) it goes to that row, else to the heading of the panel that takes their place.
 */
function deleteChosen(from: 'bar' | 'panel' | 'menu' | 'key', ids: readonly string[] = edits.chosen.value): void {
  const lost = [...ids]

  if (lost.length === 0 || !editing.value || !edits.remove(lost, readersOfAll(lost))) {
    return
  }

  if (from === 'bar') {
    return
  }

  const held = from === 'key' ? document.activeElement : null
  const before = rows.value?.order() ?? []

  void nextTick(() => {
    if (from === 'panel' || from === 'menu' || (held !== null && !held.isConnected)) {
      if (drawing.value?.focusDrawing() === true) {
        return
      }

      // In the list the rows lie in the column too: the row left after the first lost, else the one before, else the list.
      const now = rows.value?.order() ?? []

      if (rows.value !== null) {
        rows.value.focusRow(afterLosses(before, lost, now))
      } else {
        nothing.value?.focus()
      }
    }
  })
}

/** The box around the cards of these nodes as they are drawn; null when none is drawn. */
function boxOf(ids: readonly string[]): { x: number; y: number; width: number; height: number } | null {
  const boxes = drawnBoxes()
  const found = ids.flatMap((id) => boxes.get(id) ?? [])

  if (found.length === 0) {
    return null
  }

  const left = Math.min(...found.map((box) => box.x))
  const top = Math.min(...found.map((box) => box.y))

  return {
    x: left,
    y: top,
    width: Math.max(...found.map((box) => box.x + box.width)) - left,
    height: Math.max(...found.map((box) => box.y + box.height)) - top,
  }
}

/**
 * Where the copies of a group go (6.6): the box of the nodes that are copied (a trigger is not) is placed right of the chosen
 * group's box, clear of the other cards (`placeAdded`), and its top-left is where `edits.duplicate` puts the copied group's.
 */
function groupPlace(ids: readonly string[]): { x: number; y: number } {
  const copied = ids.filter((id) => shownGraph.value.nodes.some((node) => node.id === id && node.trigger !== true))
  const chosen = boxOf(ids)
  const size = boxOf(copied) ?? chosen ?? ADDED_SIZE
  const boxes = [...drawnBoxes().values()]

  return placeAdded({ width: size.width, height: size.height }, boxes, chosen, drawing.value?.centre() ?? middleOf(boxes))
}

/**
 * Copies the nodes beside them and chooses the copies (`edits.duplicate`; a trigger is left out there and said): one node of
 * its own card's size right of it, several as a group right of the group. The copies are brought into view together; from the
 * menu or a key the drawing has the focus with the last copy active (with the list shown, its row), from the bar the focus
 * stays on Duplicate, as on Delete.
 */
function duplicateNodes(ids: readonly string[], from: 'bar' | 'menu' | 'key'): void {
  if (!editing.value || ids.length === 0) {
    return
  }

  const node = ids.length === 1 ? drawable(shownGraph.value).nodes.find((one) => one.id === ids[0]) : undefined
  const at = ids.length === 1 ? placeOf(ids[0]!, node === undefined ? undefined : cardSize(node)) : groupPlace(ids)
  const copies = edits.duplicate(ids, at)

  if (copies === null || copies.length === 0) {
    return
  }

  const copy = copies[copies.length - 1]!

  void nextTick(() => {
    drawing.value?.revealGroup(copies)

    if (from !== 'bar' && drawing.value?.focusDrawing() !== true) {
      rows.value?.focusRow(copy)
    }
  })
}

/**
 * The panel for several's Duplicate: as the bar's, the focus stays on the button while the copies are several. When the copies
 * are one node (a trigger among the chosen is left out), the panel for several is gone, and the focus goes to the heading of that
 * node's panel.
 */
function duplicateFromPanel(): void {
  duplicateNodes(edits.chosen.value, 'bar')

  void nextTick(() => {
    if (edits.chosen.value.length === 1) {
      panel.value?.focus()
    }
  })
}

/** Ctrl+D: the chosen nodes are duplicated, or the status line says to choose one. */
function duplicateChosen(): void {
  if (edits.chosen.value.length === 0) {
    edits.say(duplicateTip(null, false))
  } else {
    duplicateNodes(edits.chosen.value, 'key')
  }
}

/** Rename (F2 and the menu): the node chosen, the focus in the panel's id field with its text selected, where the rename is typed. */
function renameNode(id: string): void {
  edits.choose([id])
  void nextTick(() => {
    panel.value?.focusId()

    if (document.activeElement instanceof HTMLInputElement) {
      document.activeElement.select()
    }
  })
}

/** F2: the chosen node is renamed; with several the status line says to rename one at a time, with none to choose one. */
function renameChosen(): void {
  if (selected.value !== null) {
    renameNode(selected.value)
  } else {
    edits.say(edits.chosen.value.length > 1 ? RENAME_ONE : CHOOSE_FIRST)
  }
}

/** The clipboard of nodes, kept in this tab and never sent (graph/clipboard.ts). */
const clipboard = useClipboard()

/**
 * Copies the nodes (6.1: everyone who may view copies): the graph as shown, unsaved edits included, and the cards' places as
 * they are, with the flow and the open version they come from; the status line says what was copied. Nothing is edited and
 * nothing is sent. The focus stays where it was; from a menu `nodeAction` gives it back as Escape does. With none of the
 * nodes found (nothing chosen) Ctrl+C says to choose one; the bar's and the panel's Copy are inert then.
 */
function copyNodes(ids: readonly string[], from: 'bar' | 'menu' | 'key' | 'panel'): void {
  const open = version.value
  const clip = open === null ? null : clipOf(shownGraph.value, ids, positions.value, { flow: { slug: props.slug, name: flowName.value }, version: { id: open.id, number: open.number } })

  if (clip === null) {
    if (from === 'key') {
      edits.say(copyTip(null))
    }

    return
  }

  clipboard.copy(clip)
  edits.say(copiedWords(clip.nodes.map((node) => node.id), clip.source))
}

/** Where a clip comes from, as the words of a paste say it: null for the version open here (`sourceWords`). */
function sourceOf(clip: Clip): string | null {
  return version.value === null ? null : sourceWords(clip.source, { slug: props.slug, version: version.value.id })
}

/**
 * Pastes what is copied (6.7), for one who may edit, as one edit (`edits.paste`): the nodes and the connections among them,
 * with new ids where theirs are taken, a trigger left out and said. The group keeps its shape and is moved down until clear
 * of the other cards (`placeAdded`): with its middle at `point` (the canvas's menu, as Add a node here); else right of the box
 * of the nodes `beside` (the choice, or a node's menu's nodes), or with none in the middle of what the drawing shows. The
 * pasted are chosen and brought into view together; from a menu or a key the drawing has the focus with the last pasted card
 * active (with the list shown, its row), from the bar the focus stays on Paste. With nothing copied Ctrl+V says how to copy,
 * and the bar and the menus, inert, do nothing. Answers whether anything was pasted: a trigger alone is said and pastes
 * nothing, and then the caller keeps or gives back the focus.
 */
function pasteAt(where: { point: { x: number; y: number } } | { beside: readonly string[] }, from: 'bar' | 'menu' | 'key' | 'canvas'): boolean {
  const clip = clipboard.clip.value

  if (!editing.value) {
    return false
  }

  if (clip === null) {
    if (from === 'key') {
      edits.say(nothingCopiedKey(keys))
    }

    return false
  }

  const made = pastedInto(shownGraph.value, clip)
  const boxes = [...drawnBoxes().values()]
  const at =
    'point' in where ? placeAdded(made.size, boxes, null, where.point) : placeAdded(made.size, boxes, boxOf(where.beside), drawing.value?.centre() ?? middleOf(boxes))
  const pasted = edits.paste(made, at, sourceOf(clip))

  if (pasted === null || pasted.length === 0) {
    return false
  }

  const last = pasted[pasted.length - 1]!

  void nextTick(() => {
    drawing.value?.revealGroup(pasted)

    if (from !== 'bar' && drawing.value?.focusDrawing() !== true) {
      rows.value?.focusRow(last)
    }
  })

  return true
}

/** The tooltip of the bar's Paste: what it would paste, or that nothing is copied. */
const pasteSaid = computed(() => {
  const clip = clipboard.clip.value

  return clip === null ? NOTHING_COPIED : pasteName(clip.nodes.map((node) => node.id), sourceOf(clip))
})

/** The canvas's Paste for one who may edit: what it would paste, or why it cannot; null for any other reader. */
const canvasPaste = computed(() => {
  if (!editing.value) {
    return null
  }

  return clipboard.clip.value === null ? { words: 'Paste', reason: NOTHING_COPIED } : { words: pasteSaid.value, reason: null }
})

/** How many nodes the bar's Delete, Duplicate and Copy act on. */
const chosenCount = computed(() => edits.chosen.value.length)
/**
 * Duplicate stands on the bar for one who may edit; a trigger alone is not copied, and the tooltip says why. A group copies all
 * but its trigger, as its menu's item does.
 */
const canDuplicate = computed(() => (chosenCount.value > 1 ? true : selectedNode.value !== null && selectedNode.value.trigger !== true))
/** The tooltips of Delete, Duplicate and Copy: for several, the words that name the buttons (`Delete 3 nodes`). */
const deleteSaid = computed(() => (chosenCount.value > 1 ? barName('Delete', chosenCount.value) : deleteTip(selected.value)))
const duplicateSaid = computed(() => (chosenCount.value > 1 ? barName('Duplicate', chosenCount.value) : duplicateTip(selected.value, selectedNode.value?.trigger === true)))
const copySaid = computed(() => (chosenCount.value > 1 ? barName('Copy', chosenCount.value) : copyTip(selected.value)))

// The menus (6.5): one open at a time, a node's or the canvas's. `from` says what opened a node's (the drawing, or a row
// of the list) and `opener` what had the focus, given back on Escape and Tab; the canvas's gives it to the drawing. The
// canvas's `point` is where the drawing was right-clicked, in the drawing's own coordinates. A node's `id` is the node it was
// opened on, `ids` the nodes it acts on: that node alone, or the whole choice of several it was opened on.
type MenuState =
  | { kind: 'node'; id: string; ids: readonly string[]; at: { x: number; y: number }; from: 'drawing' | 'list'; opener: HTMLElement | null }
  | { kind: 'canvas'; at: { x: number; y: number }; point: { x: number; y: number }; opener: HTMLElement | null }

const menu = ref<MenuState | null>(null)
/** Who reads the page, as 6.1 says: one who may edit, one who may only arrange, one who may only look. */
const reader = computed<Reader>(() => (editing.value ? 'edit' : canChange.value ? 'arrange' : 'view'))
const menuNode = computed(() => {
  const open = menu.value

  return open?.kind === 'node' ? (shownGraph.value.nodes.find((node) => node.id === open.id) ?? null) : null
})
/** The items of a node's menu on these nodes, for the reader: of how many are triggers, and of their connections, each counted once. */
function itemsOf(ids: readonly string[]): ReturnType<typeof nodeMenu> {
  const triggers = shownGraph.value.nodes.filter((node) => ids.includes(node.id) && node.trigger === true).length
  const connections = shownGraph.value.edges.filter((edge) => ids.includes(edge.from) || ids.includes(edge.to)).length

  return nodeMenu({ ids, triggers, connections }, reader.value, clipboard.clip.value !== null, keys)
}

const menuItems = computed(() => (menu.value?.kind === 'node' && menuNode.value !== null ? itemsOf(menu.value.ids) : []))

/**
 * A node's menu (6.3). Opened on a card of a choice of several, it keeps the choice and is the menu of all of it, for every
 * reader: each has Copy of the group (6.1). Opened on a card outside the choice, it chooses that card alone first. The
 * canvas's menu leaves the choice as it is.
 */
function openMenu(request: MenuRequest): void {
  const held = document.activeElement instanceof HTMLElement ? document.activeElement : null

  if (request.kind === 'canvas') {
    menu.value = { kind: 'canvas', at: request.at, point: request.point, opener: held }

    return
  }

  menu.value = { kind: 'node', id: request.id, ids: menuIds(request.id), at: request.at, from: 'drawing', opener: held }
}

/**
 * The nodes a node's menu opened on `id` acts on (6.3): the whole choice, when `id` is one of a choice of several, since every
 * reader's menu of several holds Copy (6.1); else `id` alone, which is then chosen alone (a card outside the choice). One who
 * may edit is read as one who may only arrange until the registry has come: a card of several then has the arranger's menu of
 * the group, Copy alone, which closes when the registry comes, and the choice stays.
 */
function menuIds(id: string): string[] {
  const chosen = edits.chosen.value
  const ids = chosen.length > 1 && chosen.includes(id) ? [...chosen] : [id]

  if (ids.length === 1) {
    edits.choose(ids)
  }

  return ids
}

/**
 * A row's ⋯ asks for its node's menu: it stands under the button, its left edge at the button's (menuPlace moves it left to
 * lie inside the window, so at 375 px it ends at the right edge), and the node is chosen without the focus moving; on a chosen
 * row of several it is the menu of all of them, and the choice stays, as on the drawing (`menuIds`). Pressed
 * again while its menu is open, the ⋯ closes it, as a menu button does, and has the focus (Safari gives none to a button pressed).
 */
function openListMenu(id: string, opener: HTMLElement): void {
  if (menu.value?.kind === 'node' && menu.value.from === 'list' && menu.value.opener === opener) {
    menu.value = null
    opener.focus()

    return
  }

  const box = opener.getBoundingClientRect()

  menu.value = { kind: 'node', id, ids: menuIds(id), at: { x: box.left, y: box.bottom }, from: 'list', opener }
}

/** The focus goes back to what opened the menu: the drawing, its active card as it was, or the element that had it. */
function giveBack(from: MenuState): void {
  if ((from.kind === 'canvas' || from.from === 'drawing') && drawing.value?.focusDrawing() === true) {
    return
  }

  from.opener?.focus()
}

/**
 * Escape and Tab give the focus back to the opener, and so does what moves the page under the menu (a wheel, PageUp,
 * PageDown, a resize), before the page moves; a press outside leaves it where the press put it.
 */
function closeMenu(how: CloseHow): void {
  const was = menu.value
  menu.value = null

  if (was !== null && how !== 'outside') {
    giveBack(was)
  }
}

/** A node's action: the menu closes first, then the action acts on its node. */
function nodeAction(action: NodeAction): void {
  const was = menu.value

  if (was === null || was.kind !== 'node') {
    return
  }

  menu.value = null

  // A menu of several offers neither Open settings nor Rename (6.5); its other items act on every node it was opened on.
  if (action === 'open') {
    choose(was.id)
  } else if (action === 'rename') {
    renameNode(was.id)
  } else if (action === 'copy') {
    copyNodes(was.ids, 'menu')
    giveBack(was)
  } else if (action === 'paste') {
    // A paste that made nothing (a trigger alone, said) gives the focus back as Escape does; one that pasted puts it on them.
    if (!pasteAt({ beside: was.ids }, 'menu')) {
      giveBack(was)
    }
  } else if (action === 'duplicate') {
    duplicateNodes(was.ids, 'menu')
  } else if (action === 'disconnect') {
    edits.disconnectAll(was.ids)
    giveBack(was)
  } else if (action === 'delete') {
    deleteChosen('menu', was.ids)
  } else {
    // An action with no branch of its own fails the types here, rather than falling through to another.
    const none: never = action
    void none
  }
}

/** The canvas's menu adds a node of the type where the drawing was right-clicked; the menu closes first. */
function canvasAdd(type: string): void {
  const was = menu.value

  if (was === null || was.kind !== 'canvas') {
    return
  }

  menu.value = null
  addAt(type, was.point)
}

/**
 * The canvas's Paste, Fit to view and Tidy up: the menu closes, the action acts, and the focus goes to the drawing. Paste puts
 * the group's middle where the drawing was right-clicked.
 */
function canvasAction(action: CanvasAction): void {
  const was = menu.value

  if (was?.kind !== 'canvas') {
    return
  }

  menu.value = null

  if (action === 'paste') {
    pasteAt({ point: was.point }, 'canvas')
  } else if (action === 'fit') {
    drawing.value?.fit()
  } else if (action === 'tidy') {
    tidyUp()
  } else {
    // An action with no branch of its own fails the types here, rather than falling through to another.
    const none: never = action
    void none
  }

  drawing.value?.focusDrawing()
}

// The menu's node leaves the graph shown (an answer read again): the menu closes and the focus goes to the drawing; with the
// list shown, to the ⋯ that opened it where it is still there, else to the list, in the column where the keys act.
watch(
  () => menu.value?.kind === 'node' && menuNode.value === null,
  (gone) => {
    const was = menu.value

    if (!gone || was === null) {
      return
    }

    menu.value = null

    if (drawing.value?.focusDrawing() !== true) {
      if (was.opener?.isConnected === true) {
        was.opener.focus()
      } else {
        rows.value?.focusRow(null)
      }
    }
  },
)

// Another version opened under an open menu (Alt+Left typed in it goes back), or the reader changed (an answer read again):
// what the menu offers was for the page as it was, so it closes, and the focus is given back as Escape gives it.
watch([() => version.value?.id, reader], () => {
  if (menu.value !== null) {
    closeMenu('escape')
  }
})

/** After an Undo or a Redo: the panel's rename note goes; a node's settings are drawn again from its config, with what could not be sent forgotten; a tidy fits the view. */
function done(entry: Entry<unknown> | null): void {
  if (entry === null) {
    return
  }

  renamed.value = null

  if (entry.kind === 'settings' && entry.joins !== null) {
    const node = entry.joins.node
    unsendable.value = new Map([...unsendable.value].filter(([id]) => id !== node))
    formEpoch.value++
  }

  if (entry.kind === 'tidy') {
    fitAfterDraw()
  }
}

/**
 * The keys of the graph's column (Delete, Backspace, Ctrl+Z, Ctrl+Shift+Z, Ctrl+Y), heard on its section only and never in a
 * field, a menu or a dialog (graph/keys.ts), F2, Ctrl+D and Ctrl+C on the chosen nodes, and Ctrl+V beside them. One refused
 * says why, in the status line, as the reader may see. Ctrl+C is the browser's while text of the page is selected.
 */
function onKey(event: KeyboardEvent): void {
  const selection = (window.getSelection()?.toString() ?? '') !== ''
  const waiting = mayEdit.value && !editing.value
  const found = keyCommand(event, keyTargetOf(event.target), mac, { history: editing.value || canChange.value, edit: editing.value, waiting, selection })

  if (found === null) {
    return
  }

  if ('refuse' in found) {
    if (version.value?.can.edit === true && !version.value.readable) {
      edits.say(REFUSED.unreadable)
    } else if (version.value?.can.edit !== true) {
      edits.say(REFUSED.view)
    } else {
      // Every state of the registry but `loading` in which the types are not there (forbidden, missing, failed) is "could not be read".
      edits.say(registry.state.value === 'loading' ? REFUSED.reading : REFUSED.unread)
    }

    // Ctrl+D is the browser's bookmark; taken from it only where it is refused here.
    if (found.refuse === 'duplicate') {
      event.preventDefault()
    }

    return
  }

  event.preventDefault()

  if (found.run === 'undo') {
    undo()
  } else if (found.run === 'redo') {
    redo()
  } else if (found.run === 'rename') {
    renameChosen()
  } else if (found.run === 'duplicate') {
    duplicateChosen()
  } else if (found.run === 'copy') {
    copyNodes(edits.chosen.value, 'key')
  } else if (found.run === 'paste') {
    pasteAt({ beside: edits.chosen.value }, 'key')
  } else if (found.run === 'delete') {
    if (edits.chosen.value.length === 0) {
      edits.say(deleteTip(null))
    } else {
      deleteChosen('key')
    }
  }
}

/** The bar's Undo and Redo. */
const historyShown = computed(() => editing.value || canChange.value)
const undo = () => done(edits.undo())
const redo = () => done(edits.redo())

/** Whether the width is the one at which the panel scrolls on its own (Tailwind's `lg`), followed as it changes. */
const wideQuery = typeof window.matchMedia === 'function' ? window.matchMedia(WIDE) : null
const wide = ref(wideQuery?.matches ?? false)
const followWidth = (event: MediaQueryListEvent) => {
  wide.value = event.matches
}
wideQuery?.addEventListener('change', followWidth)
onBeforeUnmount(() => wideQuery?.removeEventListener('change', followWidth))

const asList = ref(opensAsList(typeof window.matchMedia === 'function' ? (query) => window.matchMedia(query) : undefined))
const toList = ref<HTMLButtonElement | null>(null)
const toDrawing = ref<HTMLButtonElement | null>(null)

/** The switch that was pressed goes with the view it left, so focus moves to the one that takes its place. */
function show(list: boolean): void {
  asList.value = list
  void nextTick(() => (list ? toDrawing.value : toList.value)?.focus())
}

// The problems shown are the refusal's while it holds, else the check's: one source for the list, the line and its tone.
const lineState = computed(() => (refused.value === null ? checkState.value : 'checked'))
const lineValid = computed(() => refused.value === null && checkValid.value)
const problemList = computed(() => {
  if (refused.value !== null) {
    return checkProblems(shownGraph.value, refused.value.nodes, refused.value.problems)
  }

  return isEdited.value && checkState.value === 'checked' ? checkProblems(shownGraph.value, check.nodes.value, check.problems.value) : []
})
const sentence = computed(() =>
  version.value === null
    ? ''
    : checkSentence(
        {
          edited: isEdited.value,
          readable: version.value.readable,
          state: lineState.value,
          problemCount: problemList.value.length,
          valid: lineValid.value,
          sentence: check.sentence.value,
        },
        shownGraph.value,
      ),
)
/** The sentence is in the failing tone when the check could not be made or its answer was that the graph is not valid. */
const failing = computed(() => ['ended', 'refused', 'failed'].includes(lineState.value) || (lineState.value === 'checked' && !lineValid.value))
/** The tick says a graph is valid: the stored one when this application can read it, an edited one when the check said so. */
const sentenceValid = computed(() =>
  version.value !== null && version.value.readable && (!isEdited.value || lineState.value === 'idle' || (lineState.value === 'checked' && problemList.value.length === 0 && lineValid.value)),
)
const troubled = computed(() => ['refused', 'ended', 'failed'].includes(layout.state.value))

const tool = 'h-[30px] cursor-pointer border-0 border-l border-solid border-line bg-surface px-2.5 text-[13px] text-ink'
</script>

<template>
  <!-- The page's one bar, as the mockup has it: the breadcrumb and heading, the version picker with its state, where the
       flow stands, and at the right what saving says and its buttons; it wraps when it must. -->
  <div class="flex flex-none flex-wrap items-center gap-x-4 gap-y-2.5 border-b border-line bg-surface px-gutter py-2.5 lg:px-5">
    <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
      <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
      <span aria-hidden="true" class="text-line-strong">/</span>
      <RouterLink :to="versionsPath" class="min-w-0 break-words text-muted no-underline">{{ flowName }}</RouterLink>
      <span aria-hidden="true" class="text-line-strong">/</span>
      <h1 class="m-0 min-w-0 break-words text-base font-semibold leading-6 text-ink">{{ flowName }}, version {{ number }}</h1>
      <VersionHash :hash="version?.hash ?? null" />
    </nav>
    <form v-if="list.data.value && list.data.value.versions.length > 0" class="flex max-w-full items-center gap-2.5" @submit.prevent="open">
      <label :for="pickerId" class="sr-only">Version</label>
      <select
        :id="pickerId"
        v-model="picked"
        class="h-8 min-w-0 cursor-pointer rounded-lg border border-line-strong bg-surface px-2 text-ink"
      >
        <option v-if="summary === null" value="" disabled>Choose a version</option>
        <option v-for="option in list.data.value.versions" :key="option.id" :value="String(option.number)">{{ versionOption(option) }}</option>
      </select>
      <button type="submit" class="primary-action h-8 px-3">Open</button>
      <StateBadge v-if="summary" :state="summary.state" />
    </form>

    <!-- Where the flow stands; the dot beside it, when it is edited, only repeats the words. -->
    <p v-if="version" class="m-0 flex min-w-0 flex-[1_1_280px] items-center gap-2 text-muted">
      <span v-if="isEdited" aria-hidden="true" class="size-2 flex-none rounded-full bg-warn" />
      <span class="min-w-0 break-words">{{ standing(version, isEdited) }}</span>
    </p>

    <!-- Saving: for one who may edit a version this application can run. The button is never `disabled` (a disabled
         button cannot be reached by keyboard and cannot say why): it says it cannot save, and the line beside it why.
         Drawn for one who may activate even once the version is the active one: the status line that says it was
         activated is in here, and one who may not edit would otherwise lose it with the button. Drawn as well for one
         who may only evaluate. Drawn too while the page has words about an activation: one who lost every right
         meanwhile is told so here, though nothing else in the group is left to draw. Kept through Activate's read too:
         the read may take every right away before those words are set, and a status line drawn anew already holding
         its words is not heard as one that was there when they came. -->
    <div v-if="mayEdit || version?.can.activate || mayEvaluate || draftSaid !== null || activated !== '' || reading" class="ml-auto flex min-w-0 flex-wrap items-center justify-end gap-x-5 gap-y-2">
      <p role="status" :class="activated === '' && saidOfSave === '' && otherAnswer === null ? 'sr-only' : ['m-0 min-w-0 break-words text-[13px]', activated === '' && saidFailing ? 'text-fail-ink' : 'text-muted']">
        {{ activated === '' ? saidOfSave : activated }}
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
          :aria-disabled="draftWhy !== null || drafting ? 'true' : undefined"
          :aria-describedby="draftWhy !== null ? draftReasonId : undefined"
          class="h-8 rounded-lg border border-solid px-3 font-medium"
          :class="draftWhy === null && !drafting ? 'cursor-pointer border-line-strong bg-surface text-ink' : 'cursor-not-allowed border-line-strong bg-badge text-muted'"
          @click="draftNow"
        >
          {{ drafting ? 'Drafting…' : DRAFT_BUTTON }}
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
      <button
        v-if="isEdited"
        type="button"
        class="h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-ink"
        @click="discard"
      >
        Discard edits
      </button>
      <div v-if="mayEdit" class="flex min-w-0 flex-wrap items-center justify-end gap-x-2 gap-y-1">
        <button v-if="isEdited && !noteOpen" type="button" class="h-8 cursor-pointer border-0 bg-transparent px-1 font-medium text-ink underline underline-offset-2" @click="openNote">
          Add a note
        </button>
        <p v-if="reason !== null" :id="reasonId" class="m-0 min-w-0 break-words text-[13px] text-muted">{{ reason }}</p>
        <button
          type="button"
          :aria-disabled="reason !== null ? 'true' : undefined"
          :aria-describedby="reason !== null ? reasonId : undefined"
          class="h-8 rounded-lg border border-solid px-3 font-medium"
          :class="reason === null ? 'cursor-pointer border-accent bg-accent text-surface' : 'cursor-not-allowed border-line-strong bg-badge text-muted'"
          @click="saveNow"
        >
          Save as version {{ nextN }}
        </button>
      </div>
    </div>

    <!-- The note of the save: a row of its own under the bar's buttons. It is drawn while edited, so an Undo back to the version shown hides it and its text stays. -->
    <div v-if="mayEdit && isEdited && noteOpen" class="flex min-w-0 basis-full flex-col gap-1">
      <label :for="noteId" :class="labelClass">Note for version {{ nextN }}</label>
      <input :id="noteId" ref="noteInput" v-model="note" type="text" maxlength="2000" autocomplete="off" :aria-describedby="`${noteId}-help`" :class="[controlClass, borderOf(false)]" />
      <p :id="`${noteId}-help`" :class="[noteClass, 'text-muted']">Shown with the version on the versions' page (optional). At most 2,000 characters.</p>
    </div>
  </div>

  <!-- Kept while the version may be activated by this reader, not only while it is not active: a refusal that says the
       version was activated meanwhile is read again behind the dialog, and must not take the dialog away. -->
  <ActivateVersion v-if="version?.can.activate" ref="activateDialog" @activated="wasActivated" @refused="readAgain" />

  <EvaluateVersion v-if="version?.can.evaluate" ref="evaluateDialog" @started="wasStarted" />

  <!-- What the page says while it reads, or why it cannot show the version, stands in the bar's gutter. -->
  <div class="flex min-w-0 flex-col lg:min-h-0 lg:flex-1" :class="state === 'ready' ? '' : 'px-gutter py-5 lg:px-5'">
    <PageState :state="state" :message="list.state.value === 'ready' ? detail.message.value : list.message.value">
      <!-- The columns, as the mockup has them: from edge to edge, divided by lines and not framed as cards. From 1024 px
           they fill what the window leaves under the bar, to its bottom, and each scrolls on its own: the list of node
           types (for one who may edit), the drawing with the graph's line under it, and the node's panel. Narrower they
           stack in that order, the list of types folded under a button, and the document scrolls. -->
      <div v-if="version" class="flex min-w-0 flex-col lg:min-h-0 lg:flex-1 lg:flex-row lg:overflow-hidden">
        <!-- The list of node types: there from the start for one who may edit, while the registry is read, so the drawing
             beside it does not change its width once it has opened; gone if the registry cannot be read. -->
        <div v-if="typesColumn" class="flex min-w-0 flex-none flex-col border-b border-line bg-surface lg:border-b-0">
          <button
            type="button"
            :aria-expanded="typesOpen ? 'true' : 'false'"
            :aria-controls="typesId"
            class="flex min-h-11 cursor-pointer items-center gap-2 border-0 bg-surface px-gutter text-left font-medium text-ink lg:hidden"
            @click="typesOpen = !typesOpen"
          >
            <svg aria-hidden="true" width="10" height="6" viewBox="0 0 10 6" class="flex-none fill-none stroke-ink stroke-[1.6]" :class="typesOpen ? 'rotate-180' : ''">
              <path d="M1 1l4 4 4-4" />
            </svg>
            Add a node
          </button>
          <NodePalette
            :id="typesId"
            :registry="editing ? registry.data.value : null"
            class="relative min-h-0 flex-col gap-3.5 border-line px-3 py-3.5 lg:flex lg:w-[232px] lg:flex-1 lg:overflow-y-auto lg:border-r"
            :class="typesOpen ? 'flex border-t border-line lg:border-t-0' : 'hidden'"
            @add="addNode"
          />
        </div>

        <!-- Each column that scrolls on its own is positioned, so what is placed absolutely inside it (a line kept for a
             screen reader) is clipped and scrolled with it, and never makes the document taller. -->
        <section aria-label="The graph" class="relative flex min-w-0 flex-col bg-surface lg:min-h-0 lg:flex-1 lg:overflow-y-auto" @keydown="onKey">
          <!-- The drawing is one tab stop, a list of options; this says where the nodes are as a list too. -->
          <!-- Seen only while its button has focus; not-sr-only resets padding, so the padding is the paragraph's. -->
          <div v-if="!asList" class="sr-only focus-within:not-sr-only">
            <p class="m-0 border-b border-line px-4 py-2">
              This drawing is also a list of nodes: <button type="button" class="cursor-pointer border-0 bg-transparent p-0 font-medium text-ink underline" @click="show(true)">Show the nodes as a list</button>.
            </p>
          </div>

          <EditBar
            :history="historyShown"
            :deletes="editing"
            :duplicates="editing"
            :copies="reader !== 'view'"
            :pastes="editing"
            :undo-tip="edits.undoTip.value"
            :redo-tip="edits.redoTip.value"
            :delete-tip="deleteSaid"
            :duplicate-tip="duplicateSaid"
            :copy-tip="copySaid"
            :paste-tip="pasteSaid"
            :can-undo="edits.canUndo.value"
            :can-redo="edits.canRedo.value"
            :can-delete="chosenCount > 0"
            :can-duplicate="canDuplicate"
            :can-paste="clipboard.clip.value !== null"
            :count="chosenCount"
            :said="edits.said.value"
            :times="edits.saidTimes.value"
            :keys="keys"
            @undo="undo"
            @redo="redo"
            @delete="deleteChosen('bar')"
            @duplicate="duplicateNodes(edits.chosen.value, 'bar')"
            @copy="copyNodes(edits.chosen.value, 'bar')"
            @paste="pasteAt({ beside: edits.chosen.value }, 'bar')"
          />

          <!-- The mockup does not show it: said with the drawing, above it. -->
          <div v-if="!version.readable" class="flex-none border-b border-line px-4 py-2.5">
            <Unreadable :problems="version.problems" />
          </div>

          <!-- Vue Flow draws nothing in a box without a height: from 1024 px the drawing takes what the column leaves, and
               never less than 320 px (a shorter window scrolls the column); narrower, the page scrolls and the drawing is
               most of the window's height, at least 480 px. -->
          <div v-if="!asList" class="h-[max(480px,70dvh)] lg:h-auto lg:min-h-[320px] lg:flex-1">
            <GraphCanvas
              ref="drawing"
              :graph="shownGraph"
              :positions="positions"
              mode="canvas"
              :movable="canChange"
              :connectable="editing"
              :droppable="editing"
              :chosen="edits.chosen.value"
              :renaming="edits.renaming.value"
              :lit="null"
              :open-key="version.id"
              :started="startedLines"
              :started-to="versionsPath"
              :started-may="mayTrigger"
              @select="pick"
              @box="boxed"
              @open="choose"
              @moved="moved"
              @connect="connectPort"
              @connect-start="edits.say(CONNECTING.hint)"
              @connect-none="edits.say(CONNECTING.none)"
              @menu="openMenu"
              @drop-type="addAt"
            >
              <template #toolbar>
                <button v-if="canChange" type="button" :class="tool" @click="tidyUp">Tidy up</button>
                <button ref="toList" type="button" :class="tool" @click="show(true)">Show as a list</button>
              </template>
            </GraphCanvas>
          </div>

          <!-- From 1024 px its content does not count towards the page's height (contain: size): it scrolls inside. -->
          <div v-else class="flex flex-col gap-3 bg-ground p-3 lg:min-h-[320px] lg:flex-1 lg:overflow-y-auto lg:[contain:size]">
            <div class="flex justify-end">
              <button
                ref="toDrawing"
                type="button"
                class="h-[30px] cursor-pointer rounded-lg border border-line-strong bg-surface px-2.5 text-[13px] text-ink"
                @click="show(false)"
              >
                Show as a drawing
              </button>
            </div>
            <NodeList
              ref="rows"
              :graph="shownGraph"
              :chosen="edits.chosen.value"
              :started="startedLines"
              :started-to="versionsPath"
              :started-may="mayTrigger"
              menus
              :expanded="menu !== null && menu.kind === 'node' && menu.from === 'list' ? menu.id : null"
              @select="chooseRow"
              @menu="openListMenu"
            />
          </div>

          <!-- A node's menu, from the drawing or from a row's ⋯; drawn over the page, so it stands apart from both. The list's is roomy. -->
          <ContextMenu
            v-if="menu !== null && menu.kind === 'node' && menuNode !== null"
            :key="`${menu.id}:${menu.at.x}:${menu.at.y}`"
            :name="menu.ids.length > 1 ? menuName({ nodes: menu.ids.length }) : menuName({ node: menuNode.id })"
            :items="menuItems"
            :at="menu.at"
            :roomy="menu.from === 'list'"
            :toggle="menu.from === 'list' ? menu.opener : null"
            @choose="nodeAction($event as NodeAction)"
            @close="closeMenu"
          />
          <!-- The canvas's menu, from a right-click on bare ground or on a connection. -->
          <CanvasMenu
            v-if="menu !== null && menu.kind === 'canvas'"
            :key="`canvas:${menu.at.x}:${menu.at.y}`"
            :at="menu.at"
            :reader="reader"
            :may-arrange="canChange"
            :registry="editing ? registry.data.value : null"
            :paste="canvasPaste"
            :keys="keys"
            @add="canvasAdd"
            @choose="canvasAction"
            @close="closeMenu"
          />

          <div class="flex-none border-t border-line px-4 py-2 text-[13px]">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
              <div class="flex min-w-0 items-center gap-1.5">
                <svg
                  v-if="sentenceValid"
                  aria-hidden="true"
                  width="14"
                  height="14"
                  viewBox="0 0 14 14"
                  class="flex-none fill-none stroke-pass stroke-2 [stroke-linecap:round] [stroke-linejoin:round]"
                >
                  <path d="M2.5 7.5l3 3 6-7" />
                </svg>
                <!-- Its own status region, so a screen reader hears the check's answer as it changes. -->
                <span role="status" aria-label="The graph's state" class="min-w-0 break-words" :class="failing ? 'text-fail-ink' : ''">{{ sentence }}</span>
              </div>
              <!-- One element for the life of the drawing, so a screen reader hears each change of the layout's state. -->
              <p role="status" aria-label="Layout" class="m-0 ml-auto" :class="troubled ? 'text-fail-ink' : 'text-muted'">{{ layoutWords[layout.state.value] }}</p>
            </div>
            <!-- Five whole lines (5 x 20 px and 4 gaps of 2 px = 6.75rem), then the problems scroll on their own, so the
                 drawing keeps its place; a long one wraps. -->
            <ul
              v-if="problemList.length > 0"
              role="list"
              aria-label="Problems of the graph"
              tabindex="0"
              class="m-0 mt-2 flex max-h-[6.75rem] list-none flex-col gap-0.5 overflow-y-auto p-0 text-fail-ink"
            >
              <li v-for="(problem, i) in problemList" :key="i" class="min-w-0 break-words leading-5">
                <button
                  v-if="problem.node !== null"
                  type="button"
                  class="m-0 block min-w-0 max-w-full cursor-pointer break-words border-0 bg-transparent p-0 text-left text-[13px] leading-5 text-fail-ink underline underline-offset-2"
                  @click="choose(problem.node)"
                >
                  {{ problem.text }}
                </button>
                <template v-else>{{ problem.text }}</template>
              </li>
            </ul>
          </div>
        </section>

        <!-- On a wide screen the panel is the column at the window's right, as high as the drawing's, that scrolls on its
             own; it is then in the tab order, so a keyboard can scroll it. Its content does not count towards the
             page's height (contain: size), so a long panel never makes the page scroll. Narrower it stands under the
             drawing. -->
        <NodePanel
          v-if="selectedNode"
          ref="panel"
          :graph="shownGraph"
          :node="selectedNode"
          :scrolls="wide"
          :editing="editing"
          :notice="unread"
          :was="edits.origin(selectedNode.id)"
          :stored-has="version.graph.nodes.some((node) => node.id === selectedNode?.id)"
          :version-number="version.number"
          :held-skills="version.held_skills"
          :held-knowledge="version.held_knowledge"
          :started="selectedStarted"
          :started-may="mayTrigger"
          :unchecked="isEdited && checkUnanswered"
          :said="renameSaid"
          :epoch="formEpoch"
          :rename="renameSelected"
          class="lg:w-[clamp(340px,26vw,440px)] lg:flex-none lg:overflow-y-auto lg:[contain:size]"
          @select="choose"
          @go="choose"
          @leave="edits.seal()"
          @connect="connectSelected"
          @disconnect="disconnectSelected"
        >
          <!-- The loop over one id gives each form its own node's id for what it reports, also when it is the one that leaves. -->
          <template v-for="id in [selectedNode.id]" :key="`${id}-${formEpoch}`">
            <NodeForm
              v-if="editing"
              :node="selectedNode"
              :form="fieldsOf(registry.data.value, selectedNode.type)"
              :stored="version.graph"
              :was="edits.origin(selectedNode.id)"
              :version-number="version.number"
              :registry="registry.data.value"
              :knowledge="version.knowledge"
              :skills="version.skills"
              :held-skills="version.held_skills"
              :held-knowledge="version.held_knowledge ?? []"
              :graph="shownGraph"
              :problems="selectedNode.problems ?? []"
              @change="edits.setConfig(id, $event)"
              @invalid="(key: string, invalid: boolean) => flag(id, key, invalid)"
            />
          </template>
          <button
            type="button"
            class="h-8 cursor-pointer self-start rounded-lg border border-solid border-line-strong bg-surface px-3 font-medium text-fail-ink"
            @click="deleteChosen('panel')"
          >
            Delete this node
          </button>
          <p class="m-0 text-[13px] leading-[18px] text-muted">{{ panelFoot({ next: nextN, number: version.number, knowledge: version.knowledge }) }}</p>
        </NodePanel>
        <ChosenNodes
          v-else-if="chosenNodes.length > 1"
          :nodes="chosenNodes"
          :reader="reader"
          :scrolls="wide"
          class="lg:w-[clamp(340px,26vw,440px)] lg:flex-none lg:overflow-y-auto lg:[contain:size]"
          @choose="choose"
          @duplicate="duplicateFromPanel"
          @copy="copyNodes(edits.chosen.value, 'panel')"
          @delete="deleteChosen('panel')"
        />
        <NothingChosen
          v-else
          ref="nothing"
          :scrolls="wide"
          :reach="editing ? 'edit' : canChange ? 'arrange' : null"
          class="lg:w-[clamp(340px,26vw,440px)] lg:flex-none lg:overflow-y-auto lg:[contain:size]"
        />
      </div>
    </PageState>
  </div>
</template>
