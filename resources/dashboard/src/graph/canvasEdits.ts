import { computed, onScopeDispose, shallowRef, watch } from 'vue'
import { sameConfig, useEditedGraph, type EditedCopy, type Graph } from './edit'
import { alreadyWords, choiceWords, connectedWords, deletedManyWords, deletedWords, disconnectedManyWords, disconnectedWords, doneWords, duplicatedWords, keyWords, label, pastedWords, tipWords } from './editWords'
import { duplicatedGroup } from './duplicate'
import { EMPTY, keysChanged, record, redo as redoOf, samePlaces, seal as sealOf, undo as undoOf, type EditKind, type Entry, type History, type Snapshot } from './history'
import { leadsAlready } from './connectTarget'
import { connectionsOf } from './panelWords'
import type { Pasted } from './paste'
import { resumed, type KeptVersion } from './keptEdits'
import type { FormOf } from './readers'
import { nodeIds, type Positions } from './shape'
import { layoutToSave } from './shapeEdit'
import { has, without } from '../plain'

type Config = Record<string, unknown>

export interface CanvasEditsOptions {
  /** The stored graph of the version that is open; null while none is. */
  stored: () => Graph | null
  /** The page's `editing`: whether the reader may change the graph's shape and settings. */
  mayEdit: () => boolean
  /** `can.change`: whether the reader may move the cards and tidy them. */
  mayArrange: () => boolean
  layout: { save(positions: Positions): void }
  mac: boolean
  /** The fields of a node, by which a rename, a duplicate and a paste carry the settings that name a node. */
  formOf: FormOf
}

export type CanvasEdits = ReturnType<typeof useCanvasEdits>

/**
 * Every edit of the canvas as a command: the edited copy of the graph, the cards' places, the places of the stored
 * nodes deleted since (`gone`) and the choice, held here; each command is recorded in the history for Undo and Redo, and
 * a layout is asked of the page's save exactly when the places of the stored version's nodes change.
 */
export function useCanvasEdits(options: CanvasEditsOptions) {
  const edit = useEditedGraph(options.stored, options.formOf)
  const places = shallowRef<Positions>({})
  const goneHeld = shallowRef<Positions>({})
  const held = shallowRef<readonly string[]>([])
  const said = shallowRef('')
  const times = shallowRef(0)
  const history = shallowRef<History<EditedCopy>>(EMPTY)
  const keys = keyWords(options.mac)

  const chosen = computed((): readonly string[] => {
    const graph = edit.graph.value

    return graph === null ? [] : held.value.filter((id) => graph.nodes.some((node) => node.id === id))
  })

  const reader = (): 'edit' | 'arrange' => (options.mayEdit() ? 'edit' : 'arrange')
  const canUndo = computed(() => history.value.done.length > 0)
  const canRedo = computed(() => history.value.undone.length > 0)
  const undoTip = computed(() => {
    const top = history.value.done[history.value.done.length - 1]

    return tipWords('undo', top?.label ?? null, history.value.done.length, reader(), history.value.dropped)
  })
  const redoTip = computed(() => {
    const top = history.value.undone[history.value.undone.length - 1]

    return tipWords('redo', top?.label ?? null, history.value.undone.length, reader(), false)
  })

  /** Whether the last edit done, or the next to redo, is a rename: a card that is gone while another has come is then that card renamed. */
  const renaming = computed(() => history.value.done[history.value.done.length - 1]?.kind === 'rename' || history.value.undone[history.value.undone.length - 1]?.kind === 'rename')

  // Another stored graph (another version opened, a save that goes to the new one, the same one read again): the history
  // of the one before is no history of this one. The history itself never clears `dropped`; EMPTY does.
  watch(
    options.stored,
    () => {
      history.value = EMPTY
    },
    { flush: 'sync' },
  )

  onScopeDispose(() => {
    history.value = EMPTY
  })

  function snapshot(): Snapshot<EditedCopy> {
    return { copy: edit.snapshot(), positions: places.value, gone: goneHeld.value, chosen: held.value }
  }

  function put(from: Snapshot<EditedCopy>): void {
    edit.restore(from.copy)
    places.value = from.positions
    goneHeld.value = from.gone
    held.value = from.chosen
  }

  /** What a layout save holds for a snapshot: each position under the id its node has in the stored version, by the snapshot's own origins. */
  function layoutOf(from: Snapshot<EditedCopy>): Positions {
    const copy = from.copy
    const base = options.stored()
    const origin = (id: string): string | null =>
      copy !== null ? (copy.origins.get(id) ?? null) : base?.nodes.some((node) => node.id === id) === true ? id : null

    return layoutToSave(from.positions, origin, from.gone)
  }

  /** The layout's rule: one who may arrange asks a save when the places of the stored version's nodes changed. */
  function ask(before: Snapshot<EditedCopy>, after: Snapshot<EditedCopy>): void {
    if (!options.mayArrange()) {
      return
    }

    const next = layoutOf(after)

    if (!samePlaces(layoutOf(before), next)) {
      options.layout.save(next)
    }
  }

  /**
   * Whether two copies give the node the same settings and the same edges leaving it: the way a setting typed back is
   * seen when an earlier edit made the copies other objects.
   */
  function sameSettings(id: string): (a: EditedCopy | null, b: EditedCopy | null) => boolean {
    const graphOf = (copy: EditedCopy | null): Graph | null => copy?.graph ?? options.stored()
    const configOf = (copy: EditedCopy | null): Config | undefined => graphOf(copy)?.nodes.find((node) => node.id === id)?.config
    const leaving = (copy: EditedCopy | null): string[] =>
      (graphOf(copy)?.edges ?? [])
        .filter((edge) => edge.from === id)
        .map((edge) => `${edge.port}\u0000${edge.to}`)
        .sort()

    return (a, b) => {
      const was = configOf(a)
      const now = configOf(b)

      return a === b || (was !== undefined && now !== undefined && sameConfig(was, now) && leaving(a).join('\u0001') === leaving(b).join('\u0001'))
    }
  }

  /** Records what `change` did, as an edit of the kind with the label `words` gives once it is done; asks the layout by the rule. */
  function run(kind: EditKind, words: () => string, joins: Entry<EditedCopy>['joins'], change: () => void): void {
    if (kind !== 'settings') {
      seal()
    }

    const before = snapshot()

    change()

    const after = snapshot()

    history.value = record(history.value, { kind, label: words(), before, after, joins }, joins === null ? undefined : sameSettings(joins.node))
    ask(before, after)
  }

  /** What the canvas says now, and one more saying counted: the same words said again are told again by the status line. */
  function tell(words: string): void {
    said.value = words
    times.value++
  }

  /**
   * What the canvas says now, no saying counted: for a command that only puts the choice's sentence back after an edit that
   * says nothing of its own. Words that changed are heard as any change of the line; the same words are not said again.
   */
  function settle(words: string): void {
    said.value = words
  }

  function say(words: string): void {
    tell(words)
  }

  /** Puts `now` on the status line where it still says `was`, no saying counted: a rename's words once the check answers. */
  function restate(was: string, now: string): void {
    if (said.value === was) {
      said.value = now
    }
  }

  function choose(ids: readonly string[]): void {
    held.value = [...ids]
    tell(choiceWords(chosen.value))
  }

  /** A version opened: its places, nothing gone, that node chosen, the history empty. */
  function arrive(placed: Positions, first: string | null): void {
    edit.reset()
    places.value = placed
    goneHeld.value = {}
    history.value = EMPTY
    choose(first === null ? [] : [first])
  }

  /**
   * Puts kept edits back over a version that has arrived, with nothing behind them to undo: a stored node's card stands
   * where it is now, an added one's where it was kept, and the chosen node stays chosen under the id it then has.
   */
  function resume(kept: KeptVersion): void {
    const base = options.stored()

    if (base === null) {
      return
    }

    const { graph, origins } = resumed(kept, base)
    const now = places.value
    const at = (from: Positions, id: string): Positions[string][] => (has(from, id) ? [{ ...from[id]! }] : [])
    const left = new Set(origins.values())

    edit.resume({ graph, origins })
    places.value = Object.fromEntries(
      [...origins].flatMap(([id, was]) => (was === null ? at(kept.places, id) : at(now, was)).map((place) => [id, place])),
    )
    goneHeld.value = Object.fromEntries(
      base.nodes.filter(({ id }) => !left.has(id)).flatMap(({ id }) => [...at(now, id), ...at(kept.gone, id)].slice(0, 1).map((place) => [id, place])),
    )
    held.value = [...origins].filter(([, was]) => was !== null && held.value.includes(was)).map(([id]) => id)
    history.value = EMPTY
    settle(choiceWords(chosen.value))
  }

  /** A node the copy has and the page has no place for is placed; nothing is recorded. */
  function place(next: Positions): void {
    places.value = next
  }

  /** Nothing joins to the last entry from now on. */
  function seal(): void {
    history.value = sealOf(history.value)
  }

  /** Adds a node of the type at the place, with the starting settings given (none unless given), and chooses it. */
  function add(type: string, at: { x: number; y: number }, config: Config = {}): string {
    if (!options.mayEdit()) {
      return ''
    }

    let id = ''

    run(
      'add',
      () => label.add(id),
      null,
      () => {
        id = edit.add(type, config)

        if (id !== '') {
          places.value = { ...places.value, [id]: { x: at.x, y: at.y } }
          held.value = [id]
          tell(choiceWords([id]))
        }
      },
    )

    return id
  }

  /** The ids of those given that the graph has, each once, in the order given. */
  function inGraph(graph: Graph, ids: readonly string[]): string[] {
    const have = nodeIds(graph.nodes)

    return [...new Set(ids)].filter((id) => have.has(id))
  }

  /** How many connections leave the nodes or reach them; one among them counts once. */
  function connectionsAmong(graph: Graph, ids: readonly string[]): number {
    const group = new Set(ids)

    return graph.edges.filter((edge) => group.has(edge.from) || group.has(edge.to)).length
  }

  /**
   * Deletes nodes as one edit: a stored node's place is kept by its stored id, an added node's is dropped, nothing is
   * chosen. `readers` are the nodes outside the group that read any node of it, said as the caller computed them.
   */
  function remove(ids: readonly string[], readers: readonly string[]): boolean {
    const graph = edit.graph.value
    const found = graph === null ? [] : inGraph(graph, ids)

    if (!options.mayEdit() || graph === null || found.length === 0) {
      return false
    }

    const connections = found.length === 1 ? connectionsOf(graph.edges, found[0]!) : connectionsAmong(graph, found)

    run(
      'delete',
      () => label.delete(found),
      null,
      () => {
        const gone = new Map<string, { x: number; y: number }>()

        for (const id of found) {
          const was = edit.origin(id)

          if (was !== null && has(places.value, id)) {
            gone.set(was, places.value[id]!)
          }
        }

        edit.removeMany(found)
        places.value = without(places.value, found)
        goneHeld.value = Object.fromEntries([...Object.entries(without(goneHeld.value, gone.keys())), ...gone])
        held.value = []
        tell(found.length === 1 ? deletedWords(found[0]!, connections, readers, keys.undo) : deletedManyWords(found.length, connections, readers, keys.undo))
      },
    )

    return true
  }

  /**
   * Renames a node, its place, its choice and every setting that reads it following; answers the sentence when the id is
   * refused, else null. The status line says what `words` make of how many settings followed, else what is chosen.
   */
  function rename(from: string, to: string, words?: (changed: number) => string): string | null {
    if (!options.mayEdit()) {
      return null
    }

    let problem: string | null = null

    run(
      'rename',
      () => label.rename(from, to),
      null,
      () => {
        problem = edit.rename(from, to)

        if (problem !== null || from === to) {
          return
        }

        places.value = Object.fromEntries(Object.entries(places.value).map(([key, at]) => [key === from ? to : key, at]))
        held.value = held.value.map((id) => (id === from ? to : id))
        settle(words === undefined ? choiceWords(chosen.value) : words(edit.renameChanged()))
      },
    )

    return problem
  }

  function connect(from: string, port: string, to: string): void {
    if (options.mayEdit()) {
      run(
        'connect',
        () => label.connect(port, to),
        null,
        () => {
          const graph = edit.graph.value
          const was = graph?.edges.find((edge) => edge.from === from && edge.port === port && edge.to !== to)?.to ?? ''

          // The judgement the words at a dragged line's end ask too: a port that already leads there is left as it is.
          if (graph === null || leadsAlready(graph, from, port, to)) {
            tell(alreadyWords(port, to))

            return
          }

          edit.connect(from, port, to)
          tell(connectedWords(port, to, was))
        },
      )
    }
  }

  function disconnect(from: string, port: string): void {
    if (options.mayEdit()) {
      run(
        'disconnect',
        () => label.disconnect(port),
        null,
        () => {
          edit.disconnect(from, port)
          settle(choiceWords(chosen.value))
        },
      )
    }
  }

  /**
   * Copies nodes as one edit, the group keeping its shape with its top-left corner at `at`; the copies are chosen. Answers
   * their ids in the group's order, or null when none is made (a trigger, a node gone, or one who may not edit).
   */
  function duplicate(ids: readonly string[], at: { x: number; y: number }): string[] | null {
    const graph = edit.graph.value
    const found = graph === null ? [] : inGraph(graph, ids)

    if (!options.mayEdit() || graph === null || found.length === 0) {
      return null
    }

    const made = duplicatedGroup(graph, found, options.formOf)

    if (made.nodes.length === 0) {
      tell(duplicatedWords([], made.triggers))

      return null
    }

    const copied = made.pairs.map(([from]) => from)
    const corner = copied.reduce<{ x: number; y: number } | null>((top, id) => {
      const place = has(places.value, id) ? places.value[id]! : null

      return place === null ? top : { x: Math.min(top?.x ?? place.x, place.x), y: Math.min(top?.y ?? place.y, place.y) }
    }, null)

    run(
      'duplicate',
      () => label.duplicate(copied),
      null,
      () => {
        const placed = Object.fromEntries(
          made.pairs.map(([from, to]) => {
            const place = has(places.value, from) ? places.value[from]! : null

            return [to, corner === null || place === null ? { x: at.x, y: at.y } : { x: at.x + place.x - corner.x, y: at.y + place.y - corner.y }]
          }),
        )

        edit.insert(made.nodes, made.edges)
        places.value = { ...places.value, ...placed }
        held.value = made.nodes.map((node) => node.id)
        tell(duplicatedWords(made.pairs, made.triggers))
      },
    )

    return made.nodes.map((node) => node.id)
  }

  /**
   * Pastes nodes as one edit: each at `at` plus its place among the pasted, and chosen. Answers their ids, or null when none is
   * made: a trigger alone, nothing stored, no right to edit, or a paste for another graph (an id this graph holds, nothing said).
   */
  function paste(made: Pasted, at: { x: number; y: number }, from: string | null): string[] | null {
    if (!options.mayEdit() || edit.graph.value === null) {
      return null
    }

    const taken = nodeIds(edit.graph.value.nodes)

    if (made.nodes.some((node) => taken.has(node.id))) {
      return null
    }

    if (made.nodes.length === 0) {
      tell(pastedWords(made, from))

      return null
    }

    const ids = made.nodes.map((node) => node.id)

    run(
      'paste',
      () => label.paste(ids),
      null,
      () => {
        const placed = Object.fromEntries(
          ids.map((id) => {
            const offset = has(made.places, id) ? made.places[id]! : { x: 0, y: 0 }

            return [id, { x: at.x + offset.x, y: at.y + offset.y }]
          }),
        )

        edit.insert(made.nodes, made.edges)
        places.value = { ...places.value, ...placed }
        held.value = ids
        tell(pastedWords(made, from))
      },
    )

    return ids
  }

  /** Takes every connection of the nodes away as one edit; answers how many went, 0 and nothing recorded when there were none. */
  function disconnectAll(ids: readonly string[]): number {
    const graph = edit.graph.value
    const found = graph === null ? [] : inGraph(graph, ids)

    if (!options.mayEdit() || graph === null || found.length === 0) {
      return 0
    }

    const count = found.length === 1 ? connectionsOf(graph.edges, found[0]!) : connectionsAmong(graph, found)
    const words = (went: number): string => (found.length === 1 ? disconnectedWords(found[0]!, went) : disconnectedManyWords(found.length, went))

    if (count === 0) {
      tell(words(0))

      return 0
    }

    run(
      'disconnect-all',
      () => label.disconnectAll(found),
      null,
      () => {
        edit.disconnectAll(found)
        tell(words(count))
      },
    )

    return count
  }

  /**
   * A node's settings; those of the same keys of the same node are joined while typed, until sealed. With `ports`, the
   * edges leaving the node by each `from` leave by its `to` in the same step: a label of its routing class renamed.
   */
  function setConfig(id: string, config: Config, ports?: readonly { from: string; to: string }[]): void {
    const was = edit.graph.value?.nodes.find((node) => node.id === id)?.config

    if (!options.mayEdit() || was === undefined) {
      return
    }

    run(
      'settings',
      () => label.settings(id),
      { node: id, keys: keysChanged(was, config) },
      () => {
        if (ports === undefined || ports.length === 0) {
          edit.setConfig(id, config)
        } else {
          edit.setConfigWithPorts(id, config, ports)
        }
        settle(choiceWords(chosen.value))
      },
    )
  }

  /** The cards moved to the places `next`: a drag of one card or of several. */
  function moved(next: Positions): void {
    if (!options.mayArrange()) {
      return
    }

    const now = places.value
    const ids = Object.keys(next).filter((id) => !has(now, id) || now[id]!.x !== next[id]!.x || now[id]!.y !== next[id]!.y)

    run(
      'move',
      () => label.move(ids),
      null,
      () => {
        places.value = { ...now, ...next }
        settle(choiceWords(chosen.value))
      },
    )
  }

  /** Every card moved at once by the arranger. */
  function tidy(next: Positions): void {
    if (!options.mayArrange()) {
      return
    }

    run(
      'tidy',
      () => label.tidy,
      null,
      () => {
        places.value = next
        settle(choiceWords(chosen.value))
      },
    )
  }

  /** Puts a snapshot back whole, asks the layout by the rule, and says what was done. */
  function step(way: 'undo' | 'redo'): Entry<EditedCopy> | null {
    seal()

    const found = way === 'undo' ? undoOf(history.value) : redoOf(history.value)

    if (found === null) {
      tell(tipWords(way, null, 0, 'edit', false).what)

      return null
    }

    const before = snapshot()
    const after = way === 'undo' ? found.entry.before : found.entry.after

    history.value = found.history
    put(after)
    tell(doneWords(way, found.entry.label))
    ask(before, after)

    return found.entry
  }

  /**
   * Before the copy is given up: the places become the stored graph's again (a renamed node under its stored id, a
   * deleted node where it was, nothing for an added one), nothing is gone and both lists are empty. It saves nothing.
   */
  function discard(): void {
    places.value = layoutToSave(places.value, edit.origin, goneHeld.value)
    goneHeld.value = {}
    edit.reset()
    history.value = EMPTY
    settle(choiceWords(chosen.value))
  }

  return {
    graph: edit.graph,
    isEdited: edit.isEdited,
    origin: edit.origin,
    positions: computed(() => places.value),
    gone: computed(() => goneHeld.value),
    chosen,
    said: computed(() => said.value),
    saidTimes: computed(() => times.value),
    canUndo,
    canRedo,
    renaming,
    undoTip,
    redoTip,
    /** What a layout save holds now. */
    toStore: (): Positions => layoutToSave(places.value, edit.origin, goneHeld.value),
    arrive,
    resume,
    place,
    choose,
    say,
    restate,
    seal,
    add,
    remove,
    rename,
    /** How many settings the last rename rewrote. */
    renameChanged: edit.renameChanged,
    connect,
    disconnect,
    duplicate,
    paste,
    disconnectAll,
    setConfig,
    moved,
    tidy,
    /** The last edit done, which an Undo would take back. */
    last: (): Entry<EditedCopy> | null => history.value.done[history.value.done.length - 1] ?? null,
    undo: (): Entry<EditedCopy> | null => step('undo'),
    redo: (): Entry<EditedCopy> | null => step('redo'),
    discard,
  }
}
