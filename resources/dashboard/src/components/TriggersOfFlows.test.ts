import { describe, expect, it } from 'vitest'
import { h, nextTick, ref, shallowReactive } from 'vue'
import { lastOf, triggerEventListenerOf, triggerListenerOf, triggerMailListenerOf, triggersFlowOf } from '../triggers/fixture'
import type { TriggersFlow } from '../types'
import TriggersOfFlows from './TriggersOfFlows.vue'
import { NO_TRIGGER_QUEUE, mountsApps, words, LinkStub } from '../testing'
import { paid } from '../triggers/testing'
import { entries, focusedLabel, menus } from './testing'

const FIELDS = 'The application now gives other fields of invoices than this version was made with: email was added. The trigger watches until a new version is made, evaluated and turned on.'
const MORE = 'Version 4 listens to more than version 3 did: deleted was added. The trigger watches again until you turn it on.'

const gathers = { coalesce: { seconds: 30, subject: true } }
const none = { started: 0, refused: 0 }
const cost = { called_model: true }

/** The flows of the approved board U1, in the order of their names. */
const FLOWS: TriggersFlow[] = [
  triggersFlowOf({
    slug: 'invoice-reminder',
    name: 'Invoice reminder',
    listener: triggerListenerOf({ source: 'invoices', events: ['created'], fixed: true, watched: null, watched_since: null, note: { words: FIELDS, names: ['invoices', 'email'] } }),
    last: lastOf({ id: 4871, at: '2026-12-09T08:30:00+00:00', cost_usd: '0.002', ...cost }),
    day: none,
  }),
  triggersFlowOf({ last: null, day: none }),
  triggersFlowOf({
    slug: 'paid-order-thanks',
    name: 'Paid order, thanks',
    listener: triggerListenerOf({ ...gathers, when: [paid, paid], mode: 'on', given: 'on', pending: 2 }),
    last: lastOf({ cost_usd: '0.003', ...cost }),
  }),
  triggersFlowOf({
    slug: 'paid-thanks',
    name: 'Paid, thanks',
    listener: triggerEventListenerOf({ mode: 'on', given: 'on' }),
    last: lastOf({ id: 5120, at: '2026-12-13T09:15:00+00:00', cost_usd: '0.001', ...cost }),
    day: { started: 12, refused: 0 },
  }),
  triggersFlowOf({
    slug: 'stock-alert',
    name: 'Stock alert',
    listener: triggerListenerOf({ source: 'products', events: ['updated'], when: [paid], mode: 'off', given: 'off' }),
    last: lastOf({ id: 4980, status: 'refused', failure: 'budget', at: '2026-12-13T08:03:00+00:00' }),
    day: { started: 6, refused: 1 },
  }),
]

interface Props {
  flows: TriggersFlow[]
  may: boolean
  queue: string | null
  busy?: boolean
}

const { mount, unmount } = mountsApps()

/**
 * The list as a table and as cards, both drawn and one hidden by the width, with what it emits; `props` can be changed
 * as a read changes them.
 */
function draw(over: Partial<Props> = {}) {
  const props = shallowReactive<Props>({ flows: FLOWS, may: true, queue: null, ...over })
  const sent: string[][] = []
  const list = ref<InstanceType<typeof TriggersOfFlows> | null>(null)
  const { root } = mount({ render: () => h(TriggersOfFlows, { ...props, ref: list, onSet: (...of: string[]) => sent.push(of) }) }, { before: (app) => app.component('RouterLink', LinkStub) })

  return { root, props, sent, list: () => list.value!, rows: [...root.querySelectorAll('tbody tr')], cards: [...root.querySelectorAll('ul > li')] }
}

/** The words as they are read: each piece of text apart from the next, whatever box holds it. */
function pieces(of: Element): string {
  const texts = (node: Node): string[] => (node instanceof Text ? [node.data] : [...node.childNodes].flatMap(texts))

  return texts(of).map((text) => text.replace(/\s+/g, ' ').trim()).filter((text) => text !== '').join(' ')
}
const cells = (row: Element) => [...row.querySelectorAll('td')].map(pieces)
const strongOf = (of: Element) => [...of.querySelectorAll('b')].map(words)
const buttonsOf = (of: Element) => [...of.querySelectorAll<HTMLElement>('button:not([aria-haspopup])')]
const dots = (of: Element) => [...of.querySelectorAll<HTMLElement>('button[aria-haspopup="menu"]')]

describe("TriggersOfFlows: the board's five rows", () => {
  // Fails without: the table with its caption, its columns and a cell for each.
  it('is a table with its caption and its columns, a row for each flow in the order of the read', () => {
    const { root, rows } = draw()

    expect(words(root.querySelector('table caption'))).toBe("Triggers of every flow, by the flow's name")
    expect([...root.querySelectorAll('th[scope="col"]')].map(words)).toEqual(['Flow', 'Listens to', 'Mode', 'Last run', 'In the last 24 hours', 'Actions'])
    expect(root.querySelector('th:last-child > .sr-only')).not.toBeNull()
    expect(rows.map((row) => cells(row).slice(0, 5))).toEqual([
      ['Invoice reminder', 'Record invoices : created The application now gives other fields of invoices than this version was made with: email was added. The trigger watches until a new version is made, evaluated and turned on. Open the flow', 'Watching only', 'Run 4871 Done 9 Dec, 08:30 UTC 0.00200 USD', 'None'],
      ['Order follow-up', 'Record orders : created, updated', 'Watching only 4,012 runs would have started since 9 Dec 2026, 14:20 UTC', 'No run yet', 'None'],
      ['Paid order, thanks', 'Record orders : created, updated 2 conditions · one run for the events of one record within 30 seconds', 'On 2 runs wait for their time.', 'Run 5131 Done 13 Dec, 10:42 UTC 0.00300 USD', '38 started , 2 refused'],
      ['Paid, thanks', 'Event order-paid', 'On', 'Run 5120 Done 13 Dec, 09:15 UTC 0.00100 USD', '12 started'],
      ['Stock alert', 'Record products : updated 1 condition', 'Off', 'Run 4980 Refused 13 Dec, 08:03 UTC · its budget was spent', '6 started , 1 refused'],
    ])
    expect([1, 4].map((cell) => words(rows[4]!.children[cell]))).toEqual(['Record products: updated 1 condition', '6 started, 1 refused'])
    expect(rows.map((row) => row.getAttribute('data-trigger'))).toEqual(FLOWS.map((flow) => flow.slug))
  })

  // Fails without: the cards drawn from the same rows as the table, in the boards' order.
  it('is a card for each trigger where the list is narrow, with the same words', () => {
    const { cards } = draw()

    expect(cards.map(pieces)).toEqual([
      `Invoice reminder Watching only Record invoices : created ${FIELDS} Open the flow Last run: Run 4871 Done 9 Dec, 08:30 UTC 0.00200 USD In the last 24 hours: None`,
      'Order follow-up Watching only Record orders : created, updated 4,012 runs would have started since 9 Dec 2026, 14:20 UTC Last run: No run yet In the last 24 hours: None Turn on Turn off',
      'Paid order, thanks On Record orders : created, updated 2 conditions · one run for the events of one record within 30 seconds 2 runs wait for their time. Last run: Run 5131 Done 13 Dec, 10:42 UTC 0.00300 USD In the last 24 hours: 38 started , 2 refused Watch only Turn off',
      'Paid, thanks On Event order-paid Last run: Run 5120 Done 13 Dec, 09:15 UTC 0.00100 USD In the last 24 hours: 12 started Watch only Turn off',
      'Stock alert Off Record products : updated 1 condition Last run: Run 4980 Refused 13 Dec, 08:03 UTC · its budget was spent In the last 24 hours: 6 started , 1 refused Watch only Turn on',
    ])
    expect(cards.map((card) => card.getAttribute('data-trigger'))).toEqual(FLOWS.map((flow) => flow.slug))
  })

  // Fails without: one width of the list itself that shows the one drawing and takes the other from the eye
  // and from a screen reader.
  it('shows one of the two by the width of the list, and the row of buttons or the one of the menu', () => {
    const { root, rows } = draw()
    const list = root.querySelector('ul')!
    const row = rows[1]!

    expect(root.querySelector('section')!.classList.contains('@container/triggers')).toBe(true)
    expect([...root.querySelector('table')!.parentElement!.classList]).toEqual(expect.arrayContaining(['hidden', '@min-[900px]/triggers:block']))
    expect([...list.classList]).toEqual(expect.arrayContaining(['@min-[900px]/triggers:hidden', '@min-[640px]/triggers:grid-cols-2']))
    expect(list.getAttribute('aria-label')).toBe("Triggers of every flow, by the flow's name")
    expect([...buttonsOf(row)[0]!.parentElement!.classList]).toEqual(expect.arrayContaining(['hidden', '@min-[1100px]/triggers:flex']))
    expect(dots(row)[0]!.classList.contains('@min-[1100px]/triggers:hidden')).toBe(true)
  })

  // Fails without: the two links of a row, and the one of a trigger that cannot be set, named by its flow.
  it("leads to the flow's page and to the last run, and once more to the flow of a trigger that cannot be set", () => {
    const { rows, cards } = draw()
    const linksOf = (of: Element) => [...of.querySelectorAll('a')].map((link) => [link.getAttribute('aria-label') ?? words(link), link.getAttribute('href')])

    for (const drawn of [rows, cards]) {
      expect(linksOf(drawn[0]!)).toEqual([
        ['Invoice reminder', '/flows/invoice-reminder/versions'],
        ['Open the flow Invoice reminder', '/flows/invoice-reminder/versions'],
        ['Run 4871', '/runs/4871'],
      ])
      expect(linksOf(drawn[1]!)).toEqual([['Order follow-up', '/flows/order-follow-up/versions']])
      expect(linksOf(drawn[4]!)).toEqual([['Stock alert', '/flows/stock-alert/versions'], ['Run 4980', '/runs/4980']])
    }
  })
})

describe('TriggersOfFlows: what a row says besides', () => {
  // Fails without: the note with its mark and its names in semibold, and no way to the flow beside buttons.
  it('draws a note with its names in semibold, and leaves a trigger that can be set its buttons', () => {
    const { rows, cards } = draw({ flows: [triggersFlowOf({ listener: triggerListenerOf({ note: { words: MORE, names: ['deleted'] }, watched: 12 }) })] })

    for (const row of [rows[0]!, cards[0]!]) {
      const note = row.querySelector('p.text-warn-ink')!
      expect(words(note)).toBe(MORE)
      expect(strongOf(note)).toEqual(['deleted'])
      expect(note.querySelector('svg[aria-hidden="true"]')).not.toBeNull()
      expect(buttonsOf(row).map(words)).toEqual(['Turn on', 'Turn off'])
      expect(words(row)).not.toContain('Open the flow')
    }
  })

  // Fails without: `At most ` before the count, plain, with the count alone in semibold.
  it('says of a trigger that gathers that its count is an upper bound', () => {
    const { rows, cards } = draw({ flows: [triggersFlowOf({ listener: triggerListenerOf(gathers) })] })

    for (const row of [rows[0]!, cards[0]!]) {
      expect(words(row)).toContain('At most 4,012 runs would have started')
      expect(strongOf(row)).toEqual(['4,012 runs'])
    }
  })

  // Fails without: the words of a count of 0 and the line of when it began under them.
  it('says of a trigger that met nothing yet since when it watches', () => {
    expect(cells(draw({ flows: [triggersFlowOf({ listener: triggerListenerOf({ watched: 0 }) })] }).rows[0]!)[2]).toBe('Watching only Nothing yet that it would have started since 9 Dec 2026, 14:20 UTC')
  })

  // Fails without: UTC after the hour, the reason of a failed run in the failing ink, the cost only where it is known,
  // as a piece of its own with no dot, and no reason of one that reads expired.
  it('writes a last run with UTC after its hour, and its cost apart from the line of its hour', () => {
    const flows = [
      { status: 'failed', failure: 'provider', cost_usd: '0.02', ...cost },
      { status: 'running' },
      { status: 'failed', failure: 'expired', expired: true },
    ].map((last, at) => triggersFlowOf({ slug: `f${at}`, last: lastOf({ id: at, ...last }) }))
    const { rows, cards } = draw({ flows })

    expect(rows.map((row) => cells(row)[3])).toEqual(["Run 0 Failed 13 Dec, 10:42 UTC · the model's provider 0.02 USD", 'Run 1 Running 13 Dec, 10:42 UTC', 'Run 2 Expired 13 Dec, 10:42 UTC'])
    for (const drawn of [rows, cards]) {
      expect([...drawn[0]!.querySelectorAll('.text-fail-ink')].map(words)).toEqual(["the model's provider"])
      const link = [...drawn[0]!.querySelectorAll('a')].find((one) => words(one) === 'Run 0')!
      expect(words(link.parentElement!.lastElementChild)).toBe('0.02 USD')
    }
  })

  // Fails without: a no-break space before UTC and before the dot; a narrow line could begin with either.
  it('keeps UTC and the dot before a reason on the line of the hour', () => {
    const { rows, cards } = draw({ flows: [triggersFlowOf({ last: lastOf({ status: 'refused', failure: 'budget' }) })] })

    for (const drawn of [rows, cards]) {
      const link = [...drawn[0]!.querySelectorAll('a')].find((one) => /^Run \d+$/.test(words(one)))!
      expect(link.parentElement!.children[2]!.textContent).toBe('13 Dec, 10:42 UTC · its budget was spent')
    }
  })

  // Fails without: a name and a source that break anywhere, in a table's cell and in a card; one long word would
  // widen the page.
  it('holds a name of 80 signs and a source of 64, each whole in a box that breaks it', () => {
    const name = 'n'.repeat(80)
    const source = 's'.repeat(64)
    const { rows, cards } = draw({ flows: [triggersFlowOf({ name, listener: triggerListenerOf({ source }) })] })

    for (const row of [rows[0]!, cards[0]!]) {
      for (const [is, held] of [[row.querySelector('a')!, name], [row.querySelector('code')!, source]] as const) {
        expect(words(is)).toBe(held)
        expect(is.closest('[class*="[overflow-wrap:anywhere]"]')).not.toBeNull()
        expect(is.closest('.whitespace-nowrap')).toBeNull()
      }
    }
  })
})

describe('TriggersOfFlows: what may be done', () => {
  // Fails without: the buttons of each mode with their names, and the one filled while the trigger watches.
  it('has the buttons of each mode, named by the flow, with "Turn on" filled where the trigger watches', () => {
    const { rows, cards } = draw()
    const said = (row: Element) => buttonsOf(row).map((button) => [words(button), button.getAttribute('aria-label'), button.classList.contains('primary-action')])

    for (const drawn of [rows, cards]) {
      expect(drawn.map(said)).toEqual([
        [],
        [['Turn on', 'Turn on the trigger of Order follow-up', true], ['Turn off', 'Turn off the trigger of Order follow-up', false]],
        [['Watch only', 'Have the trigger of Paid order, thanks watch only', false], ['Turn off', 'Turn off the trigger of Paid order, thanks', false]],
        [['Watch only', 'Have the trigger of Paid, thanks watch only', false], ['Turn off', 'Turn off the trigger of Paid, thanks', false]],
        [['Watch only', 'Have the trigger of Stock alert watch only', false], ['Turn on', 'Turn on the trigger of Stock alert', false]],
      ])
    }
  })

  // Fails without: the queue's sentence handed on to the buttons; the one filled would be a press that starts nothing.
  it('fills no button while the queue cannot play a run', () => {
    const { root } = draw({ queue: NO_TRIGGER_QUEUE })

    expect(buttonsOf(root)).toHaveLength(16)
    expect(root.querySelectorAll('.primary-action')).toHaveLength(0)
  })

  // Fails without: `set` with the flow's slug and the mode of the button, from a row and from a card.
  it('sends the slug and the mode of the button pressed', () => {
    const { rows, cards, sent } = draw()
    const pressed = [['order-follow-up', 'on'], ['order-follow-up', 'off'], ['stock-alert', 'trial'], ['stock-alert', 'on']]

    for (const drawn of [rows, cards]) {
      [1, 4].flatMap((at) => buttonsOf(drawn[at]!)).forEach((button) => button.click())
    }
    expect(sent).toEqual([...pressed, ...pressed])
  })

  // Fails without: no action for one who may not set a trigger.
  it('has no button and no menu for one who may not set a trigger', () => {
    const { root } = draw({ may: false })

    expect(root.querySelectorAll('button')).toHaveLength(0)
    expect(words(root.querySelector('tbody a[aria-label]'))).toBe('Open the flow')
  })

  // Fails without: the hold of a press while a write is on its way, and what says it of each button.
  it('does nothing while a write is on its way, and says so of each button', async () => {
    const { root, sent } = draw({ busy: true })
    const all = [...root.querySelectorAll<HTMLElement>('button')]

    expect(all).toHaveLength(20)
    expect(all.every((button) => button.getAttribute('aria-disabled') === 'true')).toBe(true)
    all.forEach((button) => button.click())
    await nextTick()
    expect(sent).toEqual([])
    expect(menus()).toEqual([])
  })
})

describe('TriggersOfFlows: the menu of a row', () => {
  /** Presses a row's "⋯" as a person does, with the focus on it. */
  async function open(row: Element): Promise<HTMLElement> {
    const button = dots(row)[0]!
    button.focus()
    button.click()
    await nextTick()

    return button
  }

  // Fails without: the menu named by the flow, with the row's own words, and what tells the page that one is open.
  it('holds what the buttons do, named by the flow, and tells the page that it is open', async () => {
    const { rows, cards, list } = draw()
    expect(rows.map((row) => dots(row).map((one) => one.getAttribute('aria-label')))).toEqual([
      [], ['Actions for the trigger of Order follow-up'], ['Actions for the trigger of Paid order, thanks'], ['Actions for the trigger of Paid, thanks'], ['Actions for the trigger of Stock alert'],
    ])
    expect(cards.flatMap(dots)).toEqual([])
    expect(list().isOpen).toBe(false)

    const button = await open(rows[2]!)
    expect(menus().map((one) => one.getAttribute('aria-label'))).toEqual(['Actions for the trigger of Paid order, thanks'])
    expect(entries().map(words)).toEqual(['Watch only', 'Turn off'])
    expect(button.getAttribute('aria-expanded')).toBe('true')
    expect(list().isOpen).toBe(true)
  })

  // Fails without: the button's element, its classes in their order, its attributes and its icon, closed and open.
  it("draws the menu's button the same, closed and open", async () => {
    const { rows } = draw()
    const button = dots(rows[2]!)[0]!

    const closed = '<button type="button" aria-label="Actions for the trigger of Paid order, thanks" aria-haspopup="menu" aria-expanded="false" class="cursor-pointer border border-solid border-line-strong bg-surface font-medium text-ink h-8 w-8 rounded-lg px-0 @min-[1100px]/triggers:hidden"><span aria-hidden="true" class="text-lg leading-none">⋯</span></button>'

    expect(button.outerHTML).toBe(closed)
    await open(rows[2]!)
    expect(button.outerHTML).toBe(closed.replace('aria-expanded="false"', 'aria-expanded="true"'))
  })

  // Fails without: the same `set` from the menu, closed and with the focus on its button.
  it('sends what the buttons send, closed and with the focus on its button', async () => {
    const { rows, sent, list } = draw()

    for (const at of [0, 1]) {
      const button = await open(rows[2]!)
      entries()[at]!.click()
      await nextTick()
      expect(menus()).toEqual([])
      expect(document.activeElement).toBe(button)
    }
    expect(sent).toEqual([['paid-order-thanks', 'trial'], ['paid-order-thanks', 'off']])
    expect(list().isOpen).toBe(false)
  })

  // Fails without: the menu told which button opened it, whose press is not outside it; a second press would open it
  // again. And the button that says whether its menu is open.
  it('closes at a second press of its button, which says so', async () => {
    const { rows } = draw()
    const button = dots(rows[1]!)[0]!
    expect(button.getAttribute('aria-expanded')).toBe('false')

    for (const is of ['true', 'false']) {
      button.dispatchEvent(new Event('pointerdown', { bubbles: true }))
      await open(rows[1]!)
      expect(button.getAttribute('aria-expanded')).toBe(is)
      expect(menus()).toHaveLength(is === 'true' ? 1 : 0)
    }
  })

  // Fails without: the focus given back by Escape.
  it('closes on Escape and gives the focus back to its button', async () => {
    const { rows, sent } = draw()
    const button = await open(rows[1]!)
    expect(document.activeElement).toBe(entries()[0])

    document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
    await nextTick()
    expect(menus()).toEqual([])
    expect(document.activeElement).toBe(button)
    expect(sent).toEqual([])
  })

  // Fails without: the menu closed with the row it is of; it would be left over a trigger that is not there,
  // and the focus nowhere.
  it('closes when its flow leaves the list, with the focus on the list', async () => {
    const { root, rows, props } = draw()
    await open(rows[1]!)
    props.flows = FLOWS.filter((flow) => flow.slug !== 'order-follow-up')
    await nextTick()
    await nextTick()

    expect(menus()).toEqual([])
    expect(document.activeElement).toBe(root.querySelector('section'))
  })

  // Fails without: the row's actions compared with those of the opening; the item under the focus would be another act,
  // or gone, and with it Escape.
  it('closes when its row can do other things than when it opened, with the focus on its button', async () => {
    const { rows, props } = draw()
    const button = await open(rows[1]!)
    const again = (mode: 'trial' | 'on') => FLOWS.map((flow) => (flow.slug === 'order-follow-up' ? { ...flow, listener: { ...flow.listener, mode } } : flow))
    props.flows = again('trial')
    await nextTick()
    await nextTick()
    expect(entries().map(words)).toEqual(['Turn on', 'Turn off'])

    props.flows = again('on')
    await nextTick()
    await nextTick()
    expect(menus()).toEqual([])
    expect(document.activeElement).toBe(button)
  })
})

describe('TriggersOfFlows: the focus', () => {

  // Fails without: the first button of the row, the link of a row with none, and false for a flow that is not listed.
  it("goes to the first button of a trigger's row, to its link where it has none, and nowhere for a flow that is not there", () => {
    const { list } = draw()

    expect(list().focusTrigger('stock-alert')).toBe(true)
    expect(focusedLabel()).toBe('Have the trigger of Stock alert watch only')
    expect(list().focusTrigger('invoice-reminder')).toBe(true)
    expect(words(document.activeElement)).toBe('Invoice reminder')
    expect(list().focusTrigger('gone')).toBe(false)
  })

  // Fails without: each button tried in turn: the width hides the row's own, then the whole table.
  it("goes to the menu's button where the row's take none, and to the card where the table takes none", () => {
    const { list, rows, cards } = draw()
    const shut = (all: HTMLElement[]) => all.forEach((button) => ((button as HTMLButtonElement).disabled = true))

    rows.forEach((row) => shut(buttonsOf(row)))
    expect(list().focusTrigger('stock-alert')).toBe(true)
    expect(focusedLabel()).toBe('Actions for the trigger of Stock alert')

    const held = document.activeElement as HTMLElement
    held.blur()
    rows.forEach((row) => shut(dots(row)))
    expect(list().focusTrigger('stock-alert')).toBe(true)
    expect(cards[4]!.contains(document.activeElement)).toBe(true)
  })

  // Fails without: the link in the place of a button, the card asked where the table takes none, and the answer that
  // there is no row.
  it("goes to the flow's name in its row where no button is to have it", () => {
    const { list, rows, cards } = draw()
    const inTable = rows[4]!.querySelector('a')!

    expect(list().focusFlow('stock-alert')).toBe(true)
    expect(document.activeElement).toBe(inTable)
    inTable.blur()
    inTable.removeAttribute('href')
    expect(list().focusFlow('stock-alert')).toBe(true)
    expect(document.activeElement).toBe(cards[4]!.querySelector('a'))
    expect(list().focusFlow('gone')).toBe(false)
  })

  // Fails without: a button kept by its mode; by its place, "Turn on" would turn into "Turn off" under the finger.
  it('stays on the same act when a read changes the mode of its trigger', async () => {
    const { rows, cards, props } = draw()
    const modes = (mode: 'trial' | 'off') => FLOWS.map((flow) => (flow.slug === 'stock-alert' ? { ...flow, listener: { ...flow.listener, mode } } : flow))

    for (const drawn of [rows, cards]) {
      buttonsOf(drawn[4]!)[1]!.focus()
      expect(focusedLabel()).toBe('Turn on the trigger of Stock alert')
      props.flows = modes('trial')
      await nextTick()
      expect(buttonsOf(drawn[4]!).map(words)).toEqual(['Turn on', 'Turn off'])
      expect(focusedLabel()).toBe('Turn on the trigger of Stock alert')
      props.flows = modes('off')
      await nextTick()
    }
  })

  // Fails without: a row and a card kept by their flow; by their place, the focus would be on another flow's button.
  it('stays with its flow when a read brings another that stands before it', async () => {
    for (const at of ['tbody tr', 'ul > li']) {
      unmount()
      const { root, props } = draw()
      buttonsOf(root.querySelectorAll(at)[1]!)[0]!.focus()
      props.flows = [triggersFlowOf({ slug: 'archive', name: 'Archive' }), ...FLOWS]
      await nextTick()

      expect(focusedLabel()).toBe('Turn on the trigger of Order follow-up')
      expect(document.activeElement).toBe(buttonsOf(root.querySelectorAll(at)[2]!)[0])
    }
  })

  // Fails without: the list as what takes the focus, and whether it has it.
  it('goes to the list itself when it is asked to, and tells that it is there', () => {
    const { list, root } = draw()

    expect(list().holdsFocus()).toBe(false)
    list().focusList()
    expect(document.activeElement).toBe(root.querySelector('section[aria-label="The triggers"]'))
    expect(list().holdsFocus()).toBe(true)
  })
})

describe('a mail trigger in the list', () => {
  const mail = triggersFlowOf({ slug: 'support-mail', name: 'Support mail', listener: triggerMailListenerOf(), last: null, day: none })

  // Fails without: the mail's word in KINDS of the page.
  it("draws a mail trigger's row with its kind and the mailbox", () => {
    const { rows } = draw({ flows: [mail] })

    expect(pieces(rows[0]!.children[1]!)).toBe('Mail support 1 condition')
  })

  // Fails without: the note of the list left out of a mail trigger's row.
  it("fills a mail trigger's Turn on though the list has a note", () => {
    const { rows } = draw({ flows: [mail, triggersFlowOf()], queue: NO_TRIGGER_QUEUE })
    const filled = rows.map((row) => row.querySelector('button')!.classList.contains('primary-action'))

    expect(filled).toEqual([true, false])
  })
})
