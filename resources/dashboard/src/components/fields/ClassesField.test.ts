import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import type { Field } from '../../types'
import ClassesField from './ClassesField.vue'

const CLASSES: Field = { key: 'classes', label: 'Classes', kind: 'classes', help: 'What the message is sorted by.' }

type Moves = { from: string; to: string }[]

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

interface Drawn {
  root: HTMLElement
  /** What the field emitted, in order: each update, each rename of labels and each of classes. */
  log: [string, unknown][]
  sent: unknown[]
  invalid: boolean[]
  /** The edges leaving the node, each by the port it is on, as the canvas moves them. */
  edges: Record<string, string>
  give: (value: unknown) => Promise<void>
}

/** The field as a form holds it: what it sends is given back to it. */
async function drawn(value: unknown, more: { stops?: string[]; route?: string | null; edges?: Record<string, string>; help?: string | null } = {}): Promise<Drawn> {
  const root = document.createElement('div')
  document.body.append(root)
  const held = reactive<{ value: unknown; edges: Record<string, string> }>({ value, edges: { ...(more.edges ?? {}) } })
  const log: [string, unknown][] = []
  const sent: unknown[] = []
  const invalid: boolean[] = []
  app = createApp({
    render: () =>
      h(ClassesField, {
        field: CLASSES,
        value: held.value,
        id: 'classes',
        describedBy: '',
        help: more.help ?? null,
        stops: more.stops ?? [],
        route: more.route ?? null,
        taken: Object.values(held.edges),
        onUpdate: (next: unknown) => {
          log.push(['update', next])
          sent.push(next)
          held.value = next
        },
        onRenamed: (renamed: { class: string; moves: Moves }) => {
          log.push(['renamed', renamed])
          // As the canvas does, with no guard of its own: every move read before any is written.
          if (renamed.class === more.route) {
            Object.assign(held.edges, Object.fromEntries(Object.entries(held.edges).map(([edge, port]) => [edge, renamed.moves.find((move) => move.from === port)?.to ?? port])))
          }
        },
        onNamed: (named: unknown) => log.push(['named', named]),
        onInvalid: (is: boolean) => invalid.push(is),
      }),
  })
  app.mount(root)
  await nextTick()

  const give = async (next: unknown): Promise<void> => {
    held.value = next
    await nextTick()
  }

  return { root, log, sent, invalid, edges: held.edges, give }
}

const labelled = (root: HTMLElement, words: string): HTMLInputElement[] =>
  [...root.querySelectorAll<HTMLInputElement>('input')].filter((input) => root.querySelector(`label[for="${input.id}"]`)?.textContent?.trim() === words)
const classBox = (root: HTMLElement, at: number): HTMLElement => root.querySelectorAll<HTMLElement>('fieldset')[at]!
const button = (root: HTMLElement, words: string): HTMLButtonElement | undefined =>
  [...root.querySelectorAll('button')].find((one) => one.textContent?.trim() === words || one.getAttribute('aria-label') === words)

const typedInto = async (input: HTMLInputElement, text: string): Promise<void> => {
  input.value = text
  input.dispatchEvent(new Event('input'))
  await nextTick()
}

type Step = (root: HTMLElement) => Promise<void>

/** Each text typed into the class's name in turn, a key at a time as given. */
const className =
  (at: number, ...texts: string[]): Step =>
  async (root) => {
    for (const text of texts) {
      await typedInto(labelled(classBox(root, at), 'Name')[0]!, text)
    }
  }
const labelName =
  (at: number, label: number, ...texts: string[]): Step =>
  async (root) => {
    for (const text of texts) {
      await typedInto(labelled(classBox(root, at), 'Label')[label]!, text)
    }
  }
const meaning =
  (at: number, label: number, text: string): Step =>
  async (root) => {
    await typedInto(labelled(classBox(root, at), 'It means')[label]!, text)
  }
const press =
  (words: string): Step =>
  async (root) => {
    button(root, words)!.click()
    await nextTick()
  }

const TOPIC = { topic: { labels: { billing: 'A bill.', refund: 'Money back.' } } }
const LANGUAGE = { language: { labels: { en: 'English.', lt: 'Lithuanian.' } } }
const TONE = { tone: { labels: { calm: 'Calm.', sharp: 'Sharp.' } } }
const BOTH = { ...LANGUAGE, ...TOPIC }

const SENTENCES = [
  'A class needs a name.',
  "A class's name is small letters, digits and _, and not digits alone.",
  'Two classes are named tone.',
  "A class cannot be named reason: that name holds the model's reason.",
  'A class cannot be named route: that name holds the way the run went.',
  'A class cannot be named ended_at: that name holds where the run ended.',
  'A class needs 2 to 20 labels.',
  'A label needs a name.',
  'Say what billing means, in one sentence.',
  'Two labels are named billing.',
  'refused is also a stop of this node: a port may be only one of them.',
]

interface Route {
  name: string
  start: unknown
  stops?: string[]
  route?: string | null
  steps: Step[]
  sent: unknown[] | 'nothing'
  sentences: string[]
  invalid: boolean[]
  renamed?: { class: string; moves: Moves }[]
  /** The edges leaving the node at the start, each by its port, and where they are at the end. */
  edges?: Record<string, string>
  edgesAfter?: Record<string, string>
  named?: { from: string; to: string | null }[][]
}

const ROUTES: Route[] = [
  // Fails without: a class added with two empty labels, writing nothing and saying what is missing.
  { name: 'a class added and left', start: undefined, steps: [press('Add a class')], sent: 'nothing', sentences: ['A class needs a name.', 'A label needs a name.', 'A label needs a name.'], invalid: [true] },
  // Fails without: a class written once it has a name, its labels left out while they have none.
  { name: 'a name typed', start: undefined, steps: [press('Add a class'), className(0, 't', 'to', 'topic')], sent: [{ t: { labels: {} } }, { to: { labels: {} } }, { topic: { labels: {} } }], sentences: ['A label needs a name.', 'A label needs a name.'], invalid: [true], named: [[{ from: 't', to: 'to' }], [{ from: 'to', to: 'topic' }]] },
  // Fails without: a name of digits alone refused, as a key it would make the map a list.
  { name: 'a name of digits alone', start: TOPIC, steps: [className(0, '12')], sent: [{ 12: TOPIC.topic }], sentences: ["A class's name is small letters, digits and _, and not digits alone."], invalid: [true] },
  // Fails without: two classes of one name said so, and each written under its last whole name.
  { name: 'a name twice', start: { ...TONE, ...TOPIC }, steps: [className(1, 'tone')], sent: 'nothing', sentences: ['Two classes are named tone.', 'Two classes are named tone.'], invalid: [true] },
  // Fails without: the three names a run's output holds refused, each with what it holds.
  { name: 'reason, route and ended_at', start: TOPIC, steps: [className(0, 'reason'), className(0, 'route'), className(0, 'ended_at')], sent: [{ reason: TOPIC.topic }, { route: TOPIC.topic }, { ended_at: TOPIC.topic }], sentences: ['A class cannot be named ended_at: that name holds where the run ended.'], invalid: [true] },
  // Fails without: a label added with no name, writing nothing and saying what is missing.
  { name: 'a label added and left', start: TOPIC, steps: [press('Add a label to topic')], sent: 'nothing', sentences: ['A label needs a name.'], invalid: [true] },
  // Fails without: an emptied meaning written as typed and said at fault.
  { name: 'a meaning emptied by typing', start: TOPIC, steps: [meaning(0, 0, '')], sent: [{ topic: { labels: { billing: '', refund: 'Money back.' } } }], sentences: ['Say what billing means, in one sentence.'], invalid: [true] },
  // Fails without: a label of the routing class named as a stop said at fault, its edge following where no edge is on the stop's port.
  { name: 'a label that is a stop', start: TOPIC, stops: ['refused'], route: 'topic', steps: [labelName(0, 0, 'refused')], sent: [{ topic: { labels: { refund: 'Money back.', refused: 'A bill.' } } }], sentences: ['refused is also a stop of this node: a port may be only one of them.'], invalid: [true], renamed: [{ class: 'topic', moves: [{ from: 'billing', to: 'refused' }] }], edges: { bill: 'billing', back: 'refund' }, edgesAfter: { bill: 'refused', back: 'refund' } },
  // Fails without: a class removed said, so the route that named it is taken out.
  { name: 'a class removed that was the route', start: BOTH, route: 'topic', steps: [press('Remove class 2')], sent: [LANGUAGE], sentences: [], invalid: [], named: [[{ from: 'topic', to: null }]] },
  // Fails without: a class renamed said, so the route follows it.
  { name: 'a class renamed that was the route', start: BOTH, route: 'topic', steps: [className(1, 'topics')], sent: [{ ...LANGUAGE, topics: TOPIC.topic }], sentences: [], invalid: [], named: [[{ from: 'topic', to: 'topics' }]] },
  // Fails without: a label renamed a key at a time moving its edge from the one whole name to the next.
  { name: 'a label of the routing class renamed a key at a time', start: LANGUAGE, steps: [labelName(0, 0, 'eng')], sent: [{ language: { labels: { lt: 'Lithuanian.', eng: 'English.' } } }], sentences: [], invalid: [], renamed: [{ class: 'language', moves: [{ from: 'en', to: 'eng' }] }] },
  // Fails without: a name that passes through empty carrying nothing until it is whole again, and then from its last whole name.
  {
    name: 'renamed through an empty name',
    start: LANGUAGE,
    steps: [labelName(0, 0, 'e', '', 'f', 'fr')],
    sent: [{ language: { labels: { lt: 'Lithuanian.', e: 'English.' } } }, { language: { labels: { lt: 'Lithuanian.', f: 'English.' } } }, { language: { labels: { lt: 'Lithuanian.', fr: 'English.' } } }],
    sentences: [],
    invalid: [true, false],
    renamed: [{ class: 'language', moves: [{ from: 'en', to: 'e' }] }, { class: 'language', moves: [{ from: 'e', to: 'f' }] }, { class: 'language', moves: [{ from: 'f', to: 'fr' }] }],
  },
  // Fails without: a name that passes through another label's name carrying nothing there, and never that label's edge.
  {
    name: "renamed through another label's name and on",
    start: LANGUAGE,
    steps: [labelName(0, 0, 'l', 'lt', 'ltx')],
    sent: [{ language: { labels: { lt: 'Lithuanian.', l: 'English.' } } }, { language: { labels: { lt: 'Lithuanian.', ltx: 'English.' } } }],
    sentences: [],
    invalid: [true, false],
    renamed: [{ class: 'language', moves: [{ from: 'en', to: 'l' }] }, { class: 'language', moves: [{ from: 'l', to: 'ltx' }] }],
  },
  // Fails without: every label of the class read at each change, so the one left on a held name moves when it is freed.
  {
    name: 'two labels swapping names a key at a time',
    start: LANGUAGE,
    route: 'language',
    edges: { first: 'en', second: 'lt' },
    edgesAfter: { first: 'lt', second: 'en' },
    steps: [labelName(0, 0, 'e', '', 'l', 'lt'), labelName(0, 1, 'l', '', 'e', 'en')],
    sent: [
      { language: { labels: { lt: 'Lithuanian.', e: 'English.' } } },
      { language: { labels: { lt: 'Lithuanian.', l: 'English.' } } },
      { language: { labels: { lt: 'English.', l: 'Lithuanian.' } } },
      { language: { labels: { lt: 'English.', e: 'Lithuanian.' } } },
      { language: { labels: { lt: 'English.', en: 'Lithuanian.' } } },
    ],
    sentences: [],
    invalid: [true, false, true, false, true, false],
    renamed: [
      { class: 'language', moves: [{ from: 'en', to: 'e' }] },
      { class: 'language', moves: [{ from: 'e', to: 'l' }] },
      { class: 'language', moves: [{ from: 'l', to: 'lt' }, { from: 'lt', to: 'l' }] },
      { class: 'language', moves: [{ from: 'l', to: 'e' }] },
      { class: 'language', moves: [{ from: 'e', to: 'en' }] },
    ],
  },
  // Fails without: two rows swapping in one change standing together, both moves in one rename.
  {
    name: 'two labels swapped in one change',
    start: LANGUAGE,
    route: 'language',
    edges: { first: 'en', second: 'lt' },
    edgesAfter: { first: 'lt', second: 'en' },
    steps: [labelName(0, 0, 'lt'), labelName(0, 1, 'en')],
    sent: [{ language: { labels: { en: 'Lithuanian.', lt: 'English.' } } }],
    sentences: [],
    invalid: [true, false],
    renamed: [{ class: 'language', moves: [{ from: 'en', to: 'lt' }, { from: 'lt', to: 'en' }] }],
  },
  // Fails without: a port taken by an edge no label holds blocking the move onto it, so the stop's edge stays its own.
  {
    name: "a label typed through a stop's port an edge is on",
    start: LANGUAGE,
    stops: ['cut'],
    route: 'language',
    edges: { stop: 'cut', first: 'en', second: 'lt' },
    edgesAfter: { stop: 'cut', first: 'cute', second: 'lt' },
    steps: [labelName(0, 0, 'c', 'cu', 'cut', 'cute')],
    sent: [{ language: { labels: { lt: 'Lithuanian.', c: 'English.' } } }, { language: { labels: { lt: 'Lithuanian.', cu: 'English.' } } }, { language: { labels: { lt: 'Lithuanian.', cut: 'English.' } } }, { language: { labels: { lt: 'Lithuanian.', cute: 'English.' } } }],
    sentences: [],
    invalid: [true, false],
    renamed: [{ class: 'language', moves: [{ from: 'en', to: 'c' }] }, { class: 'language', moves: [{ from: 'c', to: 'cu' }] }, { class: 'language', moves: [{ from: 'cu', to: 'cute' }] }],
  },
  // Fails without: a stop's port no edge is on left free, so the label's edge follows through it.
  {
    name: "a label typed through a stop's port no edge is on",
    start: LANGUAGE,
    stops: ['cut'],
    route: 'language',
    edges: { first: 'en', second: 'lt' },
    edgesAfter: { first: 'cute', second: 'lt' },
    steps: [labelName(0, 0, 'c', 'cu', 'cut', 'cute')],
    sent: [{ language: { labels: { lt: 'Lithuanian.', c: 'English.' } } }, { language: { labels: { lt: 'Lithuanian.', cu: 'English.' } } }, { language: { labels: { lt: 'Lithuanian.', cut: 'English.' } } }, { language: { labels: { lt: 'Lithuanian.', cute: 'English.' } } }],
    sentences: [],
    invalid: [true, false],
    renamed: [{ class: 'language', moves: [{ from: 'en', to: 'c' }] }, { class: 'language', moves: [{ from: 'c', to: 'cu' }] }, { class: 'language', moves: [{ from: 'cu', to: 'cut' }] }, { class: 'language', moves: [{ from: 'cut', to: 'cute' }] }],
  },
  // Fails without: the edge a removed label left blocking a move onto its port, so the other label keeps its own edge.
  {
    name: "a label typed through the name of a removed label whose edge stays",
    start: { language: { labels: { x: 'X.', y: 'Y.', z: 'Z.' } } },
    route: 'language',
    edges: { left: 'x', mine: 'y', other: 'z' },
    edgesAfter: { left: 'x', mine: 'xy', other: 'z' },
    steps: [press('Remove label 1 of class 1'), labelName(0, 0, '', 'x', 'xy')],
    sent: [{ language: { labels: { y: 'Y.', z: 'Z.' } } }, { language: { labels: { x: 'Y.', z: 'Z.' } } }, { language: { labels: { xy: 'Y.', z: 'Z.' } } }],
    sentences: [],
    invalid: [true, false],
    renamed: [{ class: 'language', moves: [{ from: 'y', to: 'xy' }] }],
  },
  // Fails without: three rows rotating their names in one change standing together, each onto a port taken by the next.
  {
    name: 'three labels rotated in one change',
    start: { language: { labels: { a: 'A.', b: 'B.', c: 'C.' } } },
    route: 'language',
    edges: { one: 'a', two: 'b', three: 'c' },
    edgesAfter: { one: 'b', two: 'c', three: 'a' },
    steps: [labelName(0, 0, 'b'), labelName(0, 1, 'c'), labelName(0, 2, 'a')],
    sent: [{ language: { labels: { a: 'C.', b: 'A.', c: 'B.' } } }],
    sentences: [],
    invalid: [true, false],
    renamed: [{ class: 'language', moves: [{ from: 'a', to: 'b' }, { from: 'b', to: 'c' }, { from: 'c', to: 'a' }] }],
  },
]

describe('ClassesField: every route to a class', () => {
  it.each(ROUTES)('$name', async (route) => {
    const { root, log, sent, invalid, edges } = await drawn(route.start, { stops: route.stops, route: route.route, edges: route.edges })

    for (const step of route.steps) {
      await step(root)
    }

    expect(sent).toEqual(route.sent === 'nothing' ? [] : route.sent)
    expect([...root.querySelectorAll('p')].map((one) => one.textContent!.trim()).filter((text) => SENTENCES.includes(text))).toEqual(route.sentences)
    const marked = [...root.querySelectorAll('[aria-invalid="true"]')].flatMap((control) => (control.getAttribute('aria-describedby') ?? '').split(' ').map((id) => document.getElementById(id)?.textContent?.trim()))
    expect(route.sentences.filter((sentence) => sentence !== 'A class needs 2 to 20 labels.').every((sentence) => marked.includes(sentence))).toBe(true)
    expect(invalid).toEqual(route.invalid)
    expect(log.filter(([kind]) => kind === 'renamed').map(([, what]) => what)).toEqual(route.renamed ?? [])
    expect(log.filter(([kind]) => kind === 'named').map(([, what]) => what)).toEqual(route.named ?? [])
    if (route.edgesAfter !== undefined) {
      expect(edges).toEqual(route.edgesAfter)
    }
  })
})

describe('ClassesField', () => {
  // Fails without: the renames emitted before the update they belong to.
  it('says a rename before the update it belongs to', async () => {
    const { root, log } = await drawn(LANGUAGE)

    await className(0, 'tongue')(root)
    await labelName(0, 0, 'eng')(root)

    expect(log.map(([kind]) => kind)).toEqual(['named', 'update', 'renamed', 'update'])
  })

  // Fails without: an untouched field emitting nothing, whatever the order of the stored keys.
  it('emits nothing when it is drawn', async () => {
    const { log, invalid } = await drawn({ topic: { labels: { refund: 'Money back.', billing: 'A bill.' } } })

    expect(log).toEqual([])
    expect(invalid).toEqual([])
  })

  // Fails without: a class map rows cannot draw shown as stored, and emptied when started with rows.
  it('shows a class with a key beside its labels as stored, and empties it when started with rows', async () => {
    const stored = { topic: { labels: { a: 'A.', b: 'B.' }, note: 'x' } }
    const { root, sent } = await drawn(stored)

    expect(root.querySelector('input')).toBeNull()
    expect(JSON.parse(root.querySelector('pre')!.textContent!)).toEqual(stored)

    await press('Start with rows')(root)

    expect(sent).toEqual([undefined])
    expect(button(root, 'Add a class')).toBeDefined()
  })

  // Fails without: the reason a class holding a key beside its labels is shown as stored.
  it('says why a class holding a key beside its labels is shown as stored', async () => {
    const { root } = await drawn({ topic: { labels: { a: 'A.', b: 'B.' }, note: 'x' } })

    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored. A class holds a key beside its labels.')
  })

  // Fails without: the reason said only where a class holds a key beside its labels, not for any other stored value.
  it('gives no reason for a class map that is no object', async () => {
    const { root } = await drawn('topic')

    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored.')
    expect(root.textContent).not.toContain('beside its labels')
  })

  // Fails without: every input labelled, and ids by the row's own key so that no name can make two alike.
  it('labels every input and gives each its own id, whatever the names', async () => {
    const { root } = await drawn({ classes: { labels: { classes: 'A.', label: 'B.' } }, label: { labels: { name: 'C.', classes: 'D.' } } })

    const inputs = [...root.querySelectorAll('input')]
    expect(inputs.every((input) => root.querySelector(`label[for="${input.id}"]`) !== null)).toBe(true)
    expect(new Set([...root.querySelectorAll('[id]')].map((one) => one.id)).size).toBe(root.querySelectorAll('[id]').length)
  })

  // Fails without: a label's Remove naming what it removes, and the fault of a row going with it.
  it('takes a fault away with the row it was said of', async () => {
    const { root, invalid } = await drawn(TOPIC)

    await press('Add a label to topic')(root)
    await press('Remove label 3 of class 1')(root)

    expect(invalid).toEqual([true, false])
    expect(root.textContent).not.toContain('A label needs a name.')
  })

  // Fails without: Add a label drawn while the class has fewer than twenty labels alone.
  it('offers no label beyond twenty', async () => {
    const twenty = Object.fromEntries(Array.from({ length: 20 }, (_, at) => [`l${at}`, `Label ${at}.`]))
    const { root } = await drawn({ topic: { labels: twenty } })

    expect(button(root, 'Add a label to topic')).toBeUndefined()
  })

  // Fails without: the count of labels said under them.
  it('says a class of one label needs 2 to 20', async () => {
    const { root } = await drawn({ topic: { labels: { yes: 'Yes.' } } })

    expect(root.textContent).toContain('A class needs 2 to 20 labels.')
  })

  // Fails without: the help drawn under the field's label, above the first class.
  it('says its help under its label, above the classes', async () => {
    const { root } = await drawn(TOPIC, { help: 'What the message is sorted by.' })
    const help = [...root.querySelectorAll('p')].find((one) => one.textContent?.trim() === 'What the message is sorted by.')!
    const heading = [...root.querySelectorAll('span')].find((one) => one.textContent?.trim() === 'Classes')!

    expect(help.id).toBe('classes-help')
    expect(heading.compareDocumentPosition(help) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(help.compareDocumentPosition(classBox(root, 0)) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })

  // Fails without: a class's box titled by its name, and by its place while the name is empty.
  it('titles a class by its name, and by its place while it has none', async () => {
    const { root } = await drawn(TOPIC)

    expect(classBox(root, 0).querySelector('legend')?.textContent?.trim()).toBe('topic')
    await className(0, '')(root)
    expect(classBox(root, 0).querySelector('legend')?.textContent?.trim()).toBe('Class 1')
  })

  // Fails without: a label's Remove on the row of its name, with what it means under them.
  it("draws a label's Remove beside its name and what it means under them", async () => {
    const { root } = await drawn(TOPIC)
    const name = labelled(root, 'Label')[0]!
    const meant = labelled(root, 'It means')[0]!
    const remove = button(root, 'Remove label 1 of class 1')!
    let row: HTMLElement = name.parentElement!
    while (!row.contains(remove)) {
      row = row.parentElement!
    }

    expect(row.contains(meant)).toBe(false)
    expect(remove.compareDocumentPosition(meant) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })

  // Fails without: an undone edit drawn again from the config.
  it('draws again a value given from outside', async () => {
    const { root, give } = await drawn(TOPIC)

    await labelName(0, 0, 'bill')(root)
    await give(TOPIC)

    expect(labelled(root, 'Label').map((input) => input.value)).toEqual(['billing', 'refund'])
  })
})
