<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue'
import { secondaryButtonClass } from '../style'
import { onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import CrumbSlash from '../components/CrumbSlash.vue'
import CanvasMenu from '../components/CanvasMenu.vue'
import ChosenNodes from '../components/ChosenNodes.vue'
import ContextMenu from '../components/ContextMenu.vue'
import EditBar from '../components/EditBar.vue'
import GraphCanvas from '../components/GraphCanvas.vue'
import KeptLine from '../components/KeptLine.vue'
import KeptState from '../components/KeptState.vue'
import NodeForm from '../components/NodeForm.vue'
import NodeList from '../components/NodeList.vue'
import NodePalette from '../components/NodePalette.vue'
import NodePanel from '../components/NodePanel.vue'
import NothingChosen from '../components/NothingChosen.vue'
import PageState from '../components/PageState.vue'
import StateBadge from '../components/StateBadge.vue'
import VersionActions from '../components/VersionActions.vue'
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
  panelHolder,
  readsRegistry,
  refusalShown,
  saveReason,
  shownVersion,
  standing,
  versionOption,
  waitsHint,
  WIDE,
  withProblems,
} from '../canvas'
import { useKept } from '../drafts/kept'
import { useListed } from '../drafts/listing'
import { KEPT, offered, standsForPage, type Offer } from '../drafts/offer'
import type { Entry as KeptEntry } from '../drafts/store'
import { useLeaving } from '../leaving'
import { canvasPlace, focusDrawn, focusHeading, leaveQuestion, useMedia } from '../navigation'
import { callOf, withCalls } from '../graph/calls'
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
import { keptOf, VERSION_SHAPE, withTaken, type KeptVersion } from '../graph/keptEdits'
import { keyCommand, keyTargetOf } from '../graph/keys'
import type { Entry } from '../graph/history'
import { menuName, nodeMenu, type CanvasAction, type CloseHow, type MenuRequest, type NodeAction, type Reader } from '../graph/menus'
import { pastedInto } from '../graph/paste'
import { missing, place, placeAdded, tidy } from '../graph/place'
import { layoutTroubled, layoutWords, useLayoutSave } from '../graph/save'
import { renamedWords } from '../graph/panelWords'
import { readersOf } from '../graph/reads'
import { announce, savedWords, saveWords, takeAnnouncement, useVersionSave } from '../graph/saveVersion'
import { CARD_BASE, CARD_PORT_ROW, CARD_WIDTH, cardSize, drawable, type Positions } from '../graph/shape'
import { labelClass, controlClass, borderOf, noteClass, borderedOffClass, primaryOnClass } from '../components/fields/style'
import { fieldsOfNode } from '../components/fields/values'
import { boxHeld, heldAsIn, moveNode, ofNode, renamedKey, renamedTexts, type Sides, type Unsent } from '../components/fields/unsent'
import { NOTE } from '../limits'
import { useResource, type ResourceState } from '../resource'
import { noReturnsHeld } from '../returns'
import { canvasLine, type CanvasLine } from '../trigger'
import { triggerOffLine, triggerOnLine } from '../versions/activate'
import { takeDrafted } from '../versions/documents'
import { fieldsOf, startingConfig } from '../registry'
import type { Callers, Field, FlowShown, Registry, VersionDetail, VersionSummary } from '../types'
import { compare, has, same } from '../plain'
import EvaluationMark from '../components/EvaluationMark.vue'

const props = defineProps<{ slug: string; number: string }>()
const router = useRouter()

// The address names the version by its number; the API by its id, which the flow's list of versions gives.
const list = useResource<{ flow: { slug: string; name: string }; versions: VersionSummary[]; callers?: Callers }>(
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
    const failure = await router.push(canvasPlace(props.slug, picked.value))

    // The reader stayed (the question on leaving was answered "no"): the picker shows the version it is on again.
    if (failure) {
      picked.value = summary.value === null ? '' : String(summary.value.number)
    }
  }
}

const layout = useLayoutSave(() => version.value?.id ?? null)
/** Whether the reader is one who may edit this version, and this application can run it. */
const allowed = computed(() => version.value?.can.edit === true && version.value.readable)

// While kept edits of this version wait for an answer it is drawn as for one who may not change it. One who may edit
// does so once the registry is read: until it has arrived, and if it cannot be read, the panel is the read-only one.
const canChange = computed(() => version.value?.can.change === true && kept.answered.value)
const mayEdit = computed(() => allowed.value && kept.answered.value)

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
  formOf,
})
const positions = edits.positions
/**
 * The node the panel shows and the commands of one node act on: the one chosen, or null with none or several chosen (the
 * panel then shows `ChosenNodes` for several and `NothingChosen` for none).
 */
const selected = computed(() => (edits.chosen.value.length === 1 ? edits.chosen.value[0]! : null))

// The edited copy is sent to be checked after each edit; for one who may not edit there is no edit, so nothing is sent.
const isEdited = computed(() => mayEdit.value && edits.isEdited.value)
/** Whether the version shown has been edited since it was opened: what is said of the edits then keeps its place after an Undo back to it. */
const wasEdited = ref(false)
watch(isEdited, (edited) => {
  wasEdited.value ||= edited
})
const undone = computed(() => wasEdited.value && !isEdited.value)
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
  await focusDrawn(noteInput)
}

/** Puts the text in the note's row, which an empty one closes. */
function putNote(text: string): void {
  note.value = text
  noteOpen.value = text !== ''
}

// A save the server refused with problems speaks for the graph that was sent, until the next edit; then the check does.
const save = useVersionSave({
  slug: () => props.slug,
  from: () => (allowed.value ? (version.value?.id ?? null) : null),
  graph: () => edits.graph.value,
  positions: () => positions.value,
  note: () => note.value,
})
const refused = computed(() => refusalShown(save.refusal.value, edits.graph.value))

// What is drawn and shown: the stored graph, or the edited copy with what the check answered about its nodes, or with
// what the refusal of a save said of them.
const shownGraph = computed(() => {
  const base = edits.graph.value ?? version.value?.graph ?? { nodes: [], edges: [] }
  const called = withCalls(base, (node) => version.value?.calls?.find((call) => call.node === edits.origin(node.id)))
  const checked = isEdited.value && check.answer.value !== null ? withChecked(called, check.answer.value) : called

  return refused.value === null ? checked : withProblems(checked, refused.value.nodes)
})
const registry = useResource<Registry>(() => (readsRegistry(version.value ?? null) ? 'registry' : null))
const typesRead = computed(() => registry.state.value === 'ready' && registry.data.value !== null)
const editing = computed(() => mayEdit.value && typesRead.value)
/** The fields of a node, by which a rename, a duplicate and a paste carry the settings that name a node. */
function formOf(type: string, config: Record<string, unknown>): Field[] {
  return fieldsOfNode(registry.data.value, type, config)
}
/**
 * The column of node types, from which a node is added: for one who may edit, while the registry is read and once it
 * has been; it goes if the registry cannot be read, as the panel's controls do.
 */
const typesColumn = computed(() => mayEdit.value && (registry.state.value === 'loading' || editing.value))
/** Narrower than 1024 px the list of types is folded under a button, closed at first. */
const typesOpen = ref(false)
const typesId = useId()
/** Said beside the read-only panel of one who may edit when the form could not be drawn: the registry failed or was refused. */
const unread = computed(() => formUnread(allowed.value, registry.state.value))

// The fields of each node's form that hold what cannot be sent; the whole set goes with the edits.
const unsendable = shallowRef<ReadonlyMap<string, ReadonlySet<string>>>(new Map())

function flag(node: string, key: string, invalid: boolean): void {
  unsendable.value = markInvalid(unsendable.value, node, key, invalid)
}

/** The texts those fields show, kept while another node is chosen; another map goes in where the record above goes. */
const unsent = ref<Unsent>(new Map())

/**
 * Puts what is left of the texts in their place, each under the key `as` gives it, with the form drawn again from them: a
 * box still drawn would write its text back.
 */
function putTexts(texts: Unsent, as?: (key: string) => string): void {
  heldAsIn(unsent.value, texts, as)
  unsent.value = texts
  formEpoch.value++
}

/** Takes the texts of the nodes away. */
function dropTexts(nodes: readonly string[]): void {
  const left = new Map(unsent.value)

  nodes.forEach((id) => moveNode(left, id, null))
  putTexts(left)
}

/** The texts on both sides of each rename, by what the history holds of the graph after it. */
const renames = new WeakMap<object, Sides>()

/** The texts follow a rename as the settings of every node do; its Undo and Redo give back those nobody typed in since. */
function renameTexts(from: string, to: string, after: object): void {
  const before = new Map(unsent.value)
  const now = renamedTexts(unsent.value, from, to, shownGraph.value.nodes, formOf, renames.get(after))

  renames.set(after, { here: new Map(now), there: before })

  if (now !== unsent.value) {
    putTexts(now, (key) => renamedKey(key, from, to))
  }
}

const idsShown = (): string[] => shownGraph.value.nodes.map((node) => node.id)

// A node removed takes its texts away.
watch(idsShown, (now, before) => {
  const gone = before.filter((id) => !now.includes(id))

  if ([...unsent.value.keys()].some((key) => gone.some((id) => ofNode(key, id)))) {
    dropTexts(gone)
  }
})

/** Changes when the page forgets which fields hold what cannot be sent: the form is then drawn again from the config, so what the fields show and what the page holds agree. */
const formEpoch = ref(0)

/** Starts the record of those fields and of their texts anew, with the texts given if any, and draws the form again from it. */
function resetTexts(texts: Unsent = new Map()): void {
  unsendable.value = new Map()
  unsent.value = texts
  formEpoch.value++
}

watch(
  () => version.value?.id ?? null,
  () => {
    resetTexts()
    continuing.value = false
  },
)

const nextN = computed(() => nextNumber(list.data.value?.versions ?? []))

/** Under what the browser keeps the edits of a version of this flow. */
const draftOf = (id: number): string => `${props.slug}/${id}`
const newest = computed(() => list.data.value?.versions.find((one) => one.number === nextN.value - 1) ?? null)

/** What of the page's edits is kept; the same object while it says the same, so nothing is written again for a card moved. */
const held = computed((was: KeptVersion | null | undefined): KeptVersion | null => {
  const now = allowed.value ? keptOf(edits, note.value, unsent.value) : null

  return was && now !== null && same(was, now) ? was : now
})
/** The version the page has drawn. Until it is the one last read, edits that go from the page go by the reading and not by the person. */
let arrived: VersionDetail | null = null

const kept = useKept<KeptVersion>({
  place: 'version',
  id: () => (version.value === null ? null : draftOf(version.value.id)),
  shape: VERSION_SHAPE,
  name: () => `${flowName.value}, version ${version.value?.number}`,
  of: () => flowName.value,
  to: () => router.resolve(canvasPlace(props.slug, version.value?.number ?? props.number)).fullPath,
  against: () => (newest.value === null ? null : String(newest.value.id)),
  held: () => held.value,
  mine: () => version.value !== null && arrived === version.value,
})
const drafts = useListed()

/** The kept edits of the version this address names where the page cannot draw it as theirs: it is gone, or refused. */
const lost = computed((): { entry: KeptEntry; offer: Offer }[] => {
  if (state.value === 'loading' || state.value === 'failed') {
    return []
  }

  const here = router.resolve(canvasPlace(props.slug, props.number)).fullPath
  const listed = list.state.value === 'ready' ? (list.data.value?.versions ?? []) : []
  const refused = state.value === 'forbidden'

  return drafts.value.flatMap((entry) => {
    const there = listed.some((one) => draftOf(one.id) === entry.id)

    // A version that is drawn has its lines from what it reads.
    if (entry.place !== 'version' || entry.to !== here || (state.value === 'ready' && there)) {
      return []
    }

    const exists = refused && (there || list.state.value === 'forbidden')

    return [{ entry, offer: offered(entry, { shape: VERSION_SHAPE, exists, mayChange: !refused, against: null }) }]
  })
})

/** The line of this version's kept edits, one for each other version of the flow that has some, then those of one that is gone. */
const keptLines = computed((): { entry: KeptEntry; offer: Offer }[] => {
  const shown = version.value

  if (shown === null || newest.value === null) {
    return lost.value
  }

  const now = { shown: draftOf(shown.id), newest: { id: String(newest.value.id), number: newest.value.number }, next: nextN.value }
  const own = kept.found.value
  const others = drafts.value.flatMap((entry) => {
    const of = entry.place === 'version' && entry.id !== now.shown ? list.data.value?.versions.find((one) => draftOf(one.id) === entry.id) : undefined

    // The line only leads to that version, whose page then says whether its edits can be continued.
    return of === undefined ? [] : [{ entry, offer: offered(entry, { shape: entry.shape, exists: true, mayChange: true, against: { ...now, draft: of.number } }) }]
  })

  const mine =
    own === null ? [] : [{ entry: own, offer: offered(own, { shape: VERSION_SHAPE, exists: true, mayChange: allowed.value, against: { ...now, draft: shown.number } }) }]

  return [...mine, ...others, ...lost.value]
})

/** The line of edits of a version that is gone or refused says so, in the place of the page's words. */
const lineSays = computed(() => state.value !== 'ready' && keptLines.value.some(({ offer }) => standsForPage(offer)))

/** Set by "Continue", which waits for the node types as editing does. */
const continuing = ref(false)

watch([continuing, () => registry.state.value], ([asked, state]) => {
  if (!asked || state === 'loading') {
    return
  }

  continuing.value = false

  if (!typesRead.value) {
    edits.say(REFUSED.unread)
  } else if (kept.found.value !== null) {
    continueKept()
  }
})

/** The kept edits stand on the page again, with the note and the texts of the boxes; they stay kept. */
function continueKept(): void {
  const back = withTaken(kept.take(), registry.data.value)

  edits.resume(back)
  renamed.value = null
  putNote(back.note)
  resetTexts(new Map(back.unsent))

  // A number taken may be the stored one: with no edit left the draft goes, unless a note would go with it.
  if (held.value === null && back.note === '') {
    kept.drop()
  }

  void focusHeading()
}

function openKept(offer: Offer): void {
  if (offer.line === 'elsewhere') {
    void router.push(canvasPlace(props.slug, offer.number))
  }
}

/** What "Save as version N" cannot save for, in a sentence; null when it can. While the check is under way it can. */
const reason = computed(() =>
  saveReason({
    edited: isEdited.value,
    saving: save.state.value === 'saving' || settling.value,
    unsendable: anyInvalid(unsendable.value),
    unsent: unsent.value,
    nodes: shownGraph.value.nodes,
    problems: refused.value !== null || (checkState.value === 'checked' && !checkValid.value),
    unread: unread.value !== null,
  }),
)
const reasonId = useId()

/**
 * The version and the list are read again on any answer: after an activation, and after a refusal, which says the page
 * was stale. Whether the list and the version both came back; the flow's read beside them may fail on its own.
 */
async function readAgain(): Promise<boolean> {
  const [listed, shown] = await Promise.all([list.reload(true), detail.reload(true), flowShown.reload(true)])

  return listed && shown
}

/** Reads the list again: before going to a version a draft made. */
const readList = (): Promise<boolean> => list.reload(true)

/** The words of the press that made the version this page shows, as a save's are said on arrival; the first edit takes them back. */
const draftedArrival = ref<string | null>(null)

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
    // undone by hand) it is taken back, but for a lost answer: that version may be there whatever is edited since. The
    // words of arriving on a saved version go with the first edit only.
    if (!save.lost.value && ['same', 'again', 'failed', 'problems'].includes(save.state.value)) {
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
    // The version a press of either draft button made says what it is, in the place a save's would.
    if (draftedArrival.value !== null) {
      return draftedArrival.value
    }

    // Said once the page shows the version the save made, which knows whether it or a flow it calls calls a model.
    return arrival.value !== null && version.value?.number === arrival.value ? savedWords(arrival.value, version.value.calls_model === true) : ''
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
    const sentEdits = kept.sending()
    const made = await save.save((answer) => {
      if (answer.created) {
        kept.saved(sentEdits)
      }
    })

    if (made === null || !made.created) {
      return
    }

    // The new version is in the flow's list before the page goes there, and "Save as version N" counts from it.
    await list.reload(true)

    const known = (list.data.value?.versions ?? []).some((one) => one.number === made.version.number)
    const stillHere = here && onThisVersion() && version.value?.id === from
    // A text typed since that a box cannot send is an edit too, and the version does not hold it.
    const next = afterSave({ created: true, sent, current: unsent.value.size === 0 ? edits.graph.value : null, here: stillHere })

    if (next === 'stay') {
      editedSince.value = true
    }

    // A note typed since the click is in no version: it waits for the next save, on `go` after the copy it stood by is given up.
    const noteLeft = noteAfterSave(next, sentNote, note.value)

    if (next !== 'go') {
      note.value = noteLeft

      return
    }

    if (!known) {
      // The version is made and cannot be opened from here yet: what was edited is in it, so the copy and the record of
      // fields that held what could not be sent are given up, and the form is drawn again from the stored settings.
      forgetEdits()
      putNote(noteLeft)

      return
    }

    // The copy goes first: nothing is left to ask about while the new version loads, and the old page is not "edited".
    giveUp()
    unsendable.value = new Map()
    going = true
    announce(props.slug, made.version.number)
    const failure = await router.push(canvasPlace(props.slug, made.version.number))
    going = false
    putNote(noteLeft)

    if (failure) {
      takeAnnouncement('', '')
    }
  } finally {
    settling.value = false
  }
}

function discard(): void {
  if (version.value === null || !kept.giveUp(`Discard your edits to version ${version.value.number}?`)) {
    return
  }

  forgetEdits()
  save.clear()
  void focusHeading()
}

// Leaving with edits that are not kept asks: another page, another version in the picker (the same component, other
// parameters), and closing or reloading the tab. "No" cancels the move and every edit stays.
useLeaving(() => (kept.asks() ? leaveQuestion({ edited: held.value !== null, own: going, number: version.value?.number ?? 0 }) : null))
// Runs after the question, so only where the page does go to another version. The edits go from it now, not when that one
// has loaded (the page keeps this version's data until then, and would go on asking); what is kept of them stays kept.
onBeforeRouteUpdate(() => {
  forgetEdits()
  kept.again()
})
onBeforeUnmount(() => {
  here = false
  takeAnnouncement('', '')
  takeDrafted('', '')
})
const drawing = ref<InstanceType<typeof GraphCanvas> | null>(null)

/** Before the copy is given up: the places are the stored graph's again, both lists are empty, the panel's rename note goes, and so does the save's note with its row. It saves nothing. */
function giveUp(): void {
  edits.discard()
  wasEdited.value = false
  renamed.value = null
  putNote('')
}

/** The copy and the record of fields that held what could not be sent are given up, and the form is drawn again from the stored settings. */
function forgetEdits(): void {
  giveUp()
  resetTexts()
}

// The stored positions, and the rest placed here. One who may change stores what was placed, so the next reader sees
// the same; the save starts after the page is drawn, so the status region is there before its words change.
watch(version, (opened) => {
  if (opened === null) {
    return
  }

  const placed = place(opened.graph.nodes, opened.graph.edges, opened.positions)
  edits.arrive(placed, firstSelected(opened.graph.nodes))
  wasEdited.value = false
  renamed.value = null
  kept.again()

  // The same version read again: a text left in a box is in the draft now offered, and would be written over it.
  if (!kept.answered.value) {
    resetTexts()
  }

  void nextTick(() => {
    arrived = opened
  })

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
/** The chosen sub-flow node's call, and whether it is the check's entry and not the stored version's. */
const selectedCall = computed(() => (selectedNode.value === null ? undefined : callOf(selectedNode.value)))
const selectedCallChecked = computed(() => isEdited.value && selectedCall.value !== undefined && (check.answer.value?.calls ?? []).includes(selectedCall.value))
/** Whether the open node's provider was set by following a model: held here, so a redraw of the form keeps it. */
const followingOf = panelHolder(() => ({ followed: false }))
/** What the open flow trigger's flow returns, held here for the same. */
const returnsOf = panelHolder(noReturnsHeld)

// A panel closed or another node opened forgets both.
watch(
  selected,
  (open) => {
    followingOf(open)
    returnsOf(open)
  },
  { immediate: true },
)
/** The nodes of a choice of several, in the choice's order: what the panel for several lists. */
const chosenNodes = computed(() => edits.chosen.value.flatMap((id) => shownGraph.value.nodes.find((node) => node.id === id) ?? []))

/** The line beside each trigger of the shown graph (the stored one or the edited copy) that has one, by node id. */
const startedLines = computed(() => {
  const found = new Map<string, CanvasLine>()
  const trigger = flowShown.state.value === 'ready' ? flowShown.data.value?.trigger : undefined
  const active = flowShown.data.value?.flow.active_version?.number ?? null

  if (trigger !== undefined) {
    for (const node of shownGraph.value.nodes) {
      const line = canvasLine(trigger, node.type, active, node.config, version.value?.number === active, triggerOnLine(version.value, node), triggerOffLine(version.value, node))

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
 * A row of the list: chosen alone, with the focus sent to the panel; with `add` (a Shift-, Ctrl- or Meta-click) added
 * to the choice or taken out, the focus left on the row, so that more rows may be added.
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
 * Adds a node of the type with the next free id, right of the chosen node (or in the middle of what the drawing shows),
 * clear of the other cards, and chooses it. It starts with the settings `startingConfig` gives its type. Nothing is
 * saved: its place travels with the save of the version.
 */
function addNode(type: string): void {
  if (!editing.value) {
    return
  }

  added(edits.add(type, placeOf(selected.value), startingConfig(registry.data.value, type)))
}

/**
 * Adds a node of the type with its card's middle at the point of the drawing, moved down until clear of the other
 * cards: the canvas's "Add a node here", and a type dropped on the drawing. Then as `addNode`.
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
      const at = has(positions.value, node.id) ? positions.value[node.id] : undefined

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

/**
 * The id a node has just been renamed to, the one it had before and how many settings the rename rewrote; said by the
 * status line until it says something else, with what the check answers of the flow's cases as it stands.
 */
const renamed = ref<{ from: string; to: string; changed: number } | null>(null)
/** What the status line says of a rename, with the flow's cases as the check's answer counts them, none before it. */
function renameWords(from: string, to: string, changed: number): string {
  const answer = check.answer.value

  return renamedWords(from, to, changed, answer !== null && has(answer.cases_name, from) ? answer.cases_name[from]! : 0, answer?.cases_judge ?? null)
}
const renameSaid = computed(() => (renamed.value === null ? '' : renameWords(renamed.value.from, renamed.value.to, renamed.value.changed)))
// The check answers after the rename: what it says of the cases is added to the line while the line still says the rename.
watch(renameSaid, (now, was) => {
  if (was !== '' && now !== '') {
    edits.restate(was, now)
  }
})
watch(edits.said, (now) => {
  if (renamed.value !== null && now !== renameSaid.value) {
    renamed.value = null
  }
})

/** The panel's rename: the sentence when the id is refused; else the node has its new id and focus is on its field, made anew. */
function renameSelected(to: string): string | null {
  const from = selected.value

  if (from === null || !editing.value) {
    return null
  }

  const problem = edits.rename(from, to, (changed) => renameWords(from, to, changed))

  if (problem === null && from !== to) {
    renameTexts(from, to, edits.last()!.after)
    renamed.value = { from, to, changed: edits.renameChanged() }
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
 * Deletes the chosen nodes (or a menu's) without a question; the status line says Undo brings them back. The focus
 * stays on the bar's Delete, and after a key where it was unless that element is gone. Else it goes to the card, or in
 * the list the row, left after the first lost along the route, else to the heading of the panel that takes their place.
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
 * Where the copies of a group go: the box of the nodes that are copied (a trigger is not) is placed right of the chosen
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
 * Copies the nodes beside them and chooses the copies (`edits.duplicate`; a trigger is left out and said): one node
 * right of it at its card's size, several as a group. The copies are shown; from the bar the focus stays on Duplicate,
 * as on Delete, else the drawing has it with the last copy active.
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
 * Copies the chosen nodes as shown, unsaved edits and the cards' places included, with the flow and version they come
 * from. Nothing is edited or sent. The focus stays; from a menu `nodeAction` gives it back as Escape does. With nothing
 * chosen Ctrl+C says to choose one.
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
 * Pastes what is copied, for one who may edit, as one edit (`edits.paste`): new ids where theirs are taken, a trigger
 * left out and said. The group is moved down until clear of the other cards (`placeAdded`): its middle at `point`,
 * else right of `beside`, else mid-drawing. The pasted are chosen. Answers whether anything was pasted.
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

  const made = pastedInto(shownGraph.value, clip, formOf)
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

// The menus: one open at a time, a node's or the canvas's. `from` says what opened a node's (the drawing, or a row
// of the list) and `opener` what had the focus, given back on Escape and Tab; the canvas's gives it to the drawing. The
// canvas's `point` is where the drawing was right-clicked, in the drawing's own coordinates. A node's `id` is the node it was
// opened on, `ids` the nodes it acts on: that node alone, or the whole choice of several it was opened on.
type MenuState =
  | { kind: 'node'; id: string; ids: readonly string[]; at: { x: number; y: number }; from: 'drawing' | 'list'; opener: HTMLElement | null }
  | { kind: 'canvas'; at: { x: number; y: number }; point: { x: number; y: number }; opener: HTMLElement | null }

const menu = ref<MenuState | null>(null)
/** Who reads the page: one who may edit, one who may only arrange, one who may only look. */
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
 * A node's menu. Opened on a card of a choice of several, it keeps the choice and is the menu of all of it, for every
 * reader: each has Copy of the group. Opened on a card outside the choice, it chooses that card alone first. The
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
 * The nodes a node's menu opened on `id` acts on: the whole choice when `id` is one of several, else `id` alone, chosen
 * alone. One who may edit is read as one who may only arrange until the registry has come, so a menu of several is then
 * Copy alone and closes when the registry comes.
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
 * A row's ⋯ asks for its node's menu: under the button, moved left by `menuPlace` to lie inside the window. The node is
 * chosen without the focus moving; on a chosen row of several it is the menu of all of them (`menuIds`). Pressed again
 * while open it closes the menu and takes the focus, since Safari gives none to a pressed button.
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

  // A menu of several offers neither Open settings nor Rename; its other items act on every node it was opened on.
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

/**
 * An Undo or a Redo, and what follows it: the panel's rename note goes; the texts follow a rename; a node's settings are
 * drawn again from its config, with what its boxes could not send forgotten; a tidy fits the view.
 */
function step(take: () => Entry<unknown> | null): void {
  const before = idsShown()
  const entry = take()

  if (entry === null) {
    return
  }

  renamed.value = null

  if (entry.kind === 'rename') {
    const now = idsShown()

    renameTexts(before.find((id) => !now.includes(id))!, now.find((id) => !before.includes(id))!, entry.after)
  }

  if (entry.kind === 'settings' && entry.joins !== null) {
    const node = entry.joins.node
    unsendable.value = new Map([...unsendable.value].filter(([id]) => id !== node))
    putTexts(new Map([...unsent.value].filter(([key]) => !ofNode(key, node) || !boxHeld(unsent.value, key))))
  }

  if (entry.kind === 'tidy') {
    fitAfterDraw()
  }
}

/**
 * The keys of the graph's column, heard on its section only and never in a field, a menu or a dialog (graph/keys.ts):
 * Delete, Backspace, undo, redo, F2, Ctrl+D, Ctrl+C and Ctrl+V. One refused says why in the status line, as the reader
 * may see. Ctrl+C is the browser's while text of the page is selected.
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
    } else if (!kept.answered.value) {
      edits.say(REFUSED.kept)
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
const undo = () => step(edits.undo)
const redo = () => step(edits.redo)

/** Whether the width is the one at which the panel scrolls on its own (Tailwind's `lg`), followed as it changes. */
const wide = useMedia(WIDE)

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
/** What is said beside the graph's state when a node of the drawn graph waits. */
const waitsNote = computed(() => waitsHint(shownGraph.value.nodes))
const troubled = computed(() => layoutTroubled(layout.state.value))

const tool = 'h-[30px] cursor-pointer border-0 border-l border-solid border-line bg-surface px-2.5 text-[13px] text-ink'
</script>

<template>
  <!-- The page's one bar: the breadcrumb and heading, the version picker with its state, where the
       flow stands, and at the right what saving says and its buttons; it wraps when it must. -->
  <div class="flex flex-none flex-wrap items-center gap-x-4 gap-y-2.5 border-b border-line bg-surface px-gutter py-2.5 lg:px-5">
    <nav aria-label="Breadcrumb" class="flex min-w-0 flex-wrap items-center gap-2 text-muted">
      <RouterLink to="/flows" class="text-muted no-underline">Flows</RouterLink>
      <CrumbSlash />
      <RouterLink :to="versionsPath" class="min-w-0 break-words text-muted no-underline">{{ flowName }}</RouterLink>
      <CrumbSlash />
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
    <div v-if="version" class="flex min-w-0 flex-[1_1_280px] flex-wrap items-center gap-x-2 gap-y-0.5">
      <!-- Once the edits are undone, the edited sentence lies unseen under the other, so the place of the line after it wraps as the line did. -->
      <div class="grid min-w-0">
        <p
          v-for="edited in undone ? [false, true] : [isEdited]"
          :key="String(edited)"
          :aria-hidden="undone && edited ? 'true' : undefined"
          class="m-0 flex min-w-0 items-center gap-2 text-muted [grid-area:1/1]"
          :class="undone && edited ? 'invisible' : ''"
        >
          <span v-if="edited" aria-hidden="true" class="size-2 flex-none rounded-full bg-warn" />
          <span class="min-w-0 break-words">{{ standing(version, edited) }}</span>
        </p>
      </div>
      <KeptState v-if="held !== null || undone" :kept="kept" place="version" :undone="held === null" />
    </div>

    <VersionActions
      :slug
      :number
      :version
      :flow-name="flowName"
      :callers="list.data.value?.callers ?? null"
      :is-edited="isEdited"
      :may-edit="mayEdit"
      :said="saidOfSave"
      :said-failing="saidFailing"
      :other-answer="otherAnswer"
      :read-again="readAgain"
      :read-list="readList"
    >
      <button
        v-if="isEdited"
        type="button"
        :class="secondaryButtonClass"
        @click="discard"
      >
        Discard edits
      </button>
      <!-- Saving: for one who may edit a version this application can run. The button is never `disabled` (a disabled
           button cannot be reached by keyboard and cannot say why): it says it cannot save, and the line beside it why. -->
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
          :class="reason === null ? primaryOnClass : borderedOffClass"
          @click="saveNow"
        >
          Save as version {{ nextN }}
        </button>
      </div>
    </VersionActions>

    <!-- The note of the save: a row of its own under the bar's buttons. It is drawn while edited, so an Undo back to the version shown hides it and its text stays. -->
    <div v-if="mayEdit && isEdited && noteOpen" class="flex min-w-0 basis-full flex-col gap-1">
      <label :for="noteId" :class="labelClass">Note for version {{ nextN }}</label>
      <input :id="noteId" ref="noteInput" v-model="note" type="text" :maxlength="NOTE" autocomplete="off" :aria-describedby="`${noteId}-help`" :class="[controlClass, borderOf(false)]" />
      <p :id="`${noteId}-help`" :class="[noteClass, 'text-muted']">Shown with the version on the versions' page (optional). At most 2,000 characters.</p>
    </div>
  </div>

  <!-- The edits kept in this browser, over what they are of. From 1024 px, where the page itself does not scroll, edits shown to be read do here. -->
  <div v-if="keptLines.length > 0 && state !== 'loading' && state !== 'failed'" class="flex min-w-0 flex-none flex-col gap-2.5 border-b border-line bg-surface px-gutter py-2.5 lg:max-h-[50dvh] lg:overflow-y-auto lg:px-5">
    <KeptLine
      v-for="{ entry, offer } in keptLines"
      :key="entry.id"
      :entry="entry"
      :offer="offer"
      @continue="continuing = true"
      @discard="focusHeading()"
      @open="openKept(offer)"
    />
  </div>
  <!-- What the page says while it reads, or why it cannot show the version, stands in the bar's gutter. -->
  <div class="flex min-w-0 flex-col lg:min-h-0 lg:flex-1" :class="state === 'ready' || lineSays ? '' : 'px-gutter py-5 lg:px-5'">
    <PageState :state="lineSays ? 'ready' : state" :message="list.state.value === 'ready' ? detail.message.value : list.message.value">
      <!-- The columns: node types (for one who may edit), the drawing, the node's panel. From 1024 px they fill the
           window under the bar and each scrolls on its own; narrower they stack in that order, the types folded under a
           button, and the document scrolls. -->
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
            :copies="reader !== 'view'"
            :edits="editing"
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

          <!-- Said with the drawing, above it. -->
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
                <EvaluationMark v-if="sentenceValid" tone="passed" />
                <!-- Its own status region, so a screen reader hears the check's answer as it changes. -->
                <span role="status" aria-label="The graph's state" class="min-w-0 break-words" :class="failing ? 'text-fail-ink' : ''">{{ sentence }}</span>
              </div>
              <p v-if="waitsNote !== null" class="m-0 min-w-0 break-words text-muted sm:ml-auto">{{ waitsNote }}</p>
              <!-- One element for the life of the drawing, so a screen reader hears each change of the layout's state. -->
              <p role="status" aria-label="Layout" class="m-0" :class="[waitsNote === null ? 'ml-auto' : 'ml-4', troubled ? 'text-fail-ink' : 'text-muted']">{{ layoutWords[layout.state.value] }}</p>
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

        <!-- On a wide screen the panel is a column that scrolls on its own, so it is in the tab order for a keyboard.
             Its content does not count towards the page's height (contain: size). Narrower it is under the drawing. -->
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
          :epoch="formEpoch"
          :rename="renameSelected"
          :form="registry.data.value === null ? undefined : fieldsOf(registry.data.value, selectedNode.type)"
          :slug="slug"
          :call="selectedCall"
          :call-checked="selectedCallChecked"
          :registry="registry.data.value"
          class="lg:w-[clamp(340px,26vw,440px)] lg:flex-none lg:overflow-y-auto lg:[contain:size]"
          @select="choose"
          @leave="edits.seal()"
          @connect="connectSelected"
          @disconnect="disconnectSelected"
        >
          <!-- The loop over one id gives each form its own node's id for what it reports, also when it is the one that leaves. -->
          <template v-for="id in [selectedNode.id]" :key="`${id}-${formEpoch}`">
            <NodeForm
              v-if="editing"
              :node="selectedNode"
              :slug="slug"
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
              :following="followingOf(selectedNode.id)"
              :returns-held="returnsOf(selectedNode.id)"
              :unsent="unsent"
              :call="selectedCall"
              :call-checked="selectedCallChecked"
              @change="(config: Record<string, unknown>, ports?: { from: string; to: string }[]) => edits.setConfig(id, config, ports)"
              @invalid="(key: string, invalid: boolean) => flag(id, key, invalid)"
              @history="(step: 'undo' | 'redo') => (step === 'undo' ? undo() : redo())"
              @seal="edits.seal()"
              @model-added="registry.reload(true)"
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
