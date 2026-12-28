<script setup lang="ts">
import { ConnectionMode, Handle, Position, useVueFlow, VueFlow, type Connection, type Edge, type Node, type NodeChange, type NodeDragEvent } from '@vue-flow/core'
import { MiniMap } from '@vue-flow/minimap'
import type { RouteLocationRaw } from 'vue-router'
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, shallowRef, toRaw, useId, watch } from 'vue'
import { follow, inside } from '../graph/choice'
import { afterLosses, landing, stepFocus } from '../graph/drawingFocus'
import type { MenuRequest } from '../graph/menus'
import { FIT_PADDING, opening } from '../graph/opening'
import { BACK_GAP, BACK_LANE, backBelow, backPath, goesBack, lanes, liveBoxes, type Box } from '../graph/back'
import { TYPE_DRAG } from '../graph/palette'
import { alongRoute, idsAlongRoute } from '../graph/order'
import { dropOn, leadsAlready } from '../graph/connectTarget'
import { CARD_WIDTH, cardSize, drawable, edgeKey, handleOf, portOf, type Positions } from '../graph/shape'
import { cardPlaces, edgeBoxes, startedPlace, STARTED_HEIGHT } from '../graph/started'
import type { CanvasLine } from '../trigger'
import type { GraphEdge, GraphNode } from '../types'
import BackEdge from './BackEdge.vue'
import ChoiceBox from './ChoiceBox.vue'
import ConnectNote from './ConnectNote.vue'
import NodeCard from './NodeCard.vue'
import StartedLine from './StartedLine.vue'
import TriangleMark from './TriangleMark.vue'
import WaitMark from './WaitMark.vue'
import { has } from '../plain'
import { walkToolbar } from '../navigation'

const props = defineProps<{
  graph: { nodes: GraphNode[]; edges: GraphEdge[] }
  positions: Positions
  mode: 'canvas' | 'map'
  movable: boolean
  /** A port's handle can be dragged to a card: the page's own "may edit" (never on the map). */
  connectable: boolean
  /**
   * The nodes chosen, in the order they were chosen (the page's one choice): each an option selected, its card ringed.
   * Each change of the choice is a new array: the drawing follows it by identity, and one changed in place goes unseen.
   */
  chosen: readonly string[]
  lit: { nodes: Set<string>; edges: Set<string> } | null
  /**
   * On the map, the node at work in a run being played, or the one a run waits at (`waiting`), and the words of its
   * chip ("running 12 s").
   */
  running?: { node: string; words: string; waiting?: true } | null
  /** On the map, the connection the run took into the node at work: it flows. */
  flowing?: string | null
  /** On the map, the nodes a run visited more than once, with how many times. */
  visits?: Map<string, number>
  /** On the map, the nodes that failed, each with the triangle above it. */
  failed?: Set<string>
  /**
   * What the canvas opens its view for (a version's id): the view opens again when it changes, and not for an edit of
   * the graph.
   */
  openKey: string | number | null
  /**
   * The page's last edit (or the next to redo) is a rename: a card gone as another comes is that card under its new id.
   */
  renaming?: boolean
  /**
   * On the canvas, the flow's details beside the nodes it names (by node id): a line beside each such card, left out
   * where it would cover a card or a connection.
   */
  started?: Map<string, CanvasLine>
  /** Where the line's link leads. */
  startedTo?: RouteLocationRaw
  /** Whether the reader may set the flow's times: the line's link says so. */
  startedMay?: boolean
  /**
   * A type dragged from the list of types may be let go on the drawing (the page's own "may edit"; never on the map).
   */
  droppable?: boolean
}>()
const emit = defineEmits<{
  /**
   * A card chosen: alone, or with `add` (a Shift-, Ctrl- or Meta-click, Shift+Space or Ctrl+Space) added to the choice
   * or taken out of it.
   */
  select: [id: string, add: boolean]
  /**
   * A box drawn by Shift and a drag on bare ground, let go: the nodes whose cards lie wholly inside it, along the
   * route.
   */
  box: [ids: string[]]
  open: [id: string]
  moved: [positions: Positions]
  connect: [from: string, port: string, to: string]
  /** A port's drag begun, where a port can be connected. */
  connectStart: []
  /**
   * The end of a drag that `connectStart` told of and that emitted no `connect`: let go where nothing takes it or in
   * place, ended by Escape, or the drawing gone.
   */
  connectNone: []
  menu: [request: MenuRequest]
  /** A type of the list of types let go at a point of the drawing, in the drawing's own coordinates. */
  dropType: [type: string, point: { x: number; y: number }]
}>()

/** A node on the map: a card's width, so the map keeps the canvas's arrangement, and a fixed height. */
const MAP_HEIGHT = 56
/** The room round the map's drawing, at both sides together, as a part of its size. */
const MAP_PADDING = 0.08
/**
 * The chip under the node at work or waiting on the map: how far under the node it stands (where a run waits, clear of
 * the whole halo), and how tall it is (the template's leading).
 */
const CHIP_TOP = 16
const CHIP_TOP_WAITING = 34
const CHIP_HEIGHT = 34
const CHIP_SPARE = 80
/** How far above its node on the map the top of a failed step's triangle stands. */
const TRIANGLE_TOP = 51
/**
 * Low enough that "Fit to view" shows a graph of fifty-odd nodes whole. Such a canvas still opens at 100%: see open().
 */
const MIN_ZOOM = 0.1
const MAX_ZOOM = 2
/**
 * How far, in pixels of the screen, a press on a card moves before it is a drag: a hand that slips a pixel or two while
 * it clicks still clicks. Vue Flow measures its threshold in the drawing's own units, so it is this divided by the
 * zoom.
 */
const DRAG_SLOP = 4

const flowId = `plexus-graph-${useId()}`
const { fitView, setViewport, dimensions, zoomIn, zoomOut, zoomTo, viewport, getNodes, screenToFlowCoordinate, findNode, connectionStartHandle, connectionEndHandle, connectionStatus, endConnection } =
  useVueFlow(flowId)

const canvas = computed(() => props.mode === 'canvas')
/** Whether a port can be dragged to a card: only on the canvas, and only when the page says so. */
const connecting = computed(() => canvas.value && props.connectable)
/**
 * Where a port's drag stands. `silent`: no port can be connected, and the page is told neither of its start nor of its
 * end. `said`: the page was told it began, so it is told of the end, though `connecting` changed meanwhile. `stopped`:
 * Escape ended it, and what Vue Flow emits at the release that follows does nothing.
 */
const drag = ref<'none' | 'silent' | 'said' | 'connected' | 'stopped'>('none')
/**
 * While a port is dragged the cards' own handles are stretched over them (styles.css), so a drop on a card finds one.
 */
const dragging = computed(() => drag.value === 'silent' || drag.value === 'said' || drag.value === 'connected')
const drawn = computed(() => drawable(props.graph))
const byId = computed(() => new Map(drawn.value.nodes.map((node) => [node.id, node])))
/**
 * A node by its id, as the drawing has it now: one function for every card, so that no card is handed a new prop when
 * the graph changes.
 */
const nodeOf = (id: string): GraphNode | undefined => byId.value.get(id)

/** A stored position is used only when both numbers are finite; a node without one is drawn at 0, 0. */
function at(id: string): { x: number; y: number } {
  const position = has(props.positions, id) ? props.positions[id] : undefined

  return position !== undefined && Number.isFinite(position.x) && Number.isFinite(position.y) ? { x: position.x, y: position.y } : { x: 0, y: 0 }
}

/** The order the drawing is walked in: along the route, as the list of nodes has it. */
const order = computed(() => idsAlongRoute(drawn.value))
/** A card's option id, by its place among the cards and not by its node's id. */
const optionIds = computed(() => new Map(drawn.value.nodes.map((node, index) => [node.id, `${flowId}-option-${index}`])))

/**
 * The page's choice as one set changed in place (follow()): a card asks it about its own id as the card is drawn, so a
 * change of the choice draws again only the cards it takes in or out. Were it read where the list of cards is made,
 * each change would draw every card and every connection again.
 */
const chosenNow = reactive(new Set<string>())

watch(
  () => props.chosen,
  (now) => {
    follow(chosenNow, now)
  },
  { immediate: true },
)

/**
 * What makes a card an option of the list. `aria-selected` is a getter, read at each drawing: Vue Flow 1.48 keeps this
 * object as it is, and a version that copied it would freeze it (chosenAre() of canvas-several.spec.ts then fails). Vue
 * Flow's `aria-label` is dropped: the card's name is the text it draws (WCAG 2.5.3).
 */
function optionOf(node: GraphNode): Record<string, string | undefined> {
  const id = node.id

  return {
    role: 'option',
    id: optionIds.value.get(id),
    get 'aria-selected'() {
      return chosenNow.has(id) ? 'true' : 'false'
    },
    'aria-label': undefined,
    'aria-roledescription': undefined,
  }
}

/** The page's choice as a set, so that each of two hundred cards asks it without a search of a list. */
const chosenSet = computed(() => new Set(props.chosen))

/**
 * The card not chosen that the pointer's main button was last pressed on without Shift, Ctrl or Meta, until its drag or
 * click is over; else null. Vue Flow drags every node that carries `selected`, so meanwhile the cards are fed this one
 * alone: it moves alone, and Vue Flow raises it over the others as it raises a dragged group.
 */
const pressedAlone = ref<string | null>(null)

/**
 * What Vue Flow's `selected` is fed: on the canvas, the page's choice, or that one card while `pressedAlone` holds it.
 */
const fed = computed<ReadonlySet<string>>(() => (!canvas.value ? new Set() : pressedAlone.value !== null ? new Set([pressedAlone.value]) : chosenSet.value))

/**
 * A node's type here is this component's own, so a stored type never chooses what draws it. The choice is read
 * untracked (toRaw), so a change of it hands Vue Flow no card anew: feedBack() feeds it card by card. A card made anew
 * comes with the choice's `selected`, whatever `pressedAlone` holds, and feedBack() puts that right.
 */
const cardNodes = computed<Node[]>(() =>
  drawn.value.nodes.map((node) => {
    const size = cardSize(node)
    const position = at(node.id)

    return {
      id: node.id,
      type: canvas.value ? 'card' : 'dot',
      position: canvas.value ? position : { x: position.x, y: position.y + (size.height - MAP_HEIGHT) / 2 },
      width: CARD_WIDTH,
      height: canvas.value ? size.height : MAP_HEIGHT,
      draggable: canvas.value && props.movable,
      selectable: false,
      selected: canvas.value && toRaw(chosenNow).has(node.id),
      connectable: connecting.value,
      focusable: false,
      deletable: false,
      domAttributes: canvas.value ? optionOf(node) : undefined,
    }
  }),
)

/**
 * What the id of the drawing's own node beside a card begins with: a node's id holds no colon, so no graph's node has
 * it.
 */
const STARTED = 'started:'
/**
 * The same for the map's own nodes that keep room for a connection back or a chip, and how far under a run back one
 * stands.
 */
const ROOM = 'room:'
const ROOM_BELOW = 28

/**
 * The lines beside the cards that `started` names, in the drawing's own coordinates, reckoned from the stored positions
 * (so one follows its card when the card is dropped): above the card, else below it, else not drawn. A line counts the
 * lines placed before it among what it may not cover.
 */
const startedNodes = computed<Node[]>(() => {
  const lines = props.started

  if (!canvas.value || lines === undefined || lines.size === 0) {
    return []
  }

  const boxes = drawn.value.nodes.map((node) => ({ id: node.id, box: { ...at(node.id), width: CARD_WIDTH, height: cardSize(node).height } }))
  const where = Object.fromEntries(boxes.map(({ id, box }) => [id, { x: box.x, y: box.y }]))
  const connections = edgeBoxes(drawn.value.nodes, drawn.value.edges, where)
  const placed: { x: number; y: number; width: number; height: number }[] = []
  const found: Node[] = []

  for (const { id, box } of boxes) {
    if (!lines.has(id) || byId.value.has(`${STARTED}${id}`)) {
      continue
    }

    const place = startedPlace(box, [...boxes.filter((other) => other.id !== id).map((other) => other.box), ...placed], connections)

    if (place === null) {
      continue
    }

    placed.push({ ...place, width: CARD_WIDTH, height: STARTED_HEIGHT })
    found.push({
      id: `${STARTED}${id}`,
      type: 'started',
      position: place,
      width: CARD_WIDTH,
      height: STARTED_HEIGHT,
      draggable: false,
      selectable: false,
      connectable: false,
      focusable: false,
      deletable: false,
      domAttributes: { 'aria-hidden': 'true' },
    })
  }

  return found
})

/**
 * Where a drag has the cards it carries, by id, until its end (dragChanged()). A move changes the map in place, which
 * Vue does not track, so it hands Vue Flow no card anew; the end is another map, and hands it every card where the page
 * has it.
 */
const carried = shallowRef(new Map<string, { x: number; y: number }>())

/** The card a finger drags, with the event that began it, else null. */
let finger: { card: string; began: TouchEvent } | null = null
/** The drawing itself ends the finger's drag, of which no move is said. */
let cancelled = false

// Once its card leaves the graph or may not be moved, Vue Flow hears no more of the finger: it says no end, and pans the view
// on for good where the finger rests at the edge (useDrag() of vue-flow-core.mjs). So the drag is ended here, while Vue Flow
// still hears it, as the browser ends one, and the cards go back to where the page has them.
watch([byId, () => props.movable], ([now, movable]) => {
  if (finger !== null && !(movable && now.has(finger.card))) {
    const { target, changedTouches } = finger.began
    cancelled = true
    target?.dispatchEvent(Object.assign(new Event('touchcancel', { bubbles: true }), { changedTouches }))
    cancelled = false
    carried.value = new Map()
  }
})

/**
 * Vue Flow puts a card where it is handed, and drops it where it then stands: one that a drag carries is handed where
 * the drag has it.
 */
function handed(card: Node): Node {
  const position = carried.value.get(card.id)

  return position === undefined ? card : { ...card, position }
}

const nodes = computed<Node[]>(() => [...cardNodes.value.map(handed), ...startedNodes.value, ...roomNodes.value])

/** Where each card stands and how big it is as drawn: a card on the canvas, a node of one fixed height on the map. */
const boxes = computed(
  () =>
    new Map<string, Box>(
      drawn.value.nodes.map((node) => {
        const size = cardSize(node)
        const { x, y } = at(node.id)

        return [node.id, canvas.value ? { x, y, width: CARD_WIDTH, height: size.height } : { x, y: y + (size.height - MAP_HEIGHT) / 2, width: CARD_WIDTH, height: MAP_HEIGHT }]
      }),
    ),
)

/**
 * The node at work or waiting on the map, as a string, so that the drawing changes when it changes and not with its
 * chip's words.
 */
const atWorkNode = computed(() => (canvas.value ? null : (props.running?.node ?? null)))
const waitsAt = (id: string) => props.running?.waiting === true && props.running.node === id
const chipTop = computed(() => (props.running?.waiting === true ? CHIP_TOP_WAITING : CHIP_TOP))

/** On the map, the chip under that node, as a box a connection back keeps clear of. */
const chips = computed<Box[]>(() => {
  const box = atWorkNode.value === null ? undefined : boxes.value.get(atWorkNode.value)

  // Centred under the node, and wider than it, for the longest words a chip says ("waiting for a person").
  return box === undefined ? [] : [{ x: box.x - CHIP_SPARE / 2, y: box.y + box.height + chipTop.value, width: CARD_WIDTH + CHIP_SPARE, height: CHIP_HEIGHT }]
})

/**
 * The connections back (graph/back.ts), by key, one from a card to itself among them, with what their line needs: its
 * lane among those over the same span, the gap that lane asks, the chip to keep clear of, and, as the cards stand
 * stored, the height it runs back along and where its port's name stands.
 */
const backs = computed(() => {
  const found = drawn.value.edges.flatMap((edge) => {
    const from = boxes.value.get(edge.from)
    const to = boxes.value.get(edge.to)

    return from !== undefined && to !== undefined && goesBack(from, to) ? [{ edge, from, to }] : []
  })
  const given = lanes(found)

  return new Map(
    found.map(({ edge, from, to }, i) => {
      const lane = given[i]!
      const gap = BACK_GAP + lane * BACK_LANE
      const others = [...boxes.value].filter(([id]) => id !== edge.from && id !== edge.to).map(([, box]) => box)
      const below = backBelow(from, to, [...others, ...chips.value], gap, lane)
      const labelX = backPath(from.x + from.width, from.y + from.height / 2, to.x, to.y + to.height / 2, below, lane).labelX

      return [edgeKey(edge), { below, labelX, data: { port: edge.port, map: !canvas.value, lane, gap, extra: chips.value, below } }]
    }),
  )
})

/** On the map, the failed nodes' ids as one string, so that a read which changes none leaves the drawing as it is. */
const failedIds = computed(() => (canvas.value ? '' : drawn.value.nodes.filter((node) => props.failed?.has(node.id)).map((node) => node.id).join(' ')))

/**
 * On the map, a node of no size under each connection back's port name, at the foot of the chip and at the top of each
 * failed node's triangle, so that fitting the view to the nodes shows them whole; the canvas opens its view by its own
 * rule and is panned.
 */
const roomNodes = computed<Node[]>(() =>
  canvas.value
    ? []
    : [
        ...[...backs.value.values()].map(({ below, labelX }, i) => ({ id: `${ROOM}${i}`, position: { x: labelX, y: below + ROOM_BELOW } })),
        ...chips.value.map((chip) => ({ id: `${ROOM}chip`, position: { x: chip.x + chip.width / 2, y: chip.y + chip.height } })),
        ...failedIds.value
          .split(' ')
          .filter((id) => boxes.value.has(id))
          .map((id, i) => ({ id: `${ROOM}failed${i}`, position: { x: boxes.value.get(id)!.x, y: boxes.value.get(id)!.y - TRIANGLE_TOP } })),
      ].map((room) => ({
        ...room,
        type: 'room',
        width: 1,
        height: 1,
        draggable: false,
        selectable: false,
        connectable: false,
        focusable: false,
        deletable: false,
        domAttributes: { 'aria-hidden': 'true' },
      })),
)

/**
 * On the map, the width to the height of a box that shows all the view is fitted to, with one room at its four sides.
 */
const shape = computed(() => {
  const all = [...boxes.value.values(), ...roomNodes.value.map((room) => ({ ...room.position, width: 1, height: 1 }))]
  const wide = Math.max(...all.map((box) => box.x + box.width)) - Math.min(...all.map((box) => box.x))
  const tall = Math.max(...all.map((box) => box.y + box.height)) - Math.min(...all.map((box) => box.y))

  return (wide * (1 + MAP_PADDING)) / (tall + wide * MAP_PADDING)
})

/** On the map a node has one handle each way; on the canvas an edge leaves by its port's row, or is not drawn. */
const edges = computed<Edge[]>(() =>
  drawn.value.edges.flatMap((edge, i) => {
    const key = edgeKey(edge)
    const lit = props.lit?.edges.has(key)
    const from = byId.value.get(edge.from)
    const handle = canvas.value && from !== undefined ? handleOf(from, edge.port) : null

    if (canvas.value && handle === null) {
      return []
    }

    return {
      id: `e${i}`,
      source: edge.from,
      target: edge.to,
      sourceHandle: canvas.value ? handle : undefined,
      ...(backs.value.has(key) ? { type: 'back', data: backs.value.get(key)!.data } : { type: 'default' }),
      class: [props.lit === null ? '' : lit ? 'is-lit' : 'is-muted', !canvas.value && props.flowing === key ? 'is-flowing' : ''].filter((name) => name !== '').join(' ') || undefined,
      selectable: false,
      focusable: false,
      deletable: false,
      updatable: false,
      domAttributes: canvas.value ? { 'aria-hidden': 'true', role: undefined } : undefined,
    }
  }),
)

/**
 * The nodes' boxes as Vue Flow draws them, a card being dragged too, by id: made once for each change of the nodes, and
 * not once more for each connection back (BackEdge.vue). They are handed over as a getter, the same function each time,
 * so that the `#edge-back` slot reads nothing and is not drawn again when a card moves.
 */
const liveNow = computed(() => liveBoxes(getNodes.value))
const boxesNow = (): ReadonlyMap<string, Box> => liveNow.value

const percent = computed(() => Math.round(viewport.value.zoom * 100))
/**
 * Vue Flow's drag threshold, DRAG_SLOP in the drawing's units: reckoned apart, so a pan, which changes the view but not
 * its zoom, does not draw the drawing again.
 */
const dragThreshold = computed(() => DRAG_SLOP / viewport.value.zoom)

/**
 * A port let go on a card: the page changes the graph, and the edge is drawn from it. Vue Flow emits `connect` before
 * `connectEnd`, so connectEnded() knows the drag connected, and both after Escape too, so only `said` connects, and
 * only while a port can still be connected (the reader's role may have changed during the drag).
 */
function connected(connection: Connection): void {
  const from = byId.value.get(connection.source)
  const port = from === undefined ? null : portOf(from, connection.sourceHandle)

  if (drag.value === 'said' && connecting.value && port !== null) {
    drag.value = 'connected'
    emit('connect', connection.source, port, connection.target)
  }
}

/**
 * A port's drag begun: the cards' handles are stretched over them, and, where a port can be connected, the page is
 * told.
 */
function connectStarted(): void {
  drag.value = connecting.value ? 'said' : 'silent'

  if (drag.value === 'said') {
    emit('connectStart')
  }
}

/**
 * Whether the next click is a port's release and no choice: a port let go on its own card, or pressed without moving,
 * ends in a click on that card. It holds until that click has been dispatched (clickPast()) or the next press on the
 * drawing, by mouse or by touch, whichever comes first.
 */
let dragEnded = false

/**
 * The first click after a port's drag is taken as the release's own: once it has been dispatched, a click chooses
 * again. A release may make no click (a touch drag, one outside the window): then the next press clears the flag, and a
 * click that no press came before is swallowed once.
 */
function clickPast(): void {
  setTimeout(() => {
    dragEnded = false
  }, 0)
}

/** The release that ends a port's drag; after Escape ended it, the release ends nothing more. */
function connectEnded(): void {
  if (drag.value === 'stopped') {
    drag.value = 'none'

    return
  }

  connectOver()
}

/**
 * Escape while a port is dragged ends the drag at once, as a release that connected nothing. Vue Flow listens on until
 * the button is let go: what it emits then does nothing (`stopped`), and the template's `auto-pan-on-connect` keeps it
 * from panning the view at the drawing's edge meanwhile.
 */
function connectStopped(): void {
  endConnection()
  connectOver()
  drag.value = 'stopped'
}

/**
 * A port's drag over, by a release, by Escape or as the drawing goes: the cards' handles are stretched no more, and
 * what the pointer showed is gone.
 */
function connectOver(): void {
  const was = drag.value

  drag.value = 'none'
  dragEnded = true
  document.addEventListener('click', clickPast, { capture: true, once: true })
  // The press on a port's handle is a press on its card: one not chosen held the choice back from Vue Flow (cardPress()), and
  // a connection's drag ends in no card's drag or click that would give it back.
  pressedAlone.value = null

  if (was === 'said') {
    emit('connectNone')
  }

  pointer.value = null
  under.value = null
}

/**
 * While a port is dragged: the pointer's point, in the drawing's own pixels, and the card it is over, found as Vue Flow
 * judges a release, by the element at the pointer (the card's own handle, stretched over it). Vue Flow's
 * `connectionEndHandle` is not that card: within 20 px it names the nearest handle, which may be another card's.
 */
const pointer = ref<{ x: number; y: number } | null>(null)
const under = ref<string | null>(null)

function pointerMoved(event: PointerEvent): void {
  if (!dragging.value || root.value === null) {
    return
  }

  const box = root.value.getBoundingClientRect()
  pointer.value = { x: event.clientX - box.left, y: event.clientY - box.top }
  under.value = document.elementFromPoint(event.clientX, event.clientY)?.closest('.vue-flow__handle.target')?.getAttribute('data-nodeid') ?? null
}

/** The pointer gone from the drawing, or taken by the browser (a touch pan cancels it): it is over no card. */
function pointerLeft(): void {
  pointer.value = null
  under.value = null
}

/**
 * While a port is dragged over a card: the port's card, the port and the card under the pointer. Off every card, it is
 * the one whose handle Vue Flow has drawn the line to (`connectionStatus` valid), since a release there connects to it.
 * Null with no such card, and while no port can be connected.
 */
const aim = computed(() => {
  const start = connectionStartHandle.value
  const from = start === null || !dragging.value || !connecting.value ? undefined : byId.value.get(start.nodeId)
  const port = from === undefined ? null : portOf(from, start?.id)
  const end = connectionEndHandle.value
  const id = under.value ?? (connectionStatus.value === 'valid' && end !== null ? end.nodeId : null)
  const target = id === null ? undefined : byId.value.get(id)

  return from === undefined || port === null || target === undefined ? null : { from, port, target }
})
/**
 * The two ids of `aim` and its port joined by `\u0000`, which no id or port name holds: a string that stays equal while
 * the pointer moves over the same card, though Vue Flow hands a new end handle at each move and `aim` is reckoned
 * again.
 */
const aimed = computed(() => (aim.value === null ? null : [aim.value.from.id, aim.value.port, aim.value.target.id].join('\u0000')))
/**
 * Whether the dragged port already leads to the card it is over (leadsAlready(), as the connect command judges it):
 * asked once a card and once an edit of the graph, not at each move of the pointer or of the view.
 */
const already = computed(() => {
  if (aimed.value === null) {
    return false
  }

  const [from, port, to] = aimed.value.split('\u0000') as [string, string, string]

  return leadsAlready(props.graph, from, port, to)
})

/**
 * What the pointer shows of a dragged port: the port, the card it is over, what that card is to the port (dropOn()),
 * whether the port already leads to a card that takes it, and the card's box in the drawing's own pixels (the line ends
 * on its left edge). Null with no card to show.
 */
const pointed = computed(() => {
  const node = aim.value === null ? undefined : findNode(aim.value.target.id)

  if (aim.value === null || node === undefined) {
    return null
  }

  const { from, port, target } = aim.value
  const { x, y, zoom } = viewport.value
  const { width, height } = node.dimensions
  const drop = dropOn(from.id, target)

  return {
    drop,
    already: drop === 'valid' && already.value,
    port,
    to: target.id,
    by: { x: node.computedPosition.x * zoom + x, y: node.computedPosition.y * zoom + y, width: width * zoom, height: height * zoom },
  }
})
/** The card under a dragged port that cannot take it: it is marked refused (NodeCard.vue). */
const refused = computed(() => (pointed.value !== null && pointed.value.drop !== 'valid' ? pointed.value.to : null))

/** The handle of the port dragged, on its own card where a port can be connected; null on every other card. */
const draggedOn = (id: string): string | null => {
  const start = connectionStartHandle.value

  return dragging.value && connecting.value && start !== null && start.nodeId === id ? (start.id ?? null) : null
}

/**
 * The card the list's focus is on (the page's own, not Vue Flow's: the DOM focus stays on the listbox), and whether its
 * ring is drawn, for a focus that is the keyboard's.
 */
const active = ref<string | null>(null)
const focused = ref(false)
const listbox = ref<HTMLElement | null>(null)

const activeOption = computed(() => (active.value === null ? undefined : optionIds.value.get(active.value)))

function gained(event: FocusEvent): void {
  // The ring of the keyboard's card is drawn for a focus that is the keyboard's (:focus-visible), not for a press on bare ground.
  focused.value = event.target instanceof HTMLElement && event.target.matches(':focus-visible')
  active.value = landing(active.value, props.chosen, order.value)
}

/**
 * A click on a card puts the focus on the drawing, with that card active, and chooses it: alone, or with Shift, Ctrl or
 * Meta held added to the choice or taken out of it. A right-click is the menu's, and the click that ends a port's drag
 * chooses nothing.
 */
function select(id: string, event: MouseEvent | TouchEvent): void {
  // The press is over: Vue Flow is fed the page's choice again (the choice the click makes, or the one it leaves).
  pressedAlone.value = null

  if (!dragEnded && !('button' in event && event.button === 2)) {
    active.value = id
    listbox.value?.focus({ preventScroll: true })
    emit('select', id, event.shiftKey || event.ctrlKey || event.metaKey)
  }
}

/**
 * The arrows, Home and End walk the cards along the route and bring the active one into view; Space chooses it alone,
 * Shift+Space or Ctrl+Space adds it to the choice or takes it out, and Enter opens it.
 */
function walk(event: KeyboardEvent): void {
  // Escape while a box is drawn ends it, and its release then chooses nothing.
  if (event.key === 'Escape' && boxing.value !== null) {
    event.preventDefault()
    boxDropped()

    return
  }

  // Escape while a port is dragged ends the drag, and its release then connects nothing. A press on a port's handle puts
  // the focus here.
  if (event.key === 'Escape' && dragging.value) {
    event.preventDefault()
    connectStopped()

    return
  }

  if (event.defaultPrevented || event.altKey || event.metaKey) {
    return
  }

  // Ctrl+Space is the drawing's; every other key with Ctrl is the column's (Ctrl+Z, Ctrl+D).
  if (event.ctrlKey && event.key !== ' ') {
    return
  }

  // Shift+F10 or the Menu key: the active card's menu, under the card. A card the view was moved away from is brought into
  // view first, and measured once drawn there, so the menu never stands at the drawing's edge, away from its card.
  if ((event.key === 'F10' && event.shiftKey) || event.key === 'ContextMenu') {
    const id = active.value

    if (canvas.value && id !== null && byId.value.has(id)) {
      event.preventDefault()
      reveal(id)
      void nextTick(() => {
        const at = cardCorner(id)

        if (at !== null) {
          emit('menu', { kind: 'node', id, at })
        }
      })
    }

    return
  }

  if (event.key === ' ' || event.key === 'Enter') {
    if (active.value !== null) {
      event.preventDefault()
      if (event.key === ' ') {
        emit('select', active.value, event.shiftKey || event.ctrlKey)
      } else {
        emit('open', active.value)
      }
    }

    return
  }

  const to = stepFocus(order.value, active.value, event.key)

  if (to !== null) {
    event.preventDefault()
    focused.value = true
    active.value = to
    reveal(to)
  }
}

// A node chosen another way (the panel's go-to button, a problem's link, a list's row) is the active card, so that a delete of it
// leaves the active card where the loss puts it: the last node added to the choice. A node taken out (Ctrl+Space on the active
// card), a choice narrowed to nodes it held, or the same choice drawn again after an edit, leaves the active card where it is.
watch(
  () => props.chosen,
  (now, before) => {
    const came = now.filter((id) => !before.includes(id)).at(-1)

    if (came !== undefined && order.value.includes(came)) {
      active.value = came
    }
  },
)

// The active card leaves the graph (a delete, an undo): the focus goes to the card that followed the first card lost along the
// route, else the one before it. With one lost, that is the card that followed the active one; with a group, the active card
// may be any of it, and the focus goes after the group's first.
watch(order, (now, before) => {
  if (active.value !== null && !now.includes(active.value)) {
    // One card named otherwise and the count the same, when the page says its last edit is a rename (or the next to redo: its
    // undo): the card stays active under its new id. Another loss (a discard after an add and a delete) is no rename.
    const gained = now.filter((id) => !before.includes(id))
    const lost = before.filter((id) => !now.includes(id))

    active.value = props.renaming === true && now.length === before.length && gained.length === 1 ? gained[0]! : afterLosses(before, lost, now)
  }
})

/** Puts the focus on the drawing's listbox, its active card as it is; false where there is none (the map). */
function focusDrawing(): boolean {
  if (!canvas.value || listbox.value === null) {
    return false
  }

  // Scrolls the drawing into view where it lies above the window (the panel stands under it from 768 to 1023 px).
  listbox.value.focus()

  return true
}

/**
 * The box that Shift and a drag on bare ground draw, null when none is drawn: where it began and where the pointer is,
 * in the drawing's own coordinates, so the zoom does not matter, and the pointer that draws it. It is the page's own,
 * since Vue Flow's box would also choose.
 */
const boxing = ref<{ pointer: number; start: { x: number; y: number }; now: { x: number; y: number } } | null>(null)

/** The box as the pane shows it, in the pane's pixels (the listbox's, which the pane fills). */
const boxShown = computed(() => {
  const box = boxing.value

  if (box === null) {
    return null
  }

  const { x, y, zoom } = viewport.value
  const shown = (point: { x: number; y: number }) => ({ x: point.x * zoom + x, y: point.y * zoom + y })

  return { from: shown(box.start), to: shown(box.now) }
})

/**
 * A press with Shift on bare ground (the pane, or a connection, which is inert to the pointer) starts a box, on the
 * canvas alone; one on a card is a Shift-click, and one on the flow's line beside a card starts none. The listbox
 * captures the pointer, so the release comes back here wherever it is. boxMouse() holds off Vue Flow's pan.
 */
function boxPress(event: PointerEvent): void {
  const target = event.target

  if (
    !canvas.value ||
    !event.shiftKey ||
    event.button !== 0 ||
    !event.isPrimary ||
    listbox.value === null ||
    !(target instanceof Element) ||
    target.closest('.vue-flow__pane') === null ||
    target.closest('.vue-flow__node') !== null
  ) {
    return
  }

  const at = screenToFlowCoordinate({ x: event.clientX, y: event.clientY })
  boxing.value = { pointer: event.pointerId, start: at, now: at }
  listbox.value.setPointerCapture(event.pointerId)
}

/**
 * Stops the `mousedown` that follows the `pointerdown` of a box, before d3-zoom hears it on Vue Flow's viewport: were
 * the view panned with the pointer, the box would hold nothing. Its default is kept: the drawing takes the focus, so
 * Escape reaches walk().
 */
function boxMouse(event: MouseEvent): void {
  if (boxing.value === null) {
    return
  }

  event.stopPropagation()
}

function boxMove(event: PointerEvent): void {
  if (boxing.value !== null && event.pointerId === boxing.value.pointer) {
    boxing.value = { ...boxing.value, now: screenToFlowCoordinate({ x: event.clientX, y: event.clientY }) }
  }
}

/** The box let go: the nodes whose cards lie wholly inside it, in the drawing's coordinates, along the route. */
function boxEnd(event: PointerEvent): void {
  const box = boxing.value

  if (box === null || event.pointerId !== box.pointer) {
    return
  }

  boxDropped()
  const end = screenToFlowCoordinate({ x: event.clientX, y: event.clientY })
  const cards = new Map(
    order.value.flatMap((id) => {
      const card = boxes.value.get(id)

      return card === undefined ? [] : [[id, card] as const]
    }),
  )

  emit('box', inside(cards, { x: box.start.x, y: box.start.y, width: end.x - box.start.x, height: end.y - box.start.y }))
}

/** The box ends without choosing (Escape, a pointer the browser took away), and the pointer is let go. */
function boxDropped(): void {
  const box = boxing.value
  boxing.value = null

  if (box !== null && listbox.value?.hasPointerCapture(box.pointer) === true) {
    listbox.value.releasePointerCapture(box.pointer)
  }
}

/**
 * A press of the main button on a card not chosen feeds Vue Flow that card alone, so its drag carries it alone; any
 * other press feeds the page's choice, one with Shift, Ctrl or Meta too, whose drag adds the card to it
 * (dragStarted()). Set on the pointer's press, before Vue Flow's drag reads `selected` on its first move.
 */
function cardPress(event: PointerEvent): void {
  const card = event.target instanceof Element ? event.target.closest('.vue-flow__node') : null
  const id = card?.getAttribute('data-id') ?? null
  const adds = event.shiftKey || event.ctrlKey || event.metaKey

  pressedAlone.value = event.button === 0 && !adds && id !== null && byId.value.has(id) && !chosenSet.value.has(id) ? id : null
}

/**
 * A drag of a card not chosen chooses it as it starts: alone, and it moves alone (cardPress()); with Shift, Ctrl or
 * Meta held it is added to the choice, as a Shift-click adds it, and the choice moves with it.
 */
function dragStarted({ node, event }: NodeDragEvent): void {
  finger = 'touches' in event ? { card: node.id, began: event } : null

  if (byId.value.has(node.id) && !chosenSet.value.has(node.id)) {
    emit('select', node.id, event.shiftKey || event.ctrlKey || event.metaKey)
  }
}

/**
 * Vue Flow changes a card's `selected` by itself: its pane's click clears every one, whatever `elements-selectable`
 * says. That is never the page's choice, so what the page feeds is put back once Vue Flow has applied its change (after
 * this handler, in the same call), and the next drag of a chosen card still carries every chosen card.
 */
function selectionChanged(changes: NodeChange[]): void {
  if (changes.some((change) => change.type === 'select')) {
    void nextTick(feedBack)
  }
}

function feedBack(): void {
  for (const node of getNodes.value) {
    if (byId.value.has(node.id) && node.selected !== fed.value.has(node.id)) {
      node.selected = fed.value.has(node.id)
    }
  }
}

// Vue Flow's `selected` is fed here, card by card, and only to the cards whose `selected` differs: when what it is fed
// changes (the choice, a press on a card that is not chosen), and when the cards do (one made anew comes with the
// choice's, whatever a press holds). After the drawing is drawn, so that Vue Flow holds every card; and once the
// drawing is mounted and its cards measured.
watch([fed, cardNodes], feedBack, { flush: 'post' })
onMounted(feedBack)

/**
 * A drag as Vue Flow's changes tell it. `node-drag-stop` is said by the card pressed, so not once that card has left
 * the graph (an undo during the drag), while a mouse drags the others on.
 */
function dragChanged(changes: NodeChange[]): void {
  const moves = changes.filter((change) => change.type === 'position')

  for (const { id, position, dragging } of moves) {
    if (dragging === true) {
      carried.value.set(id, position)
    }
  }

  if (moves.some((move) => move.dragging === false)) {
    setDown(moves.map((move) => move.id))
  }
}

/**
 * The card pressed is let go. Its drag ends here after a press made during it, which makes Vue Flow forget that a card
 * has moved.
 */
function dragStopped(): void {
  pressedAlone.value = null
  finger = null

  if (carried.value.size > 0) {
    setDown([...carried.value.keys()])
  }
}

/**
 * The cards of a drag at its end. Of cards that have all left the graph no move is said, so the page's line keeps the
 * words of what took them.
 */
function setDown(ids: string[]): void {
  carried.value = new Map()

  if (!cancelled && ids.some((id) => byId.value.has(id))) {
    dropped()
  }
}

/** After a drag, every position as a whole number: one move, of one card or of every chosen card. */
function dropped(): void {
  emit('moved', cardPlaces(getNodes.value))
}

function fit(): void {
  void fitView(canvas.value ? { padding: FIT_PADDING, minZoom: MIN_ZOOM, maxZoom: 1 } : { padding: MAP_PADDING, maxZoom: 1 })
}

/** The middle of what the drawing shows, in the drawing's own coordinates (those of the cards' places). */
function centre(): { x: number; y: number } {
  const { x, y, zoom } = viewport.value

  return { x: (dimensions.value.width / 2 - x) / zoom, y: (dimensions.value.height / 2 - y) / zoom }
}

/**
 * Brings the node's card into view when it is not wholly shown: the view moves so that the card is in its middle, at
 * the same zoom. A card already wholly shown leaves the view as it is.
 */
function reveal(id: string): void {
  const node = byId.value.get(id)

  if (node === undefined || !canvas.value) {
    return
  }

  const place = at(id)
  const size = cardSize(node)
  const { x, y, zoom } = viewport.value
  const { width, height } = dimensions.value
  const left = place.x * zoom + x
  const top = place.y * zoom + y

  if (left >= 0 && top >= 0 && left + size.width * zoom <= width && top + size.height * zoom <= height) {
    return
  }

  void setViewport({ x: width / 2 - (place.x + size.width / 2) * zoom, y: height / 2 - (place.y + size.height / 2) * zoom, zoom })
}

/**
 * Brings the cards of several nodes into view when they are not all wholly shown, as reveal() brings one: the box
 * around them goes to the view's middle, at the same zoom or, where it is larger than the view, at the zoom that shows
 * it whole with the fit's margin.
 */
function revealGroup(ids: readonly string[]): void {
  const found = ids.flatMap((id) => {
    const node = byId.value.get(id)

    return node === undefined ? [] : [{ ...at(id), ...cardSize(node) }]
  })

  if (found.length === 0 || !canvas.value) {
    return
  }

  const box = {
    left: Math.min(...found.map((card) => card.x)),
    top: Math.min(...found.map((card) => card.y)),
    right: Math.max(...found.map((card) => card.x + card.width)),
    bottom: Math.max(...found.map((card) => card.y + card.height)),
  }
  const { x, y, zoom } = viewport.value
  const { width, height } = dimensions.value

  if (box.left * zoom + x >= 0 && box.top * zoom + y >= 0 && box.right * zoom + x <= width && box.bottom * zoom + y <= height) {
    return
  }

  const wide = box.right - box.left
  const tall = box.bottom - box.top
  const to = wide * zoom <= width && tall * zoom <= height ? zoom : Math.max(MIN_ZOOM, Math.min(width / (wide * (1 + 2 * FIT_PADDING)), height / (tall * (1 + 2 * FIT_PADDING))))

  void setViewport({ x: width / 2 - ((box.left + box.right) / 2) * to, y: height / 2 - ((box.top + box.bottom) / 2) * to, zoom: to })
}

/**
 * The bottom-left of a card as the window shows it, where a menu the keyboard opens stands; null when it is not drawn.
 */
function cardCorner(id: string): { x: number; y: number } | null {
  const option = optionIds.value.get(id)
  const element = option === undefined ? null : (root.value?.querySelector(`#${CSS.escape(option)}`) ?? null)

  if (element === null) {
    return null
  }

  const box = element.getBoundingClientRect()

  return { x: box.left, y: box.bottom }
}

/**
 * A right-click on a card asks for its menu, at the pointer; the browser's own is not shown. Not on the map, nor on the
 * flow's line.
 */
function nodeMenu({ event, node }: { event: MouseEvent | TouchEvent; node: { id: string } }): void {
  if (!canvas.value || !byId.value.has(node.id) || !('clientX' in event)) {
    return
  }

  event.preventDefault()
  active.value = node.id
  emit('menu', { kind: 'node', id: node.id, at: { x: event.clientX, y: event.clientY } })
}

/**
 * A right-click on bare ground, or on a connection (which has no menu of its own), asks for the canvas's menu at that
 * point. A connection is drawn inert to the pointer, so its right-click reaches the pane and this handler; Vue Flow's
 * `edge-context-menu` never fires.
 */
function groundMenu(event: MouseEvent | TouchEvent): void {
  if (!canvas.value || !('clientX' in event)) {
    return
  }

  event.preventDefault()
  const at = { x: event.clientX, y: event.clientY }
  emit('menu', { kind: 'canvas', at, point: screenToFlowCoordinate(at) })
}

/** Whether the drag carries a type of the list of types, and the drawing takes one now. */
function carriesType(event: DragEvent): boolean {
  return canvas.value && props.droppable === true && event.dataTransfer !== null && event.dataTransfer.types.includes(TYPE_DRAG)
}

/**
 * A type dragged over the drawing may be let go: the drop is allowed as a copy. Anything else is left to the browser.
 */
function dragOver(event: DragEvent): void {
  if (carriesType(event)) {
    event.preventDefault()
    event.dataTransfer!.dropEffect = 'copy'
  }
}

/** A type let go on the drawing asks the page for its node at that point. */
function drop(event: DragEvent): void {
  if (!carriesType(event)) {
    return
  }

  const type = event.dataTransfer!.getData(TYPE_DRAG)

  if (type !== '') {
    event.preventDefault()
    emit('dropType', type, screenToFlowCoordinate({ x: event.clientX, y: event.clientY }))
  }
}

/**
 * For the page: `fit` shows every card, `centre` is where a card is added with none chosen and no point given, `reveal`
 * and `revealGroup` bring what was added into view, and `focusDrawing` takes the focus after an edit or a menu.
 * `shape`: the map's box on a phone takes its height from it.
 */
defineExpose({ fit, centre, reveal, revealGroup, focusDrawing, shape })

/**
 * Where the canvas begins: at 100% from the flow's start when its cards cannot all be read at once, else fitted
 * (graph/opening.ts). The start is the first trigger along the route; with none known, the card furthest left.
 */
function open(): void {
  const boxes = new Map(
    getNodes.value.filter((node) => node.type === 'card').map((node) => [node.id, { ...node.position, width: node.dimensions.width, height: node.dimensions.height }]),
  )
  const trigger = alongRoute(drawn.value).find((node) => node.trigger === true)
  const leftmost = [...boxes.values()].sort((a, b) => a.x - b.x || a.y - b.y)[0]
  const view = opening([...boxes.values()], (trigger === undefined ? undefined : boxes.get(trigger.id)) ?? leftmost ?? null, dimensions.value)

  if (view === null) {
    fit()
  } else {
    void setViewport(view)
  }
}

/**
 * The canvas opens once a graph's nodes are measured, and again only when `openKey` changes (another version), not for
 * an edit of the graph; the map always fits.
 */
let opened = false

watch(
  () => props.openKey,
  () => {
    opened = false
  },
)

function measured(): void {
  feedBack()

  if (!canvas.value) {
    fit()
  } else if (!opened) {
    opened = true
    open()
  }
}

// On the map, a connection back that moves and a chip that comes, moves or goes are fitted into the view again.
watch(
  () => roomNodes.value.map((room) => `${room.position.x},${room.position.y}`).join(' '),
  () => {
    if (!canvas.value) {
      void nextTick(fit)
    }
  },
)

const root = ref<HTMLElement | null>(null)
const toolbar = ref<HTMLElement | null>(null)
let observer: ResizeObserver | null = null
/** The drawing's size when it was last seen, so a change of it can keep what was in the middle in the middle. */
let seen: { width: number; height: number } | null = null

/**
 * The canvas's box changes size when the window does, or when a column beside or above it comes or goes: the point that
 * was in the middle of what is shown stays in the middle, at the same zoom, so the view does not jump. Before the
 * canvas has opened its view there is nothing to keep: the opening view is made for the size the box has then.
 */
function resized(width: number, height: number): void {
  const before = seen
  seen = { width, height }

  if (before === null || !opened || (before.width === width && before.height === height) || !(width > 0) || !(height > 0)) {
    return
  }

  const { x, y, zoom } = viewport.value
  void setViewport({ x: x + (width - before.width) / 2, y: y + (height - before.height) / 2, zoom })
}

onMounted(() => {
  if (root.value === null) {
    return
  }

  observer = canvas.value
    ? new ResizeObserver((entries) => {
        const size = entries.at(-1)?.contentRect

        if (size !== undefined) {
          resized(size.width, size.height)
        }
      })
    : new ResizeObserver(() => fit())
  observer.observe(root.value)
})

onBeforeUnmount(() => observer?.disconnect())

// A drawing that goes while a port is dragged (the list shown, another page) ends the drag, so the status line is not left
// with the hint. The listener for the release's own click goes with the drawing.
onBeforeUnmount(() => {
  if (dragging.value) {
    connectOver()
  }

  document.removeEventListener('click', clickPast, { capture: true })
})

const arrows = (event: KeyboardEvent): void => walkToolbar(toolbar.value, event)
</script>

<template>
  <!-- A container named "drawing": below 640 px of its width the small map is not drawn (styles.css). -->
  <div
    ref="root"
    class="plexus-graph @container/drawing relative h-full min-h-0 w-full"
    :class="{ 'plexus-map': !canvas, 'is-connecting': dragging, 'is-refusing': refused !== null, 'is-over-own': pointed?.drop === 'own' }"
    @pointermove="pointerMoved"
    @pointerleave="pointerLeft"
    @pointercancel="pointerLeft"
  >
    <!-- On the canvas the drawing is one tab stop, a list of options (its cards): the DOM focus stays on the list and
         the active card is named by aria-activedescendant. The map is hidden from a screen reader and holds no tab
         stop. -->
    <div
      ref="listbox"
      :aria-hidden="canvas ? undefined : 'true'"
      :role="canvas ? 'listbox' : undefined"
      :aria-label="canvas ? 'The drawing' : undefined"
      :aria-multiselectable="canvas ? 'true' : undefined"
      :aria-activedescendant="canvas ? activeOption : undefined"
      :tabindex="canvas ? 0 : undefined"
      class="absolute inset-0"
      @focus="gained"
      @blur="focused = false"
      @keydown="walk"
      @dragover="dragOver"
      @drop="drop"
      @pointerdown.capture="
        cardPress($event);
        boxPress($event)
      "
      @pointermove="boxMove"
      @pointerup="boxEnd"
      @pointercancel="boxDropped"
      @lostpointercapture="boxDropped"
      @mousedown.capture="
        dragEnded = false;
        boxMouse($event)
      "
      @touchstart.capture.passive="dragEnded = false"
      :class="canvas ? 'bg-ground bg-[radial-gradient(var(--color-grid)_1px,transparent_1px)] bg-size-[20px_20px]' : 'bg-surface'"
    >
      <VueFlow
        :id="flowId"
        :nodes="nodes"
        :edges="edges"
        :min-zoom="canvas ? MIN_ZOOM : 0.01"
        :max-zoom="canvas ? MAX_ZOOM : 1"
        :nodes-draggable="canvas && movable"
        :node-drag-threshold="dragThreshold"
        :nodes-connectable="connecting"
        :connection-mode="ConnectionMode.Strict"
        :elements-selectable="false"
        :nodes-focusable="false"
        :edges-focusable="false"
        :edges-updatable="false"
        :connect-on-click="false"
        :auto-pan-on-connect="drag !== 'stopped'"
        :disable-keyboard-a11y="true"
        :delete-key-code="null"
        :selection-key-code="null"
        :multi-selection-key-code="null"
        :zoom-activation-key-code="null"
        :pan-activation-key-code="null"
        :pan-on-drag="canvas"
        :zoom-on-scroll="canvas"
        :zoom-on-pinch="canvas"
        :zoom-on-double-click="canvas"
        :pan-on-scroll="false"
        :prevent-scrolling="canvas"
        @nodes-initialized="measured"
        @node-click="({ node, event }) => byId.has(node.id) && select(node.id, event)"
        @node-context-menu="nodeMenu"
        @pane-context-menu="groundMenu"
        @node-drag-start="dragStarted"
        @node-drag-stop="dragStopped"
        @nodes-change="
          selectionChanged($event);
          dragChanged($event)
        "
        @connect-start="connectStarted"
        @connect-end="connectEnded"
        @connect="connected"
      >
        <template #node-card="{ id }">
          <NodeCard v-if="byId.get(id)" :node="byId.get(id)!" :chosen="chosenNow.has(id)" :focused="focused && active === id" :lit="lit?.nodes.has(id) ?? false" :connectable="connecting" :node-of="nodeOf" :refused="refused === id" :dragged="draggedOn(id)" />
        </template>

        <template #edge-back="edge">
          <BackEdge
            :id="edge.id"
            :source="edge.source"
            :target="edge.target"
            :source-x="edge.sourceX"
            :source-y="edge.sourceY"
            :target-x="edge.targetX"
            :target-y="edge.targetY"
            :data="edge.data"
            :boxes="boxesNow"
          />
        </template>

        <template #node-room>
          <div aria-hidden="true"></div>
        </template>

        <template #node-started="{ id }">
          <StartedLine v-if="started?.has(id.slice(STARTED.length)) && startedTo !== undefined" :line="started.get(id.slice(STARTED.length))!" :to="startedTo" :may="startedMay" in-drawing />
        </template>

        <template #node-dot="{ id }">
          <div
            class="relative box-border flex cursor-pointer items-center gap-2 rounded-[14px] border-solid px-4 font-mono"
            :class="[
              waitsAt(id) ? 'border-warn-ink text-ink' : lit === null ? 'border-card-line text-ink' : lit.nodes.has(id) ? 'border-accent text-ink' : 'border-line-strong text-muted',
              running?.node === id && !waitsAt(id) ? 'bg-fail-tint' : 'bg-surface',
              chosenNow.has(id) && !waitsAt(id) ? 'shadow-[0_0_0_6px_var(--color-accent),0_0_0_18px_var(--color-ring-tint)]' : '',
            ]"
            :style="{
              width: `${CARD_WIDTH}px`,
              height: `${MAP_HEIGHT}px`,
              borderWidth: waitsAt(id) || (lit !== null && lit.nodes.has(id)) ? '6px' : '3px',
              fontSize: '24px',
            }"
          >
            <!-- The node at work: a halo that pulses (still, with reduced motion) and a chip under it that counts its
                 time. The node a run waits at: a halo that stands still, which a ring of the chosen would cover, and a
                 chip that says for what. -->
            <TriangleMark v-if="failed?.has(id)" :size="34" :drawing="14" class="pointer-events-none absolute -left-px bottom-full mb-[25px] fill-none stroke-fail-ink stroke-[1.3] [stroke-linecap:round] [stroke-linejoin:round]" />
            <span v-if="running?.node === id" class="pointer-events-none absolute -z-10 rounded-[30px]" :class="waitsAt(id) ? '-inset-6 bg-wait-tint' : 'plexus-at-work -inset-[22px] bg-ring-tint'"></span>
            <Handle type="target" :position="Position.Left" :connectable="false" />
            <span class="min-w-0 truncate whitespace-nowrap leading-[32px]">{{ id }}</span>
            <WaitMark v-if="waitsAt(id)" :size="26" class="ml-auto" />
            <span v-if="(visits?.get(id) ?? 0) > 1" :class="waitsAt(id) ? '' : 'ml-auto'" class="flex-none rounded-md bg-accent px-1.5 text-[20px] leading-[30px] text-surface">{{ visits?.get(id) }}×</span>
            <Handle type="source" :position="Position.Right" :connectable="false" />
            <span
              v-if="running?.node === id"
              class="pointer-events-none absolute left-1/2 top-full -translate-x-1/2 whitespace-nowrap rounded-full px-4 text-[20px] leading-[34px] text-surface"
              :class="waitsAt(id) ? 'bg-warn-ink' : 'bg-accent'"
              :style="{ marginTop: `${chipTop}px` }"
              >{{ running.words }}</span
            >
          </div>
        </template>

        <MiniMap
          v-if="canvas"
          position="bottom-right"
          :width="202"
          :height="120"
          :pannable="false"
          :zoomable="false"
          :node-class-name="(node) => (node.type === 'started' ? 'plexus-minimap-skip' : '')"
          aria-label="Map of the whole flow"
          aria-hidden="true"
        />
      </VueFlow>

      <ChoiceBox v-if="boxShown !== null" :from="boxShown.from" :to="boxShown.to" />
    </div>

    <!-- After the drawing in the page, so Tab reaches the list of options first and the view's buttons next. -->
    <div
      v-if="canvas"
      ref="toolbar"
      role="toolbar"
      aria-label="View"
      class="absolute bottom-4 left-4 z-10 flex max-w-[calc(100%-2rem)] flex-wrap items-center gap-1 rounded-[10px] border border-line bg-surface p-1 shadow-card @min-[640px]/drawing:max-w-[calc(100%-264px)]"
      @keydown="arrows"
    >
      <button type="button" aria-label="Zoom out" class="h-[30px] w-[30px] cursor-pointer rounded-md border-0 bg-surface text-ink" @click="zoomOut()">
        <span aria-hidden="true">&minus;</span>
      </button>
      <button
        type="button"
        :aria-label="`${percent}%, zoom to 100%`"
        class="h-[30px] min-w-11 cursor-pointer rounded-md border-0 bg-surface px-1 text-center text-[13px] text-ink"
        @click="zoomTo(1)"
      >
        {{ percent }}%
      </button>
      <button type="button" aria-label="Zoom in" class="h-[30px] w-[30px] cursor-pointer rounded-md border-0 bg-surface text-ink" @click="zoomIn()">
        <span aria-hidden="true">+</span>
      </button>
      <button type="button" class="h-[30px] cursor-pointer border-0 border-l border-solid border-line bg-surface px-2.5 text-[13px] text-ink" @click="fit()">
        Fit to view
      </button>
      <slot name="toolbar" />
    </div>

    <!-- Last, over the drawing and its toolbar, inside the drawing's own box. -->
    <ConnectNote v-if="pointed !== null" :drop="pointed.drop" :already="pointed.already" :port="pointed.port" :to="pointed.to" :by="pointed.by" :pointer="pointer" :room="dimensions" />
  </div>
</template>
