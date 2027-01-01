import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import Canvas from './Canvas.vue'
import { ApiError } from '../api'
import { read, remove, write, type Entry } from '../drafts/store'
import { writtenElsewhere, writtenWhileAsked } from '../drafts/testing'
import type { KeptVersion } from '../graph/keptEdits'
import { announce } from '../graph/saveVersion'
import { tidy } from '../graph/place'
import type { GraphNode, InputTakes } from '../types'
import { canvasPlace } from '../navigation'
import { AnchorStub, button, choose as select, configuredAt, control, mountsApps, settleTimers, type, typeNoNumber, words } from '../testing'
import { FAST_POLL_MS } from '../runs'
import { portedNode } from '../graph/testing'
import { stubLayout } from '../values/fixture'
import { REGISTRY as FORMS, head } from '../components/testing'

const { get, put, post } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn() }))
/** The drawing's `select`, as the stand-in hands it to a test. */
const drawn = vi.hoisted(() => ({ select: (_id: string): void => {}, attrs: {} as Record<string, unknown>, toolbar: false, focused: vi.fn((): boolean => false) }))
/** The router's stand-in: where the page went, and what it registered for a move to another version and to another page. */
const router = vi.hoisted(() => ({ push: vi.fn(), update: [] as (() => unknown)[], leave: [] as (() => unknown)[] }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put, post }))
vi.mock('vue-router', async () => ({ useRouter: () => ({ push: router.push, resolve: (place: unknown) => ({ fullPath: `address of ${JSON.stringify(place)}` }) }), useRoute: () => ({ name: 'canvas', params: { slug: 'f', number: '1' }, query: {} }), onBeforeRouteLeave: (guard: () => unknown) => router.leave.push(guard), onBeforeRouteUpdate: (guard: () => unknown) => router.update.push(guard), RouterLink: (await import('../testing')).NoLinkStub }))
vi.mock('../components/GraphCanvas.vue', async () => {
  const { defineComponent } = await import('vue')

  return {
    default: defineComponent({
      name: 'GraphCanvas',
      inheritAttrs: false,
      setup(_, { attrs, expose, slots }) {
        expose({ focusDrawing: drawn.focused, fit: () => {}, reveal: () => {} })
        drawn.attrs = attrs
        drawn.select = (id) => (attrs.onSelect as (id: string, add: boolean) => void)(id, false)

        return () => (drawn.toolbar ? slots.toolbar?.() : null)
      },
    }),
  }
})

const node = (id: string) => ({ ...portedNode(id, 'agent', ['out']), config: { extra: { a: 1 } } })
const GRAPH = { nodes: [node('Classify'), node('Reply')], edges: [] }
const VERSION = { id: 1, number: 1, state: 'draft', hash: 'abc', note: null, author: null, readable: true, problems: [], graph: GRAPH, positions: { Classify: { x: 0, y: 0 }, Reply: { x: 300, y: 0 } }, knowledge: [], skills: [], held_skills: [], held_knowledge: [], flow: { slug: 'f', name: 'F', active_version: null }, can: { change: true, export: true, edit: true, activate: false, evaluate: false }, evaluation: null, latest_evaluation: null, evaluation_checked: true, components_changed: null, calls_model: false, why_not_activatable: null, passed_by: null, nodes: 2, created_at: null, passed_at: null }
const REGISTRY = { nodes: [{ type: 'agent', label: 'Agent', trigger: false, form: [{ key: 'extra', label: 'Extra', kind: 'json' }, { key: 'cases', label: 'Cases', kind: 'cases' }] }], tools: [], guards: [], histories: [], sources: [], models: [], default_model: null, skills: [], tool_details: [], records: [], events: [] }

/** What the page reads; a test changes it before it opens the page. */
let version: typeof VERSION
let versions: { id: number; number: number }[]

beforeEach(() => {
  localStorage.clear()
  configuredAt('/plexus', 'anna')
  version = VERSION
  versions = [VERSION]
  router.push.mockReset()
  router.update.length = 0
  router.leave.length = 0
  drawn.toolbar = false
  stubLayout()
  get.mockReset().mockImplementation(async (path: string) => {
    if (path === 'registry') {
      return REGISTRY
    }

    if (path === 'versions/1') {
      return { version: JSON.parse(JSON.stringify(version)) }
    }

    if (path === 'versions/2') {
      return { version: JSON.parse(JSON.stringify(NEWER)) }
    }

    return path.endsWith('/versions') ? { flow: { slug: 'f', name: 'F' }, versions } : { flow: { slug: 'f', name: 'F', active_version: null, latest_version: { id: 1, number: 1 } }, can: {} }
  })
  put.mockReset().mockResolvedValue({})
  post.mockReset().mockResolvedValue({ valid: true, problems: [], nodes: {} })
})

const { mount, unmount } = mountsApps()

afterEach(() => {
  vi.restoreAllMocks()
})

async function opened(number = ref('1')): Promise<HTMLElement> {
  const { root } = mount({ render: () => h(Canvas, { slug: 'f', number: number.value }) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
  await settleTimers()

  return root
}

const save = (root: HTMLElement): HTMLButtonElement => [...root.querySelectorAll('button')].find((one) => one.textContent?.trim().startsWith('Save as version'))!
const reason = (root: HTMLElement): string | undefined => document.getElementById(save(root).getAttribute('aria-describedby') ?? '')?.textContent?.trim()
const boxOf = (root: HTMLElement): HTMLTextAreaElement => root.querySelector('textarea')!
const press = async (root: HTMLElement, name: string): Promise<void> => {
  ;[...root.querySelectorAll('button')].find((one) => one.textContent?.trim() === name)!.click()
  await settleTimers()
}
const choose = async (id: string): Promise<void> => {
  drawn.select(id)
  await settleTimers()
}

describe('Canvas: a text that cannot be sent', () => {
  // Fails without: the save going on once another node is chosen, so the version is stored without what the box shows.
  it('keeps the save off, naming the node, until the text is mended', async () => {
    const root = await opened()

    await choose('Classify')
    await type(boxOf(root), '{"a":')
    expect(reason(root)).toBe('A field holds what cannot be sent: mend it to save.')

    await choose('Reply')
    expect(save(root).getAttribute('aria-disabled')).toBe('true')
    expect(reason(root)).toBe('A field of "Classify" holds what cannot be sent: mend it to save.')

    await choose('Classify')
    expect(boxOf(root).value).toBe('{"a":')
    await type(boxOf(root), '{"a":2}')
    expect(save(root).getAttribute('aria-disabled')).toBeNull()

    await choose('Reply')
    expect(save(root).getAttribute('aria-disabled')).toBeNull()
  })

  // Fails without: the entry of a removed node kept, so a node that comes back under its id shows the text and holds the save.
  it('lets the save go once the node is removed, and keeps nothing of its text', async () => {
    const root = await opened()

    await choose('Classify')
    await type(boxOf(root), '{"a":')
    await press(root, 'Delete this node')
    expect(save(root).getAttribute('aria-disabled')).toBeNull()

    await press(root, 'Undo')
    await choose('Classify')
    expect(boxOf(root).value).not.toBe('{"a":')
  })

  // Fails without: a rename leaving the text under the old id, so the renamed node shows the stored setting.
  it('keeps the text of a node that is renamed', async () => {
    const root = await opened()

    await choose('Classify')
    await type(boxOf(root), '{"a":')
    const id = [...root.querySelectorAll('input')].find((one) => one.value === 'Classify')!
    await type(id, 'Sort')
    await press(root, 'Rename')
    expect(boxOf(root).value).toBe('{"a":')

    await choose('Reply')
    expect(reason(root)).toBe('A field of "Sort" holds what cannot be sent: mend it to save.')
  })

  // Fails without: another node's text following the rename as its setting does; an edit beside it would write the old id back, which another node may have by then.
  it('follows a rename of the node it reads, with its undo and redo', async () => {
    const root = await opened()
    const text = (id: string) => `{"a":"{{ nodes.${id}.text }}`

    await choose('Reply')
    await type(boxOf(root), text('Classify'))
    await choose('Classify')
    await rename(root, 'Classify', 'Sort')
    pageHidden()
    expect(draft()!.held.unsent).toEqual([['Reply extra', text('Sort')]])

    await choose('Reply')
    expect(boxOf(root).value).toBe(text('Sort'))
    await press(root, 'Undo')
    await choose('Reply')
    expect(boxOf(root).value).toBe(text('Classify'))
    await press(root, 'Redo')
    await choose('Reply')
    expect(boxOf(root).value).toBe(text('Sort'))
  })

  // Fails without: the texts of before a rename put back by its Undo; read again backwards, one that named the new id before it would name the old one.
  it('gives back by Undo and Redo of a rename the very texts of before and after it, and keeps what was typed between', async () => {
    const root = await opened()
    const text = (id: string) => `{"a":"{{ nodes.${id}.text }}`

    await choose('Reply')
    await type(boxOf(root), text('Sort'))
    await choose('Classify')
    await rename(root, 'Classify', 'Sort')
    await press(root, 'Undo')
    await choose('Reply')
    expect(boxOf(root).value).toBe(text('Sort'))
    await press(root, 'Redo')
    await choose('Reply')
    expect(boxOf(root).value).toBe(text('Sort'))

    await type(boxOf(root), `${text('Sort')} typed since`)
    await press(root, 'Undo')
    await choose('Reply')
    expect(boxOf(root).value).toBe(`${text('Classify')} typed since`)
    await press(root, 'Redo')
    await choose('Reply')
    expect(boxOf(root).value).toBe(`${text('Sort')} typed since`)
  })

  // Fails without: Undo and Redo of a rename choosing the renamed node; the form of another one, its settings rewritten while it is drawn, forgets its texts.
  it('keeps a text beside settings that a rename, its Undo and its Redo rewrite', async () => {
    const root = await opened()

    await choose('Reply')
    await type(boxOf(root), '{"a":"{{ nodes.Classify.text }}"}')
    await choose('Classify')
    await rename(root, 'Classify', 'Sort')
    await choose('Reply')
    await type(boxOf(root), '{"plain":')

    for (const way of ['Undo', 'Redo']) {
      await press(root, way)
      await choose('Reply')
      expect(boxOf(root).value).toBe('{"plain":')
      await press(root, way === 'Undo' ? 'Redo' : 'Undo')
      await choose('Reply')
      expect(boxOf(root).value).toBe('{"plain":')
    }
  })

  // Fails without: an Undo of a node's settings, made while another node is chosen, leaving the newer text over the undone value.
  it('drops the text of a node whose settings an Undo takes back', async () => {
    const root = await opened()

    await choose('Classify')
    await type(boxOf(root), '{"a":2}')
    await type(boxOf(root), '{"a":')
    await choose('Reply')
    await press(root, 'Undo')
    await choose('Classify')
    expect(boxOf(root).value).not.toBe('{"a":')

    await choose('Reply')
    expect(reason(root)).toBe('Nothing is edited.')
  })

  // Fails without: the check that a row still is as a new one starts, so another node's save waits for an empty case.
  it('is not kept off by a row added and left empty in another node', async () => {
    const root = await opened()

    await choose('Classify')
    await press(root, 'Add a case')
    await choose('Reply')
    expect(reason(root)).toBeUndefined()
  })

  // Fails without: the move made in the map the drawn rows hold, so they write their text back under the old id.
  it('keeps a mended case mended when the node is renamed and renamed back', async () => {
    const root = await opened()

    await choose('Classify')
    await faultyCase(root)
    await rename(root, 'Classify', 'Sort')
    expect(document.activeElement).toBe(idBox(root, 'Sort'))
    expect(valueBox(root).value).toBe('abc')
    await type(valueBox(root), '5')
    expect(save(root).getAttribute('aria-disabled')).toBeNull()

    await rename(root, 'Sort', 'Classify')
    expect(valueBox(root).value).toBe('5')
    expect(save(root).getAttribute('aria-disabled')).toBeNull()
  })

  // Fails without: the removal made in the map the drawn rows hold, so a node that comes back under its id shows the value.
  it('keeps nothing of a faulty value once its node is removed', async () => {
    const root = await opened()
    const compare = (): HTMLSelectElement => root.querySelector<HTMLSelectElement>('[id$="-compare"]')!

    await choose('Classify')
    await press(root, 'Add a case')
    await type(root.querySelector<HTMLInputElement>('[id$="-port"]')!, 'yes')
    await select(compare(), 'in')
    await press(root, 'Add a value')
    await select(root.querySelector<HTMLSelectElement>('[id$="-kind"]')!, 'number')
    await type(valueBox(root), 'abc')
    await press(root, 'Delete this node')
    expect(save(root).getAttribute('aria-disabled')).toBeNull()

    await press(root, 'Undo')
    await choose('Classify')
    expect(compare().value).toBe('equals')
  })
})

const valueBox = (root: HTMLElement): HTMLInputElement => root.querySelector<HTMLInputElement>('[id$="-value"]')!
const idBox = (root: HTMLElement, id: string): HTMLInputElement => [...root.querySelectorAll('input')].find((one) => one.value === id)!

/** A case added to the chosen node, its port "yes" and its value "abc" where a number is asked. */
async function faultyCase(root: HTMLElement): Promise<void> {
  await press(root, 'Add a case')
  await type(root.querySelector<HTMLInputElement>('[id$="-port"]')!, 'yes')
  await select(root.querySelector<HTMLSelectElement>('[id$="-kind"]')!, 'number')
  await type(valueBox(root), 'abc')
  await settleTimers()
}

async function rename(root: HTMLElement, from: string, to: string): Promise<void> {
  await type(idBox(root, from), to)
  await press(root, 'Rename')
}

/** Each line of kept edits: its sentences, then its buttons. */
const lines = (root: HTMLElement): string[] => [...root.querySelectorAll('section[aria-label="Unsaved edits"]')].map((line) => [line.querySelector('p'), ...line.querySelectorAll('button')].map(words).join(' '))
const draft = (id = 'f/1'): Entry<KeptVersion> | null => read('version', id) as Entry<KeptVersion> | null
const keptState = (root: HTMLElement): string[] => [...root.querySelectorAll('[role="status"]')].map((one) => words(one)).filter((said) => said.includes('kept') || said.includes('Kept') || said.includes('keep'))
const pageHidden = (): void => {
  window.dispatchEvent(new Event('pagehide'))
}

/** Leaves the page for another version or for another page, as the router asks the page's guards: in turn, until one says no. */
function moves(guards: (() => unknown)[]): boolean {
  return guards.every((guard) => guard() !== false)
}

const asked = (): boolean => {
  const event = new Event('beforeunload', { cancelable: true })
  window.dispatchEvent(event)

  return event.defaultPrevented
}

const setting = async (root: HTMLElement, text: string): Promise<void> => {
  await choose('Classify')
  await type(boxOf(root), text)
}

/** The page opened, edited and closed: what it leaves is the draft another opening finds. */
async function left(text = '{"a":2}'): Promise<void> {
  const root = await opened()
  await setting(root, text)
  unmount()
}

const NEWER = { ...VERSION, id: 2, number: 2 }

describe('Canvas: the ticks of a flow trigger', () => {
  const START = { ...portedNode('start', 'trigger.flow', ['out']), trigger: true, config: { flow: 'orders', on: ['done'], fields: ['order_id', 'category'], when: [{ field: 'order_id', equals: 5 }] } }
  const FLOW_NODE = FORMS.nodes.find((one) => one.type === 'trigger.flow')!
  const row = (path: string, type: string) => ({ path, type, list: false, ends: null, refused: null })
  const ticks = (root: HTMLElement): Record<string, boolean> =>
    Object.fromEntries(['order_id', 'total', 'category'].map((path) => [path, root.querySelector<HTMLInputElement>(`input[aria-label="${path}"]`)!.checked]))
  const tick = async (root: HTMLElement, path: string): Promise<void> => {
    root.querySelector<HTMLInputElement>(`input[aria-label="${path}"]`)!.click()
    await settleTimers()
  }
  const reads = (): number => get.mock.calls.filter(([path]) => path === 'flows/orders/returns').length

  beforeEach(() => {
    const answers = get.getMockImplementation()!
    version = { ...VERSION, graph: { nodes: [START, ...GRAPH.nodes], edges: [] }, positions: { ...VERSION.positions, start: { x: 0, y: 300 } } } as unknown as typeof VERSION
    get.mockImplementation(async (path: string) =>
      path === 'registry'
        ? { ...REGISTRY, nodes: [...REGISTRY.nodes, FLOW_NODE], flows: [{ slug: 'orders', name: 'Orders' }] }
        : path === 'flows/orders/returns'
          ? { version: 4, active: 4, endings: [], rows: [row('order_id', 'integer'), row('total', 'number'), row('category', 'string')] }
          : answers(path),
    )
  })

  // Fails without: the ticks and a condition's half typed value kept in the draft and drawn from it by the page opened again.
  it('come back whole with a value half typed after the page is opened again', async () => {
    const root = await opened()
    await choose('start')
    await tick(root, 'total')
    await tick(root, 'category')
    await type(valueBox(root), '12a')
    unmount()

    const again = await opened()
    await press(again, 'Continue')
    await choose('start')

    expect(ticks(again)).toEqual({ order_id: true, total: true, category: false })
    expect(valueBox(again).value).toBe('12a')
    expect(reason(again)).toBe('A field holds what cannot be sent: mend it to save.')
  })

  // Fails without: the ticks drawn from the settings alone, so an Undo takes one back and asks the server nothing.
  it('are taken back by Undo with no other read of what the flow returns', async () => {
    const root = await opened()
    await choose('start')
    await tick(root, 'total')
    expect([ticks(root).total, reads()]).toEqual([true, 1])

    await press(root, 'Undo')

    expect([ticks(root).total, reads()]).toEqual([false, 1])
  })

  // Fails without: the tick put back in the settings the form is drawn from again, and what the flow returns held by the page meanwhile.
  it('are given back by Redo with no other read of what the flow returns', async () => {
    const root = await opened()
    await choose('start')
    await tick(root, 'total')
    await press(root, 'Undo')

    await press(root, 'Redo')

    expect([ticks(root), reads()]).toEqual([{ order_id: true, total: true, category: true }, 1])
  })
})

describe('Canvas: edits kept in the browser', () => {
  // Fails without: the page opened over a draft offers nothing, or is edited before the person has answered.
  it('offers them and is drawn for reading until they are answered', async () => {
    await left()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const root = await opened()

    expect(lines(root)).toEqual([expect.stringMatching(/^There are unsaved edits to this version from today, \d\d:\d\d, kept in this browser\. Continue Discard$/)])
    expect(save(root)).toBeUndefined()
    expect(drawn.attrs).toMatchObject({ movable: false, connectable: false })

    await press(root, 'Discard')
    expect(lines(root)).toEqual([])
    expect(draft()).toBeNull()
    expect(reason(root)).toBe('Nothing is edited.')
    expect(drawn.attrs).toMatchObject({ movable: true, connectable: true })
  })

  // Fails without: a key that edits is refused with what is untrue of one who may edit the version.
  it('say why a key does nothing until they are answered', async () => {
    await left()
    const root = await opened()

    root.querySelector('section[aria-label="The graph"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }))
    await settleTimers()

    expect(root.textContent).toContain('Continue or discard first.')
  })

  // Fails without: Continue leaves out an edit or the note, or the page does not say that it holds edits and keeps them.
  it('stand on the page as they were left after Continue', async () => {
    const first = await opened()
    await setting(first, '{"a":2}')
    await press(first, 'Add a note')
    await type(first.querySelector<HTMLInputElement>('input[maxlength]')!, 'why')
    unmount()

    const root = await opened()
    await press(root, 'Continue')
    await choose('Classify')

    expect(lines(root)).toEqual([])
    expect(JSON.parse(boxOf(root).value)).toEqual({ a: 2 })
    expect(root.querySelector<HTMLInputElement>('input[maxlength]')?.value).toBe('why')
    expect(root.textContent).toContain('Edited, not saved.')
    expect(save(root).getAttribute('aria-disabled')).toBeNull()

    pageHidden()
    await nextTick()
    expect(keptState(root)).toEqual([expect.stringMatching(/^Kept in this browser at \d\d:\d\d\.$/)])
  })

  // Fails without: the places of the edited sentence and of the line of kept edits held after an Undo back to the version shown, held on a page never edited, or held on after Discard edits.
  it('hold the places of their two lines through Undo and Redo, unseen, until they are discarded', async () => {
    const root = await opened()
    const unseen = (): string[] => [...root.querySelectorAll('p.invisible[aria-hidden="true"]')].map(words)
    const kept = expect.stringMatching(/^Kept in this browser at \d\d:\d\d\.$/)
    await choose('Classify')
    expect(unseen()).toEqual([])

    await setting(root, '{"a":2}')
    pageHidden()
    await nextTick()
    expect(unseen()).toEqual([])

    await press(root, 'Undo')
    expect(unseen()).toEqual(['Edited, not saved. No version is active yet.', kept])
    expect(keptState(root)).toEqual([])

    await press(root, 'Redo')
    expect(unseen()).toEqual([kept])

    vi.spyOn(window, 'confirm').mockReturnValue(true)
    await press(root, 'Discard edits')
    expect(unseen()).toEqual([])
  })

  // Fails without: edits that a taken number makes equal to the stored version offered again at every opening, or a note or a text lost with them.
  it.each<[string, string, [string, string][], boolean]>([
    ['nothing else', '', [], false],
    ['a note', 'why', [], true],
    ['a text its box cannot send', '', [['Classify extra', '{"a":']], true],
    ['a text without a field', '', [['Classify gone', 'x']], true],
  ])('go on Continue where the number taken is the stored one and they hold %s, else stay', async (_, note, unsent, stays) => {
    storedWithModel({ temperature: 1.5 })
    await left('{"a":')
    write({ ...draft()!, held: { ...draft()!.held, note, unsent: [['Classify model-settings--field-1', '1.5'], ...unsent] } })
    const root = await opened()
    await press(root, 'Continue')
    unmount()

    expect(draft() !== null).toBe(stays)
    expect(lines(await opened())).toHaveLength(stays ? 1 : 0)
  })

  // Fails without: a text that cannot be sent is lost with the page, or Continue leaves it out of its box and lets the save go.
  it('hold the text a box cannot send, back in its box after Continue', async () => {
    await left('{"a":')
    const root = await opened()

    await press(root, 'Continue')
    await choose('Reply')
    expect(reason(root)).toBe('A field of "Classify" holds what cannot be sent: mend it to save.')

    await choose('Classify')
    expect(boxOf(root).value).toBe('{"a":')
  })

  /** The version read has a model in "Classify", with `config` beside it; the model takes a temperature up to 2 and a seed up to 9. */
  const storedWithModel = (config: Record<string, unknown>): void => {
    const answers = get.getMockImplementation()!
    const setting = { key: 'seed', label: 'Seed', kind: 'number', path: ['seed'], models: ['m'], max: 9 }
    const form = [{ key: 'model', label: 'Model', kind: 'choice', options: 'models' }, ...REGISTRY.nodes[0]!.form]
    const registry = { ...REGISTRY, models: ['m'], nodes: [{ ...REGISTRY.nodes[0], form }], model_details: [{ model: 'm', provider: null, temperature: 2, by_sdk: false, off: false }], model_settings: [setting] }
    get.mockImplementation((path: string) => (path === 'registry' ? Promise.resolve(registry) : answers(path)))
    version = { ...VERSION, graph: { ...GRAPH, nodes: [{ ...node('Classify'), config: { extra: { a: 1 }, model: 'm', ...config } }, node('Reply')] } } as never
  }

  // Fails without: a kept number that its field takes by now is an edit of its own as its node is opened, and empties the Redo list.
  it('put a number its field takes by now in the settings on Continue, so that opening its node leaves Redo as it is', async () => {
    storedWithModel({})
    await left()
    const unsent = [['Classify model-settings--field-1', '1.5'], ['Classify model-settings--setting-seed', '7'], ['Classify cases', '{"kept":']]
    write({ ...draft()!, held: { ...draft()!.held, unsent } })
    const root = await opened()
    await choose('Reply')
    await press(root, 'Continue')
    await type(boxOf(root), '{"a":4}')
    await press(root, 'Undo')

    await choose('Classify')
    expect([control(root, 'Temperature').value, control(root, 'Seed').value]).toEqual(['1.5', '7'])
    await press(root, 'Redo')
    pageHidden()

    expect(draft()!.held.graph.nodes.map((one) => one.config)).toEqual([{ extra: { a: 2 }, model: 'm', temperature: 1.5, options: { seed: 7 } }, { extra: { a: 4 } }])
    expect(draft()!.held.unsent).toEqual([['Classify cases', '{"kept":']])
  })

  // Fails without: Continue pressed while the node types are read puts nothing back, or puts it back into a page that cannot be edited.
  it('wait for the node types after Continue', async () => {
    await left()
    let arrive!: (registry: unknown) => void
    const answers = get.getMockImplementation()!
    get.mockImplementation((path: string) => (path === 'registry' ? new Promise((resolve) => (arrive = resolve)) : answers(path)))
    const root = await opened()

    await press(root, 'Continue')
    expect(lines(root)).toHaveLength(1)

    arrive(REGISTRY)
    await settleTimers()
    expect(lines(root)).toEqual([])
    expect(root.textContent).toContain('Edited, not saved.')
  })

  // Fails without: the text of a field the application no longer describes shown under the node's fields; opening the node lost it, or it held the save unseen.
  it('hold a text whose field is gone, under the fields of its node, until it is removed', async () => {
    await left('{"a":')
    const answers = get.getMockImplementation()!
    get.mockImplementation((path: string) => (path === 'registry' ? Promise.resolve({ ...REGISTRY, nodes: [{ ...REGISTRY.nodes[0], form: [{ key: 'cases', label: 'Cases', kind: 'cases' }] }] }) : answers(path)))

    const root = await opened()
    await choose('Classify')
    await press(root, 'Continue')
    expect(root.textContent).toContain('This node no longer has the field "extra". You had typed:')
    expect(reason(root)).toBe('A field of "Classify" holds what cannot be sent: mend it to save.')
    pageHidden()
    expect(draft()!.held.unsent).toEqual([['Classify extra', '{"a":']])

    await press(root, 'Add a case')
    await press(root, 'Undo')
    await choose('Classify')
    expect(root.textContent).toContain('Kept text without a field')

    button(root, 'Remove the text typed for "extra"').click()
    await settleTimers()
    expect(root.textContent).not.toContain('Kept text without a field')
    expect(document.activeElement?.textContent).toBe('The text typed for "extra" is removed.')
    expect(reason(root)).not.toContain('Classify')
    pageHidden()
    expect(draft()?.held.unsent ?? []).toEqual([])
  })

  // Fails without: an Undo or a Redo leaving a text that is listed because its box does not take it, in the form drawn and after another node is chosen.
  it.each([['its own', 'Classify'], ['another', 'Reply']])('keep a text its field does not show, through Undo and Redo of the node with %s settings open', async (_, open) => {
    await left('{"a":')
    write({ ...draft()!, held: { ...draft()!.held, unsent: [['Classify cases', '{"kept":']] } })
    const root = await opened()

    await press(root, 'Continue')
    await choose('Classify')
    await type(boxOf(root), '{"a":3}')
    await choose(open)

    for (const way of ['Undo', 'Redo']) {
      await press(root, way)
      await choose('Classify')
      expect(button(root, 'Remove the text typed for "Cases"').isConnected).toBe(true)
      await choose(open)
    }

    pageHidden()
    expect(draft()!.held.unsent).toEqual([['Classify cases', '{"kept":']])
  })

  const number = (key: string, label: string) => ({ key, label, kind: 'number' })

  /** The names of the listed texts, by their "Remove" buttons. */
  const removals = (root: HTMLElement): string[] => [...root.querySelectorAll('[data-kept-texts] button')].map((one) => /"(.+)"/.exec(one.getAttribute('aria-label') ?? one.textContent!)![1]!)

  /** The flow with a guard node "Check" of the guard `one`: `own` is its field beside the guard's choice, `guards` the fields of each guard. */
  function withGuards(own: object, guards: Record<'one' | 'two', object[]>, config: object = {}): void {
    const form = [{ key: 'use', label: 'Guard', kind: 'choice', options: 'guards' }, own]
    const details = Object.entries(guards).map(([name, fields]) => ({ name, requires: [], validates: false, fields }))
    const answers = get.getMockImplementation()!
    get.mockImplementation((path: string) => (path === 'registry' ? Promise.resolve({ ...REGISTRY, nodes: [...REGISTRY.nodes, { type: 'guard', label: 'Guard', trigger: false, form }], guards: Object.keys(guards), guard_details: details }) : answers(path)))
    version = { ...VERSION, graph: { ...GRAPH, nodes: [...GRAPH.nodes, { ...portedNode('Check', 'guard', ['out']), config: { use: 'one', ...config } } as never] } }
  }

  // Fails without: the texts of the guard before ended as another is chosen, before the boxes of the new one read what is kept under their keys; or one of the node's own field ended with them.
  it("go with a node's guard as another is chosen, those listed as those of its boxes, and stay gone after Undo", async () => {
    withGuards({ key: 'size', label: 'Size', kind: 'duration' }, { one: [number('most', 'Most')], two: [number('most', 'Most'), number('within', 'Within')] }, { most: 3 })
    const first = await opened()
    await choose('Check')
    await typeNoNumber(control(first, 'Most'))
    unmount()
    write({ ...draft()!, held: { ...draft()!.held, unsent: [...(draft()!.held.unsent as string[][]), ['Check within', '900'], ['Check size', '900']] } })
    const root = await opened()
    await press(root, 'Continue')
    await choose('Check')
    expect(control(root, 'Most').getAttribute('aria-invalid')).toBe('true')
    expect(button(root, 'Remove the text typed for "within"').isConnected).toBe(true)

    await select(control(root, 'Guard'), 'two')
    await settleTimers()
    expect([control(root, 'Most').value, control(root, 'Within').value]).toEqual(['3', ''])

    for (const way of ['Undo', 'Redo']) {
      await press(root, way)
      await choose('Check')
      expect(control(root, 'Most').value).toBe('3')
    }

    pageHidden()
    expect(draft()!.held.unsent).toEqual([['Check size', '900']])
    expect(JSON.stringify(draft()!.held)).not.toContain('within')
  })

  // Fails without: a guard's option told from the node's own field whose key it begins with, so its listed text enters a field of the guard chosen, or stays; or the own field's text kept.
  it("go with a node's guard where the keys of its options begin with the key of a field of the node", async () => {
    const group = (key: string, label: string, fields: object[]) => ({ key, label, kind: 'group', fields })
    const least = number('least', 'Least')
    withGuards(group('text', 'Text', [least]), { one: [group('text-limit', 'Limit', [least])], two: [group('text-limit', 'Limit', [least, number('most', 'Most')])] })
    await left()
    const own = ['Check text--field-gone', '900']
    write({ ...draft()!, held: { ...draft()!.held, unsent: [own, ['Check text-limit--field-most', '900'], ['Check text-other', '900']] } })
    const root = await opened()
    await press(root, 'Continue')
    await choose('Check')
    expect(removals(root)).toEqual(['Text › gone', 'Limit › most', 'text-other'])

    await select(control(root, 'Guard'), 'two')
    await settleTimers()
    expect(control(root, 'Most').value).toBe('')
    expect(removals(root)).toEqual(['Text › gone'])

    pageHidden()
    expect(draft()!.held.unsent).toEqual([own])
  })

  // Fails without: the text of an option whose key goes on from the key of a field of the node's own with a number, taken for a row's of that field: it stays as another guard is chosen.
  it("go with a node's guard where an option is named as a row of a field of the node's own", async () => {
    withGuards({ key: 'text', label: 'Text', kind: 'long_text' }, { one: [], two: [] })
    await left()
    write({ ...draft()!, held: { ...draft()!.held, unsent: [['Check text-2-most', '900']] } })
    const root = await opened()
    await press(root, 'Continue')
    await choose('Check')
    expect(removals(root)).toEqual(['text-2-most'])

    await select(control(root, 'Guard'), 'two')
    await settleTimers()
    expect(removals(root)).toEqual([])
  })

  // Fails without: Continue does nothing, and says nothing, where the node types could not be read.
  it('stay offered, with the reason said, where the node types cannot be read', async () => {
    await left()
    const answers = get.getMockImplementation()!
    get.mockImplementation(async (path: string) => {
      if (path === 'registry') {
        throw new ApiError(500, null)
      }

      return answers(path)
    })
    const root = await opened()

    await press(root, 'Continue')
    expect(lines(root)).toHaveLength(1)
    expect(root.textContent).toContain('The node types could not be read, so nothing can be edited here.')
  })

  // Fails without: edits of another version are found only by opening it, or keep this one from being edited.
  it('of another version are named, and hold nothing back', async () => {
    await left()
    write({ ...draft()!, id: 'f/2' })
    remove('version', 'f/1')
    versions = [NEWER, VERSION]
    const root = await opened()

    expect(lines(root)).toEqual([expect.stringMatching(/^Version 2 has unsaved edits from today, \d\d:\d\d\. Open version 2 Discard$/)])
    expect(save(root)).toBeDefined()

    await press(root, 'Open version 2')
    expect(router.push).toHaveBeenCalledWith(canvasPlace('f', 2))
  })

  // Fails without: the person is not told that a version came after their edits, and what a save of them makes.
  it('say that a newer version has been saved since', async () => {
    await left()
    versions = [NEWER, VERSION]

    expect(lines(await opened())[0]).toContain('Version 2 has been saved since. Saving these edits makes version 3.')
  })

  // Fails without: one who may no longer edit the version is offered to go on with the edits.
  it('are shown and discarded alone where the version may no longer be edited', async () => {
    await left()
    version = { ...VERSION, can: { ...VERSION.can, edit: false } }

    expect(lines(await opened())[0]).toMatch(/You may no longer change it\. Show them Discard$/)
  })

  // Fails without: the edits of a flow, or of a version, that is gone are behind "not found" and cannot be read or given up.
  it.each([
    ['the flow', () => get.mockRejectedValue(new ApiError(404))],
    ['the version', () => (versions = [NEWER])],
    ['the version, its number now another\'s', () => (versions = [{ ...VERSION, id: 7 }])],
  ])('say that %s is no longer there, are shown, and are discarded', async (_what, gone) => {
    await left()
    gone()
    const root = await opened()

    expect(lines(root)).toEqual([expect.stringMatching(/^Unsaved edits from today, \d\d:\d\d to a version no longer there\. Show them Discard$/)])
    expect(root.textContent).not.toContain('There is no such thing here.')
    await press(root, 'Show them')
    expect(root.textContent).toContain('"extra"')

    vi.spyOn(window, 'confirm').mockReturnValue(true)
    await press(root, 'Discard')

    expect(draft()).toBeNull()
    expect(lines(root)).toEqual([])
  })

  // Fails without: the edits of a version the person may no longer read are behind the refusal and cannot be read or given up.
  it.each([
    ["the flow's versions are", () => get.mockRejectedValue(new ApiError(403))],
    ['the version is', () => {
      const answered = get.getMockImplementation()!
      get.mockImplementation(async (path: string) => {
        if (path === 'versions/1') {
          throw new ApiError(403)
        }

        return answered(path)
      })
    }],
  ])('say they may no longer be changed where %s refused, and draw no canvas', async (_what, refused) => {
    await left()
    refused()
    const root = await opened()

    expect(lines(root)).toEqual([expect.stringMatching(/You may no longer change it\. Show them Discard$/)])
    expect(root.textContent).not.toContain('You may not view this.')
    expect(root.querySelector('#graph-panel, [aria-label="Nodes"]')).toBeNull()
    await press(root, 'Show them')
    expect(root.textContent).toContain('"extra"')
  })

  // Fails without: a read that failed said to be a refusal or a thing gone, or the draft lost with it.
  it.each([500, 0])('are not spoken of where the read fails (%i), and stay', async (status) => {
    await left()
    get.mockRejectedValue(status === 0 ? new TypeError('offline') : new ApiError(status))
    const root = await opened()
    await new Promise((resolve) => setTimeout(resolve, 1100))
    await settleTimers()

    expect(lines(root)).toEqual([])
    expect(root.textContent).toContain('could not read this')
    expect(draft()).not.toBeNull()
  })

  // Fails without: a draft of another shape takes the place of "not found", which then nothing says.
  it('leave "not found" beside the line where they are of another shape', async () => {
    await left()
    write({ ...draft()!, shape: 0 })
    versions = [NEWER]

    const root = await opened()

    expect(lines(root)[0]).toContain('cannot be continued here. Show them Discard')
    expect(root.textContent).toContain('There is no such thing here.')
  })

  // Fails without: edits given up on the page are offered again at its next opening.
  it('go with "Discard edits"', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const root = await opened()
    await setting(root, '{"a":2}')
    pageHidden()
    expect(draft()).not.toBeNull()

    await press(root, 'Discard edits')
    expect(draft()).toBeNull()
    expect(lines(root)).toEqual([])
  })

  // Fails without: "Discard edits", or the "Discard" of another version's line, takes the edits another tab wrote while it asked.
  it.each([
    ['1', 'Discard edits'],
    ['2', 'Discard'],
  ])('of version 1 stay where another tab wrote them again while version %s asked by "%s"', async (number, button) => {
    versions = [NEWER, VERSION]
    await left()
    const { root } = mount({ render: () => h(Canvas, { slug: 'f', number }) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
    await settleTimers()

    if (number === '1') {
      await press(root, 'Continue')
    }

    const { written } = draft()!
    writtenWhileAsked('version', 'f/1')
    await press(root, button)

    expect(draft()!.written > written).toBe(true)
    expect(lines(root)).toHaveLength(1)
  })

  // Fails without: opening another version removes the edits of this one, asks about edits that are kept, or leaves them with an address the router does not give.
  it('stay when another version is opened, which asks nothing', async () => {
    const confirm = vi.spyOn(window, 'confirm')
    const root = await opened()
    await setting(root, '{"a":2}')

    expect(moves(router.update)).toBe(true)
    await settleTimers()

    expect(confirm).not.toHaveBeenCalled()
    expect(draft()?.held.graph.nodes[0]!.config).toEqual({ extra: { a: 2 } })
    expect(draft()?.to).toBe(`address of ${JSON.stringify(canvasPlace('f', 1))}`)
    expect(save(root)).toBeUndefined()
  })

  // Fails without: the version read again offers nothing, or Discard leaves the text given up in its box.
  it('are offered over the version read again', async () => {
    version = { ...VERSION, state: 'passed', can: { ...VERSION.can, activate: true } }
    versions = [version]
    const root = await opened()
    await setting(root, '{"a":')
    await press(root, 'Activate')

    expect(lines(root)).toHaveLength(1)
    expect(draft()?.held.unsent).toHaveLength(1)

    vi.spyOn(window, 'confirm').mockReturnValue(true)
    await press(root, 'Discard')
    await choose('Classify')
    expect(JSON.parse(boxOf(root).value)).toEqual(VERSION.graph.nodes[0]!.config.extra)
  })
})

describe('Canvas: a save and the edits kept', () => {
  const edited = async (): Promise<HTMLElement> => {
    const root = await opened()
    await setting(root, '{"a":2}')
    pageHidden()

    return root
  }

  const answersSave = (answer: () => Promise<unknown>): void => {
    const checked = post.getMockImplementation()!
    post.mockImplementation((path: string, body: unknown) => (path === 'flows/f/versions' ? answer() : checked(path, body)))
  }

  const saidOfSave = (root: HTMLElement): string[] => [...root.querySelectorAll('[role="status"]')].map(words)

  // Fails without: the sentence of a lost answer kept through an edit, when nobody knows yet whether the version is there; or a refusal's kept too.
  it.each([
    ['keeps what it says of no answer', new ApiError(0), "No answer came: the version may have been saved. Look at the flow's versions before saving it again.", true],
    ['takes back what it says of a refusal', new ApiError(422, 'A number in the graph is not finite.', { message: 'A number in the graph is not finite.' }), 'A number in the graph is not finite.', false],
  ])('%s once the graph is edited again', async (_, failure, sentence, kept) => {
    const root = await edited()
    answersSave(() => Promise.reject(failure))
    await press(root, 'Save as version 2')
    expect(saidOfSave(root)).toContain(sentence)

    await setting(root, '{"a":3}')
    expect(saidOfSave(root).includes(sentence)).toBe(kept)
  })

  // Fails without: edits that are now a version are offered again.
  it('removes them where the page then holds none', async () => {
    const root = await edited()
    answersSave(async () => {
      versions = [NEWER, VERSION]

      return { created: true, version: NEWER }
    })
    await press(root, 'Save as version 2')

    expect(router.push).toHaveBeenCalledWith(canvasPlace('f', 2))
    expect(draft()).toBeNull()
  })

  // Fails without: the edits another tab wrote last go with a save of this one's, unseen by anybody.
  it('leaves those another tab wrote last', async () => {
    const root = await edited()
    writtenElsewhere('version', 'f/1', { ...draft()!.held, note: 'From another tab.' })
    answersSave(async () => {
      versions = [NEWER, VERSION]

      return { created: true, version: NEWER }
    })
    await press(root, 'Save as version 2')

    expect(router.push).toHaveBeenCalledWith(canvasPlace('f', 2))
    expect(draft()?.held.note).toBe('From another tab.')
  })

  // Fails without: edits that are now a version are left behind as unsaved where a note was typed while the save was on its way.
  it('removes them with a note typed since', async () => {
    const root = await edited()
    await press(root, 'Add a note')
    const answer = await pressedSave(root)
    await type(root.querySelector<HTMLInputElement>('input[maxlength]')!, 'Softer.')
    versions = [{ ...VERSION, id: 3, number: 3 }, VERSION]
    await answer()

    expect(router.push).toHaveBeenCalledWith(canvasPlace('f', 3))
    expect(draft()).toBeNull()
  })

  // Fails without: a note typed after the press goes with the edits that were saved, though no version holds it.
  it.each([true, false])('gives a note typed since to the next save, the new version in the list: %s', async (known) => {
    const number = ref('1')
    router.push.mockImplementation(async () => {
      router.update.forEach((guard) => guard())
      number.value = '3'
    })
    const answers = get.getMockImplementation()!
    get.mockImplementation(async (path: string) => (path === 'versions/3' ? { version: { ...VERSION, id: 3, number: 3 } } : answers(path)))
    const root = await opened(number)
    await setting(root, '{"a":2}')
    await press(root, 'Add a note')
    const note = (): HTMLInputElement | null => root.querySelector('input[maxlength]')
    await type(note()!, 'Softer.')
    const answer = await pressedSave(root)
    await type(note()!, 'Softer, and shorter.')
    versions = known ? [{ ...VERSION, id: 3, number: 3 }, VERSION] : [VERSION]
    await answer()
    expect(root.textContent).toContain(known ? 'Version 3' : 'Version 1')
    expect(note()).toBeNull()

    await choose('Classify')
    await type(boxOf(root), '{"a":5}')
    expect(note()?.value).toBe('Softer, and shorter.')
  })

  // Fails without: a save that made no version removes them, as one that made a version does.
  it.each(['', 'Softer.'])('leaves them where no version was made, with the note "%s"', async (note) => {
    const root = await edited()

    if (note !== '') {
      await press(root, 'Add a note')
      await type(root.querySelector<HTMLInputElement>('input[maxlength]')!, note)
    }

    answersSave(async () => ({ created: false, version: { ...NEWER } }))
    await press(root, 'Save as version 2')

    expect(draft()).not.toBeNull()
  })

  /** Presses the save, and gives the function that answers it with version 3. */
  const pressedSave = async (root: HTMLElement): Promise<(created?: boolean) => Promise<void>> => {
    let arrive!: (answer: unknown) => void
    answersSave(() => new Promise((resolve) => (arrive = resolve)))
    save(root).click()
    await settleTimers()

    return async (created = true) => {
      arrive({ created, version: { ...VERSION, id: 3, number: 3 } })
      await settleTimers()
    }
  }

  // Fails without: edits saved after the page was left go on being called unsaved, or go though no version was made.
  it.each([
    [true, false],
    [false, true],
  ])('with the page left while saving, and a version made: %s, keeps them: %s', async (created, stays) => {
    const answer = await pressedSave(await edited())
    unmount()
    expect(draft()).not.toBeNull()

    await answer(created)

    expect(draft() !== null).toBe(stays)
  })

  // Fails without: an edit made after the press, on a page left before the answer, goes with what was sent.
  it('leaves an edit made after the press, though the page was left while saving', async () => {
    const root = await edited()
    const answer = await pressedSave(root)
    await type(boxOf(root), '{"a":3}')
    unmount()

    await answer()

    expect(draft()?.held.graph.nodes[0]!.config).toEqual({ extra: { a: 3 } })
  })

  // Fails without: the save of the version left goes unheard, or takes the draft of the version open now.
  it('removes them though the page went to another version while saving, whose own draft stays', async () => {
    versions = [NEWER, VERSION]
    await left()
    write({ ...draft()!, id: 'f/2' })
    const number = ref('1')
    const { root } = mount({ render: () => h(Canvas, { slug: 'f', number: number.value }) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
    await settleTimers()
    await press(root, 'Continue')
    const answer = await pressedSave(root)

    moves(router.update)
    number.value = '2'
    await settleTimers()
    expect(draft()).not.toBeNull()
    await answer()

    expect(draft()).toBeNull()
    expect(draft('f/2')).not.toBeNull()
    expect(lines(root)[0]).toContain('There are unsaved edits to this version')
  })

  // Fails without: a save the server refuses takes the edits it did not store with it.
  it.each([
    [403, null, 'You may not save a version.'],
    [409, null, 'Another version was saved at the same moment: save again.'],
    [422, { problems: ['The graph has a loop.'], nodes: {} }, 'The graph has problems: they are listed under the graph.'],
  ])('leaves them where the server answers %i', async (status, body, said) => {
    const root = await edited()
    answersSave(() => Promise.reject(new ApiError(status, null, body)))
    await press(root, 'Save as version 2')

    expect(root.textContent).toContain(said)
    expect(draft()).not.toBeNull()
  })

  // Fails without: what was changed or typed while the save was on its way is lost, since the version does not hold it.
  it.each(['{"a":3}', '{"a":'])('leaves them where %s was typed since', async (text) => {
    const root = await edited()
    let arrive!: (answer: unknown) => void
    answersSave(() => new Promise((resolve) => (arrive = resolve)))
    await press(root, 'Save as version 2')
    await type(boxOf(root), text)
    arrive({ created: true, version: { ...NEWER } })
    await settleTimers()

    expect(router.push).not.toHaveBeenCalled()
    expect(draft()).not.toBeNull()
  })
})

describe('Canvas: leaving', () => {
  // Fails without: a page whose edits are kept still asks whether to leave them.
  it('asks nothing where the edits are kept, and keeps them', async () => {
    const confirm = vi.spyOn(window, 'confirm')
    const root = await opened()
    await setting(root, '{"a":2}')

    expect(moves(router.leave)).toBe(true)
    expect(confirm).not.toHaveBeenCalled()
    expect(asked()).toBe(false)
    expect(draft()).not.toBeNull()
  })

  // Fails without: edits the browser refuses to keep are lost with no question, or the page does not say so.
  it('asks where the storage refuses them, and says so', async () => {
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('full')
    })
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const root = await opened()
    await setting(root, '{"a":2}')

    expect(asked()).toBe(true)
    await nextTick()
    expect(moves(router.update)).toBe(false)
    expect(confirm).toHaveBeenCalledWith('Leave without saving? Your edits to version 1 are not stored.')
    expect(root.textContent).toContain('Edited, not saved.')
    expect(keptState(root)).toEqual([expect.stringContaining('This browser could not keep these edits')])
  })

  // Fails without: a host that keeps no edits loses them with no question.
  it('asks where the page keeps none', async () => {
    configuredAt()
    const root = await opened()
    expect(asked()).toBe(false)

    await setting(root, '{"a":2}')
    expect(asked()).toBe(true)
  })
})

describe('Canvas: a node that calls a flow', () => {
  const called = (number: number, hash: string) => ({ node: 'note', flow: { slug: 'customer-note', name: 'Customer note' }, version: { number, hash }, active: { number, hash }, behind: false })
  const note = portedNode('note', 'subflow', ['out', 'failed', 'refused'], { flow: 'customer-note' })
  const nodes = [note, node('Reply')]

  // Fails without: the version's own word on whether it calls a model; none of its nodes says so of a flow it calls.
  it('says on arriving at a saved version that it needs an evaluation where a flow it calls calls a model', async () => {
    version = { ...VERSION, graph: { nodes, edges: [] }, calls_model: true } as typeof VERSION
    announce('f', 1)

    expect(words(await opened())).toContain('Saved as version 1. It is a draft: it answers nobody until it is evaluated and activated.')
  })

  // Fails without: the version's own calls not laid on its nodes, the check's answer not laid over them, or the form not told which of the two it holds.
  it('draws the stored call until the check has answered, then what a save would take', async () => {
    version = { ...VERSION, graph: { nodes, edges: [] }, calls: [called(4, '9c1e77a0')] } as typeof VERSION
    post.mockResolvedValue({ graph: { nodes: nodes.map((one) => ({ ...one, problems: [] })), edges: [] }, problems: [], valid: true, cases_name: {}, cases_judge: null, calls: [called(5, '41d0b6e2')] })
    const read = get.getMockImplementation()!
    get.mockImplementation(async (path: string) => (path === 'registry' ? { ...REGISTRY, nodes: [...REGISTRY.nodes, { type: 'subflow', label: 'Sub-flow', trigger: false, form: [{ key: 'flow', label: 'Flow', kind: 'choice', options: 'flows' }] }] } : read(path)))

    const root = await opened()
    await choose('note')

    expect(words(root)).toContain('Version 4 9c1e77a0, the version of Customer note that was active when this version was made.')

    await choose('Reply')
    await type(boxOf(root), '{"a":2}')
    await new Promise((resolve) => setTimeout(resolve, 450))
    await settleTimers()
    await choose('note')

    expect(words(root)).toContain('Saved now, this version will call version 5 41d0b6e2 of Customer note, the one active there.')
    expect((drawn.attrs.graph as { nodes: { call?: unknown }[] }).nodes[0]!.call).toEqual(called(5, '41d0b6e2'))
  })

  const restock = { node: 'note', flow: { slug: 'restock', name: 'Restock' }, version: { number: 2, hash: 'aaaaaaaa' }, active: { number: 2, hash: 'aaaaaaaa' }, behind: false }
  type Sent = { graph: { nodes: GraphNode[] } }
  const checkedNow = async (): Promise<void> => {
    await new Promise((resolve) => setTimeout(resolve, 450))
    await settleTimers()
  }
  const card = (): { id: string; call?: unknown } => (drawn.attrs.graph as { nodes: { id: string; call?: unknown }[] }).nodes[0]!

  /** The canvas of a version whose node calls version 4, edited once elsewhere and checked, with that node chosen; a version that `takes` fields has them in the form. */
  async function checked(takes?: InputTakes): Promise<HTMLElement> {
    version = { ...VERSION, graph: { nodes, edges: [] }, calls: [called(4, '9c1e77a0')] } as typeof VERSION
    post.mockImplementation(async (_: string, body: Sent) => ({
      graph: { nodes: body.graph.nodes.map((one) => ({ ...(one.type === 'subflow' ? note : node(one.id)), ...one, problems: [] })), edges: [] },
      problems: [],
      valid: true,
      cases_name: {},
      cases_judge: null,
      calls: body.graph.nodes.filter((one) => one.type === 'subflow').map((one) => ({ ...(one.config.flow === 'restock' ? restock : called(5, '41d0b6e2')), node: one.id, takes })),
    }))
    const read = get.getMockImplementation()!
    const flows = [{ slug: 'customer-note', name: 'Customer note' }, { slug: 'restock', name: 'Restock' }]
    const form = [{ key: 'flow', label: 'Flow', kind: 'choice', options: 'flows' }, ...(takes === undefined ? [] : [{ key: 'input', label: 'Input', kind: 'given' }])]
    get.mockImplementation(async (path: string) => (path === 'registry' ? { ...REGISTRY, flows, nodes: [...REGISTRY.nodes, { type: 'subflow', label: 'Sub-flow', trigger: false, form }] } : read(path)))

    const root = await opened()
    await choose('Reply')
    await type(boxOf(root), '{"a":2}')
    await checkedNow()
    await choose('note')

    return root
  }

  // Fails without: the check's call found by the node's id alone, so a rename brings the stored version back until the next answer.
  it('keeps what a save would take while a renamed node is checked again', async () => {
    const root = await checked()
    await rename(root, 'note', 'memo')

    expect(card().id).toBe('memo')
    expect(card().call).toMatchObject({ version: { number: 5 } })
    expect(words(root)).toContain('Saved now, this version will call version 5 41d0b6e2 of Customer note')
  })

  const ORDER: InputTakes = { version: 5, trigger: 'trigger.manual', source: null, on: [], named: [], fields: [{ name: 'order', type: 'integer' }] }
  const orderBox = (root: HTMLElement) => control<HTMLInputElement>(root, 'order Whole number')

  // Fails without: the text of a field the called run is given told to the page, so the save goes with what was stored before it.
  it('holds the save for a number the called run cannot be given, through a rename, until an undo of its field', async () => {
    const root = await checked(ORDER)
    await type(orderBox(root), '7')
    await type(orderBox(root), '7x')
    expect(reason(root)).toBe('A field holds what cannot be sent: mend it to save.')

    await rename(root, 'note', 'memo')
    await choose('Reply')
    expect(reason(root)).toBe('A field of "memo" holds what cannot be sent: mend it to save.')
    await checkedNow()
    await choose('memo')
    expect(orderBox(root).value).toBe('7x')

    await press(root, 'Undo')
    await press(root, 'Undo')
    await checkedNow()
    await choose('note')
    expect(orderBox(root).value).toBe('')
    expect(reason(root)).toBeUndefined()
  })

  // Fails without: the text let go of with its node, or written to the draft and given back to its box after Continue.
  it('gives the text back to its box after Continue, and lets it go with the node', async () => {
    const first = await checked(ORDER)
    await type(orderBox(first), '7x')
    pageHidden()
    unmount()
    expect(draft()!.held.unsent).toEqual([['note input--field-order', '7x']])

    const root = await opened()
    await press(root, 'Continue')
    await checkedNow()
    expect(reason(root)).toBe('A field of "note" holds what cannot be sent: mend it to save.')
    await choose('note')
    expect(orderBox(root).value).toBe('7x')
    expect(root.textContent).not.toContain('Kept text without a field')

    await press(root, 'Delete this node')
    expect(reason(root)).toBeUndefined()
  })

  // Fails without: the other flow's answer laid over the stored call, which is then dropped as another flow's until the next answer.
  it('says the stored call at once when an undo brings the first flow back', async () => {
    const root = await checked()
    await select(control<HTMLSelectElement>(root, 'Flow'), 'restock')
    await checkedNow()
    await press(root, 'Undo')
    await choose('note')

    expect(card().call).toMatchObject({ version: { number: 4 } })
    expect(words(root)).toContain('Version 4 9c1e77a0, the version of Customer note that was active when this version was made.')
  })
})

describe('Canvas: a layout save that got no answer', () => {
  // Fails without: `troubled` on the layout's line, which would say in the muted tone that nobody knows whether it is stored.
  it('is said on the canvas in the failing tone', async () => {
    // The page saves a layout by itself where a node has no place yet.
    version = { ...VERSION, positions: { ...VERSION.positions, Reply: undefined } } as unknown as typeof VERSION
    put.mockRejectedValue(new ApiError(0))
    const root = await opened()
    const said = root.querySelector('[aria-label="Layout"]')!

    expect(words(said)).toBe('No answer came: the layout may have been saved. Reload the page before saving it again.')
    expect(said.classList).toContain('text-fail-ink')
  })
})

describe('Canvas: what a layout save holds while a card is shown pushed', () => {
  /** `Reply` stored so near under `Classify` that the drawing shows it moved down. */
  const NEAR = { Classify: { x: 0, y: 0 }, Reply: { x: 0, y: 120 } }

  // Fails without: a drop that stores the place of every card as drawn.
  it('stores the dragged card moved and the other where it was', async () => {
    version = { ...VERSION, positions: NEAR } as unknown as typeof VERSION
    await opened()

    ;(drawn.attrs.onMoved as (places: unknown) => void)({ Classify: { x: 40, y: 8 } })
    await settleTimers()

    expect(put).toHaveBeenLastCalledWith('versions/1/layout', { positions: { Classify: { x: 40, y: 8 }, Reply: { x: 0, y: 120 } } })
  })

  // Fails without: "Tidy up" storing its own result whole.
  it("stores what Tidy up lays out", async () => {
    version = { ...VERSION, positions: NEAR } as unknown as typeof VERSION
    drawn.toolbar = true
    const root = await opened()

    button(root, 'Tidy up').click()
    await settleTimers()

    expect(put).toHaveBeenLastCalledWith('versions/1/layout', { positions: tidy(GRAPH.nodes, GRAPH.edges) })
  })

  // Fails without: the places filled in at the opening stored with a shown place beside them.
  it('stores the place it filled in, and the others as stored', async () => {
    version = { ...VERSION, graph: { nodes: [...GRAPH.nodes, node('Third')], edges: [] }, positions: NEAR } as unknown as typeof VERSION
    await opened()

    expect(put).toHaveBeenLastCalledWith('versions/1/layout', { positions: { ...NEAR, Third: expect.any(Object) } })
  })
})

describe('Canvas: the groups of a panel', () => {
  // Fails without: the groups of the node's type handed to its form, and one set of the open ones held by the page.
  it('opens the next node of a type as the person left the last one', async () => {
    const answers = get.getMockImplementation()!
    get.mockImplementation((path: string) => (path === 'registry' ? Promise.resolve(FORMS) : answers(path)))
    const root = await opened()
    const isOpen = (): string | null => head(root, 'Model').getAttribute('aria-expanded')

    await choose('Classify')
    expect(isOpen()).toBe('false')
    head(root, 'Model').click()

    await choose('Reply')
    expect(isOpen()).toBe('true')
  })

  const CONNECTIONS = 'Name and connections'
  const stateOf = (root: HTMLElement, title: string): string | null => head(root, title).getAttribute('aria-expanded')
  const pressF2 = async (root: HTMLElement): Promise<void> => {
    const graph = root.querySelector('section[aria-label="The graph"]')!
    graph.dispatchEvent(new KeyboardEvent('keydown', { key: 'F2', bubbles: true }))
    await settleTimers()
  }

  // Fails without: F2 opening the group of the id with the id selected, and the group forgotten at another node.
  it('shows the id for a rename, and closes its group on the next node', async () => {
    const root = await opened()
    await choose('Classify')
    expect(stateOf(root, CONNECTIONS)).toBe('false')

    await pressF2(root)
    const box = document.activeElement as HTMLInputElement
    expect(stateOf(root, CONNECTIONS)).toBe('true')
    expect([box.value, box.selectionStart, box.selectionEnd]).toEqual(['Classify', 0, 'Classify'.length])

    await choose('Reply')
    expect(stateOf(root, CONNECTIONS)).toBe('false')
  })

  // Fails without: the rename showing the group again for the node under its new id, with the focus on that id.
  it('keeps the group open and the focus on the id after a rename', async () => {
    const root = await opened()
    await choose('Classify')
    await pressF2(root)

    await type(document.activeElement as HTMLInputElement, 'Sort')
    await press(root, 'Rename')
    await settleTimers()

    expect(stateOf(root, CONNECTIONS)).toBe('true')
    expect(document.activeElement).toBe(control(root, 'Id'))
    expect(control(root, 'Id').value).toBe('Sort')
  })

  // Fails without: the panel given the problems of its node, and opening the group of the ports for each that has one.
  it('opens the group of the ports on each node with a problem of a port', async () => {
    const problems = ['the port error is on and leads nowhere']
    const graph = { nodes: GRAPH.nodes.map((one) => ({ ...one, problems })), edges: [] }
    post.mockResolvedValue({ graph, problems: [], valid: false, cases_name: {}, cases_judge: null, calls: [] })
    const root = await opened()
    await choose('Classify')
    await type(boxOf(root), '{"a":2}')
    await new Promise((resolve) => setTimeout(resolve, 450))
    await settleTimers()

    for (const id of ['Classify', 'Reply']) {
      await choose(id)
      expect([id, stateOf(root, CONNECTIONS)]).toEqual([id, 'true'])
      expect(words(head(root, CONNECTIONS))).toMatch(/1 problem$/)
    }
  })

  // Fails without: the page telling its groups that a check got no answer, those of the form and that of the ports.
  it('leaves a group closed over its problem through a check that got no answer', async () => {
    const answers = get.getMockImplementation()!
    get.mockImplementation((path: string) => (path === 'registry' ? Promise.resolve(FORMS) : answers(path)))
    const problems = ['timeout must be a whole number', 'the port error is on and leads nowhere']
    const graph = { nodes: GRAPH.nodes.map((one) => ({ ...one, problems })), edges: [] }
    const answer = { graph, problems: [], valid: false, cases_name: {}, cases_judge: null, calls: [] }
    const root = await opened()
    await choose('Reply')
    const checked = async (typed: string): Promise<(string | null)[]> => {
      await type(control(root, 'Max tokens'), typed)
      await new Promise((resolve) => setTimeout(resolve, 450))
      await settleTimers()

      return ['Model', CONNECTIONS].map((title) => stateOf(root, title))
    }

    post.mockResolvedValue(answer)
    expect(await checked('100')).toEqual(['true', 'true'])
    head(root, 'Model').click()
    head(root, CONNECTIONS).click()

    post.mockRejectedValueOnce(new TypeError('Failed to fetch'))
    expect(await checked('200')).toEqual(['false', 'false'])
    expect(words(head(root, 'Model'))).not.toContain('problem')

    expect(await checked('300')).toEqual(['false', 'false'])
    expect(words(head(root, 'Model'))).toMatch(/1 problem$/)
  })

  // Fails without: the sentence of a problem pressed under the drawing handed to the panel of its node.
  it('puts the focus on the field of a problem pressed under the drawing', async () => {
    const problems = ['extra must be an object', 'no tool is registered as "send"']
    const nodes = GRAPH.nodes.map((one) => ({ ...one, problems: one.id === 'Reply' ? problems : [] }))
    const graph = { nodes, edges: [] }
    post.mockResolvedValue({ graph, problems: [], valid: false, cases_name: {}, cases_judge: null, calls: [] })
    const root = await opened()
    await choose('Classify')
    await type(boxOf(root), '{"a":2}')
    await new Promise((resolve) => setTimeout(resolve, 450))
    await settleTimers()

    await press(root, 'Reply: extra must be an object')
    expect(words(root.querySelector('aside h2'))).toBe('Reply')
    expect(document.activeElement).toBe(boxOf(root))

    await press(root, 'Reply: no tool is registered as "send"')
    expect(document.activeElement).toBe(root.querySelector('aside h2'))
  })

  // Fails without: the panel told a reader from one who may edit and has no form to edit in.
  it.each<[string, boolean, () => Promise<unknown>, boolean]>([
    ['one who may edit, while the form loads', true, () => new Promise(() => {}), false],
    ['one who may edit, where the form failed', true, () => Promise.reject(new Error('Broken.')), false],
    ['one who may only view', false, () => Promise.resolve(REGISTRY), true],
  ])('says to %s whether the version is only read', async (_who, edit, registry, said) => {
    const answers = get.getMockImplementation()!
    version = { ...VERSION, can: { ...VERSION.can, change: edit, edit } }
    get.mockImplementation((path: string) => (path === 'registry' ? registry() : answers(path)))
    const root = await opened()
    await choose('Classify')

    expect(words(root.querySelector('aside h2'))).toBe('Classify')
    expect(boxOf(root)).toBeNull()
    expect(words(root.querySelector('aside')).includes('This version is only read here.')).toBe(said)
  })

  // Fails without: what the page opened forgotten where a deletion and its Undo choose the node.
  it('forgets what it opened when a deletion and its Undo choose', async () => {
    const root = await opened()
    await choose('Classify')
    await pressF2(root)

    await press(root, 'Delete this node')
    await press(root, 'Undo')
    await choose('Classify')

    expect(stateOf(root, CONNECTIONS)).toBe('false')
  })

  // Fails without: what the page opened forgotten where another version is opened, whose node chosen has the same id.
  it('forgets what it opened when another version is opened', async () => {
    versions = [NEWER, VERSION]
    const number = ref('1')
    const root = await opened(number)
    await choose('Classify')
    await pressF2(root)

    number.value = '2'
    await settleTimers()
    await choose('Classify')

    expect(stateOf(root, CONNECTIONS)).toBe('false')
  })
})

describe('a run asked for from the editor', () => {
  const READ = { version: 1, calls_model: false, refusal: null, reason: null, spent: { amount: '0.41', currency: 'USD', day: null }, takes: null }
  const STEP = { sequence: 1, node_id: 'Classify', type: 'agent', port: 'out', duration_ms: 12, input: { text: 'Hello' }, output: { text: 'A greeting' }, undone: false }
  const RUN = { run: { id: 412, status: 'done', expired: false, failure: null, failed_steps: 0, version: { id: 1, number: 1, hash: 'abc' }, steps: [STEP] }, chain: null }

  /** The page of version 1 for one who may run it, after "Run version 1" and the window's own button are pressed. */
  async function askedRun(): Promise<HTMLElement> {
    version = { ...VERSION, can: { ...VERSION.can, run: true } as typeof VERSION.can }
    const before = get.getMockImplementation()!
    get.mockImplementation(async (path: string) => (path === 'versions/1/run' ? READ : path === 'runs/412' ? RUN : before(path)))
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ run: 412, status: 'queued' }), { status: 202 })))

    const root = await opened()
    button(root, 'Run version 1').click()
    await settleTimers()
    button(document.querySelector('dialog[open]')!, 'Run now').click()
    await settleTimers()

    return root
  }

  // Fails without: the page watching the run its head asked for, on the line over the drawing and on the cards, until the graph is edited.
  it('shows the run on its drawing, stays where it is and takes the marks away at an edit', async () => {
    const root = await askedRun()

    expect(words(root)).toContain('Run 412 of version 1.')
    expect([...(drawn.attrs.lit as { nodes: Set<string> }).nodes]).toEqual(['Classify'])
    expect(router.push).not.toHaveBeenCalled()

    drawn.select('Reply')
    await settleTimers()
    button(root, 'Delete').click()
    await settleTimers()

    expect(words(root)).not.toContain('Run 412 of version 1.')
    expect(drawn.attrs.lit).toBeNull()
    vi.unstubAllGlobals()
  })

  // Fails without: the chosen step and what can be redone kept where a press reads the same version again.
  it('keeps the choice and the history when a press reads the same version again', async () => {
    version = { ...VERSION, can: { ...VERSION.can, run: true } as typeof VERSION.can }
    const before = get.getMockImplementation()!
    get.mockImplementation(async (path: string) => (path === 'versions/1/run' ? READ : before(path)))
    const root = await opened()
    await choose('Reply')
    await press(root, 'Delete this node')
    await press(root, 'Undo')
    await choose('Reply')

    await press(root, 'Run version 1')

    expect(drawn.attrs.chosen).toEqual(['Reply'])
    await press(root, 'Redo')
    expect((drawn.attrs.graph as typeof GRAPH).nodes.map((one) => one.id)).toEqual(['Classify'])
  })

  // Fails without: the window of a run opened once the flow's read has answered, so that it names who runs.
  it('opens the window of a run once the flow has been read', async () => {
    version = { ...VERSION, can: { ...VERSION.can, run: true } as typeof VERSION.can }
    const before = get.getMockImplementation()!
    const FLOW = { flow: { slug: 'f', name: 'F', active_version: null }, can: {}, actor: 'dashboard:anna', trigger: { kind: 'trigger.manual', schedules: [] } }
    const waiting: ((flow: unknown) => void)[] = []
    get.mockImplementation(async (path: string) => (path === 'versions/1/run' ? READ : path === 'flows/f' ? new Promise((done) => waiting.push(done)) : before(path)))
    const root = await opened()
    button(root, 'Run version 1').click()
    await settleTimers()
    const early = document.querySelector('dialog[open]')?.textContent ?? ''

    waiting.forEach((done) => done(FLOW))
    await settleTimers()

    expect(early).not.toContain('Nobody')
    expect(document.querySelector('dialog[open]')!.textContent).toContain('dashboard:anna')
  })

  // Fails without: a reading shown whole in the editor where the browser asks for reduced motion.
  it('shows a reading of its run whole where nothing is to move', async () => {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('reduced-motion'), media: query, addEventListener: () => {}, removeEventListener: () => {} }))
    version = { ...VERSION, can: { ...VERSION.can, run: true } as typeof VERSION.can }
    const before = get.getMockImplementation()!
    const step = (sequence: number, node_id: string) => ({ ...STEP, sequence, node_id })
    let read = { run: { ...RUN.run, status: 'running', steps: [step(1, 'Classify')] }, chain: null }
    get.mockImplementation(async (path: string) => (path === 'versions/1/run' ? READ : path === 'runs/412' ? read : before(path)))
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ run: 412, status: 'queued' }), { status: 202 })))
    const root = await opened()
    await press(root, 'Run version 1')
    button(document.querySelector('dialog[open]')!, 'Run now').click()
    await settleTimers()

    read = { run: { ...read.run, status: 'done', steps: [step(1, 'Classify'), step(2, 'Reply'), step(3, 'Classify')] }, chain: null }
    await new Promise((resolve) => setTimeout(resolve, FAST_POLL_MS + 100))

    expect((drawn.attrs.visits as Map<string, number>).get('Classify')).toBe(2)
    vi.unstubAllGlobals()
  })

  // Fails without: the chosen step and what can be redone kept where an activation reads the same version again.
  it('keeps the choice and the history when the version shown is activated', async () => {
    version = { ...VERSION, can: { ...VERSION.can, activate: true } as typeof VERSION.can }
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ version: { id: 1, number: 1, state: 'active' }, flow: {}, retired: null, notes: [], callers: null }))))
    const root = await opened()
    await choose('Reply')
    await press(root, 'Delete this node')
    await press(root, 'Undo')
    await choose('Reply')

    await press(root, 'Activate')
    post.mockResolvedValueOnce({ version: { id: 1, number: 1, state: 'active' }, flow: {}, retired: null, notes: [], callers: null })
    version = { ...version, state: 'active' }
    document.querySelector('dialog[open] form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settleTimers()

    expect(words(root)).toContain('Version 1 is active.')
    expect(drawn.attrs.chosen).toEqual(['Reply'])
    await press(root, 'Redo')
    expect((drawn.attrs.graph as typeof GRAPH).nodes.map((one) => one.id)).toEqual(['Classify'])
    vi.unstubAllGlobals()
  })

  // Fails without: the focus given to the drawing, or to the list where that is shown, when "Clear the marks" goes with its line.
  it.each([['the drawing', false], ['the list', true]])('gives the focus to %s after the marks are cleared', async (_, list) => {
    drawn.focused.mockReset().mockReturnValue(!list)
    const root = await askedRun()
    if (list) {
      await press(root, 'Show the nodes as a list')
    }
    document.body.append(root)

    await press(root, 'Clear the marks')

    if (list) {
      expect(document.activeElement!.closest('ol')).not.toBeNull()
    } else {
      expect(drawn.focused).toHaveBeenCalled()
    }
    vi.unstubAllGlobals()
  })

  // Fails without: the box of a played step above its settings, none for a step the run did not play, gone with the marks.
  it('shows in the panel what a played step was given, and nothing of a step not played', async () => {
    const root = await askedRun()

    drawn.select('Classify')
    await settleTimers()
    expect(words(root)).toContain('In run 412')
    expect(words(root)).toContain('Step 1, left by out after 12 ms')

    drawn.select('Reply')
    await settleTimers()
    expect(words(root)).not.toContain('In run 412')

    drawn.select('Classify')
    await settleTimers()
    button(root, 'Clear the marks').click()
    await settleTimers()
    expect(words(root)).not.toContain('In run 412')
    vi.unstubAllGlobals()
  })
})

describe('Canvas: where a type let go on the drawing is put', () => {
  /** `Reply` stored so near under `Classify` that the drawing shows it moved down. */
  const NEAR = { Classify: { x: 0, y: 0 }, Reply: { x: 0, y: 120 } }

  async function droppedAt(point: { x: number; y: number }): Promise<{ x: number; y: number }> {
    version = { ...VERSION, positions: NEAR } as unknown as typeof VERSION
    await opened()

    ;(drawn.attrs.onDropType as (type: string, at: { x: number; y: number }) => void)('agent', point)
    await settleTimers()

    const places = drawn.attrs.positions as Record<string, { x: number; y: number }>

    return places[Object.keys(places).find((id) => !(id in NEAR))!]!
  }

  // Fails without: the new card sized with the lines it will have.
  it('is centred on the point by the height of its lines', async () => {
    expect(await droppedAt({ x: 1000, y: 1000 })).toEqual({ x: 880, y: 936 })
  })

  // Fails without: the other cards measured where they are shown, not where they are stored.
  it('moves clear of a card where it is shown', async () => {
    expect(await droppedAt({ x: 120, y: 354 })).toEqual({ x: 0, y: 450 })
  })
})
