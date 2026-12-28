import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref, shallowRef } from 'vue'
import TimesOfFlows from './TimesOfFlows.vue'
import { labelsOf, rowsOf } from '../schedules/page'
import type { ScheduleEntry, ScheduleLast, SchedulesFlow } from '../types'
import { menus, entries, focusedLabel } from './testing'
import { mountsApps, LinkStub } from '../testing'

const SLEEPS = 'Version 3 of this flow does not start at a schedule trigger, so this time starts nothing.'
const MISSED = 'A time came and started no run: 12 Dec 2026, 17:45.'
const FAULT = 'This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or switch it off.'

const last = (id: number, at: string, change: Partial<ScheduleLast> = {}): ScheduleLast => ({
  id, status: 'done', failure: null, expired: false, at, cost_usd: null, called_model: false, ...change,
})
const time = (name: string, cron: string, words: string | null, timezone: string, change: Partial<ScheduleEntry> = {}): ScheduleEntry => ({
  name, cron, words, timezone, on: true, last: null, next: null, fault: null, input: {}, missed: null, ...change,
})
const flow = (slug: string, name: string, schedules: ScheduleEntry[], change: Partial<SchedulesFlow> = {}): SchedulesFlow => ({
  slug, name, active: 3, kind: 'trigger.schedule', asleep: null, stamp: 'a', schedules, ...change,
})

/** The flows of the approved mockup X1, in the order of their ids. */
const FLOWS = [
  flow('daily-news', 'Daily news', [
    time('month-end', '0 7 1 * *', 'On day 1 of the month at 07:00', 'Europe/Vilnius', {
      on: false, last: last(1987, '2026-12-01T07:00:00+02:00', { status: 'refused', failure: 'budget' }),
    }),
    time('morning', '0 7 * * *', 'Every day at 07:00', 'Europe/Vilnius', {
      next: '2026-12-13T07:00:00+02:00', last: last(2061, '2026-12-12T07:00:00+02:00', { cost_usd: '0.06', called_model: true }),
    }),
  ]),
  flow('weekly-summary', 'Weekly summary', [
    time('monday-morning', '0 8 * * 1', 'Every Monday at 08:00', 'Europe/Vilnius', {
      next: '2026-12-14T08:00:00+02:00', last: last(2031, '2026-12-07T08:00:00+02:00', { status: 'failed' }),
    }),
  ]),
  flow('old-report', 'Old report', [time('nightly', '0 2 * * *', 'Every day at 02:00', 'UTC')], { kind: 'trigger.manual', asleep: SLEEPS }),
  flow('request-sorter', 'Request sorter', [
    time('poll', '*/15 * * * *', 'Every 15 minutes', 'UTC', {
      next: '2026-12-12T18:15:00+00:00', missed: '2026-12-12T17:45:00+00:00', last: last(2064, '2026-12-12T18:00:00+00:00', { cost_usd: '0.01', called_model: true }),
    }),
  ]),
]

const { mount } = mountsApps()

/** The list as a table and as cards, both drawn and one hidden by the width, with the events it sent. */
function draw(flows: SchedulesFlow[], { may = false, busy = false, plays = true, sending = () => {} }: { may?: boolean; busy?: boolean; plays?: boolean; sending?: () => void } = {}) {
  const sent: string[][] = []
  const send = (what: string) => (...of: string[]) => {
    sending()
    sent.push([what, ...of])
  }
  const held = shallowRef(flows)
  const list = ref<InstanceType<typeof TimesOfFlows> | null>(null)
  const { root } = mount({
    render: () =>
      h(TimesOfFlows, {
        ref: list,
        rows: rowsOf(held.value, plays), labels: labelsOf(held.value), may, busy, plays,
        onEdit: send('edit'), onSwitch: send('switch'), onRemove: send('remove'),
      }),
  }, { before: (app) => app.component('RouterLink', LinkStub) })

  /** Draws the list again with other flows, as a new read does. */
  const redraw = (of: SchedulesFlow[]): Promise<void> => {
    held.value = of

    return nextTick()
  }

  return { root, sent, redraw, list: () => list.value!, rows: [...root.querySelectorAll('tbody tr')], cards: [...root.querySelectorAll('ul > li')] }
}

/** The words as they are read: each piece of text apart from the next, whatever box holds it. */
function spacedWords(of: Element | null | undefined): string {
  const pieces = (node: Node): string[] => (node instanceof Text ? [node.data] : [...node.childNodes].flatMap(pieces))

  return (of ? pieces(of) : [])
    .map((piece) => piece.replace(/\s+/g, ' ').trim())
    .filter((piece) => piece !== '')
    .join(' ')
}

const cells = (row: Element) => [...row.querySelectorAll('td')].map(spacedWords)
const linksOf = (of: Element) => [...of.querySelectorAll('a')].map((link) => [spacedWords(link), link.getAttribute('href')])

describe("TimesOfFlows: the mockup's five rows", () => {
  it('is a table with its caption and the five headers, in the order of the page', () => {
    const { root, rows } = draw(FLOWS)

    expect(spacedWords(root.querySelector('table caption'))).toBe('Times of every flow, the soonest first')
    expect([...root.querySelectorAll('th[scope="col"]')].map(spacedWords)).toEqual(['Flow', 'Time', 'When', 'Next', 'Last run', 'Actions'])
    expect(rows.map((row) => cells(row).slice(0, 5))).toEqual([
      ['Request sorter', 'poll On', `Every 15 minutes UTC · */15 * * * * ${MISSED}`, '12 Dec 2026, 18:15', 'Run 2064 Done 12 Dec, 18:00 · 0.01 USD'],
      ['Daily news', 'morning On', 'Every day at 07:00 Europe/Vilnius · 0 7 * * *', '13 Dec 2026, 07:00', 'Run 2061 Done 12 Dec, 07:00 · 0.06 USD'],
      ['Weekly summary', 'monday-morning On', 'Every Monday at 08:00 Europe/Vilnius · 0 8 * * 1', '14 Dec 2026, 08:00', 'Run 2031 Failed 7 Dec, 08:00'],
      ['Daily news', 'month-end Off', 'On day 1 of the month at 07:00 Europe/Vilnius · 0 7 1 * *', 'None while it is off', 'Run 1987 Refused 1 Dec, 07:00 · its budget was spent'],
      ['Old report', 'nightly Asleep', `Every day at 02:00 UTC · 0 2 * * * ${SLEEPS}`, 'None while it is asleep', 'No run yet'],
    ])
  })

  // Fails without: the cards drawn from the same rows as the table.
  it('is a card for each time where the window is narrow, in the same order and with the same words', () => {
    const { root, cards } = draw(FLOWS)

    // One width of the list itself shows the one and hides the other.
    const list = root.querySelector('ul')!
    const box = root.querySelector('table')!.parentElement!
    const width = /(?:^| )(@min-\[\d+px\]\/times):hidden(?: |$)/.exec(list.className)?.[1]
    expect(width).toBeDefined()
    expect([...box.classList]).toEqual(expect.arrayContaining(['hidden', `${width}:block`]))
    expect(list.parentElement?.classList.contains('@container/times')).toBe(true)
    expect(list.getAttribute('aria-label')).toBe('Times of every flow, the soonest first')
    expect(cards.map(spacedWords)).toEqual([
      `Request sorter poll On Every 15 minutes UTC · */15 * * * * ${MISSED} Next: 12 Dec 2026, 18:15 Last: Run 2064 Done 12 Dec, 18:00 · 0.01 USD`,
      'Daily news morning On Every day at 07:00 Europe/Vilnius · 0 7 * * * Next: 13 Dec 2026, 07:00 Last: Run 2061 Done 12 Dec, 07:00 · 0.06 USD',
      'Weekly summary monday-morning On Every Monday at 08:00 Europe/Vilnius · 0 8 * * 1 Next: 14 Dec 2026, 08:00 Last: Run 2031 Failed 7 Dec, 08:00',
      'Daily news month-end Off On day 1 of the month at 07:00 Europe/Vilnius · 0 7 1 * * Next: None while it is off Last: Run 1987 Refused 1 Dec, 07:00 · its budget was spent',
      `Old report nightly Asleep Every day at 02:00 UTC · 0 2 * * * ${SLEEPS} Next: None while it is asleep Last: No run yet Open the flow`,
    ])
  })

  it("leads to the flow's page and to the last run", () => {
    const { rows, cards } = draw(FLOWS)

    for (const row of [rows[1]!, cards[1]!]) {
      expect(linksOf(row)).toEqual([['Daily news', '/flows/daily-news/versions'], ['Run 2061', '/runs/2061']])
    }
  })
})

describe('TimesOfFlows: what a row says besides', () => {
  it("says the server's fault, marked as a warning, and beside it only that there is no next time", () => {
    const { rows, cards } = draw([flow('weekly-summary', 'Weekly summary', [time('quarter', '0 8 1 1 *', null, 'Mars/Olympus', { fault: FAULT })])])

    // An expression with no words stands in their place, once.
    expect(cells(rows[0]!).slice(2, 4)).toEqual([`0 8 1 1 * Mars/Olympus ${FAULT}`, 'None'])
    for (const row of [rows[0]!, cards[0]!]) {
      const note = [...row.querySelectorAll('.text-warn-ink')].find((one) => spacedWords(one) === FAULT)
      expect(note?.querySelector('svg[aria-hidden="true"]')).not.toBeNull()
    }
  })

  // Fails without: the joined signs of the code face held off; `*/15` or a name with `--` would not be drawn as it is typed.
  it('draws a name and an expression sign by sign, as they are typed', () => {
    const { rows, cards } = draw([flow('a', 'A', [time('a--b', '*/15 * * * *', 'Every 15 minutes', 'UTC', { on: false }), time('c->d', '*/7 * * * *', null, 'UTC', { on: false })])])
    const typed = (of: Element) => [...of.querySelectorAll('.font-mono')].map((one) => [one.textContent, one.classList.contains('[font-variant-ligatures:none]')])

    for (const drawn of [rows, cards]) {
      expect(drawn.flatMap(typed)).toEqual([['a--b', true], ['*/15 * * * *', true], ['c->d', true], ['*/7 * * * *', true]])
    }
  })

  // Fails without: `plays` handed on to the words of the next time.
  it('tells a time that never comes from one the queue keeps from running', () => {
    const never = [flow('a', 'A', [time('never', '0 0 30 2 *', null, 'UTC')])]

    expect(cells(draw(never).rows[0]!)[3]).toBe('This time never comes, so it never runs.')
    expect(cells(draw(never, { plays: false }).rows[0]!)[3]).toBe('None while the times cannot run')
  })

  // Fails without: the cost said only when it is money; a run being played would end in a dot and nothing.
  it('says the cost of a last run only when it is known money', () => {
    const { rows } = draw([
      flow('a', 'A', [
        time('free', '0 1 * * *', null, 'UTC', { next: '2026-12-13T01:00:00+00:00', last: last(1, '2026-12-12T01:00:00+00:00') }),
        time('playing', '0 2 * * *', null, 'UTC', { next: '2026-12-13T02:00:00+00:00', last: last(2, '2026-12-12T02:00:00+00:00', { status: 'running' }) }),
      ]),
    ])

    expect(rows.map((row) => cells(row)[4])).toEqual(['Run 1 Done 12 Dec, 01:00', 'Run 2 Running 12 Dec, 02:00'])
  })

  // Fails without: the reason after the date, before the cost, and none of a run that reads expired.
  it('says why a last run failed or was refused after its date, and not beside its mark', () => {
    const ended = (name: string, change: Partial<ScheduleLast>) => time(name, '0 1 * * *', null, 'UTC', { on: false, last: last(1, '2026-12-12T01:00:00+00:00', change) })
    const { rows, cards } = draw([
      flow('a', 'A', [
        ended('a', { status: 'failed', failure: 'provider', cost_usd: '0.02', called_model: true }),
        ended('b', { status: 'refused', failure: 'overlap' }),
        ended('c', { status: 'failed', failure: 'expired', expired: true }),
      ]),
    ])
    const said = ["Run 1 Failed 12 Dec, 01:00 · the model's provider · 0.02 USD", 'Run 1 Refused 12 Dec, 01:00 · the run before it had not ended', 'Run 1 Expired 12 Dec, 01:00']

    expect(rows.map((row) => cells(row)[4])).toEqual(said)
    cards.forEach((card, at) => expect(spacedWords(card)).toContain(`Last: ${said[at]}`))
  })

  // Fails without: a failed run's reason in the failing ink, as every list has it; a refused one's is not.
  it("draws a failed run's reason in the failing ink, and a refused one's as the rest", () => {
    const ended = (status: string, failure: string) => time(status, '0 1 * * *', null, 'UTC', { on: false, last: last(1, '2026-12-12T01:00:00+00:00', { status, failure }) })
    const { rows, cards } = draw([flow('a', 'A', [ended('failed', 'provider'), ended('refused', 'budget')])])

    for (const [failed, refused] of [rows, cards]) {
      expect([...failed!.querySelectorAll('.text-fail-ink')].map(spacedWords)).toEqual(["the model's provider"])
      expect(refused!.querySelectorAll('.text-fail-ink')).toHaveLength(0)
    }
  })

  // Fails without: the count in the key of a name that is there twice; a row that moves would leave one of them drawn twice.
  it('draws each of two times of one flow that hold the same name, also when another time changes its place', async () => {
    const twice = [time('', '0 2 * * *', null, 'UTC', { next: '2026-12-13T02:00:00+00:00' }), time('', '0 3 * * *', null, 'UTC', { next: '2026-12-13T03:00:00+00:00' })]
    const other = (next: string) => time('other', '0 1,4 * * *', null, 'UTC', { next })
    const expressions = (root: HTMLElement, row: string) => [...root.querySelectorAll(row)].map((one) => one.querySelector('.font-mono.font-semibold')?.textContent)

    const { root, redraw } = draw([flow('a', 'A', [other('2026-12-13T01:00:00+00:00'), ...twice])])
    expect(expressions(root, 'tbody tr')).toEqual(['0 1,4 * * *', '0 2 * * *', '0 3 * * *'])

    await redraw([flow('a', 'A', [other('2026-12-13T04:00:00+00:00'), ...twice])])
    for (const row of ['tbody tr', 'ul > li']) {
      expect(expressions(root, row)).toEqual(['0 2 * * *', '0 3 * * *', '0 1,4 * * *'])
    }
  })
})

describe('TimesOfFlows: what may be done', () => {
  it('has no button for one who may not set times, and for an asleep time only the way to its flow', () => {
    for (const may of [false, true]) {
      const { root, rows, cards } = draw(FLOWS, { may })

      expect(root.querySelectorAll('button')).toHaveLength(may ? 4 * (3 + 1 + 3) : 0)
      for (const row of [rows[4]!, cards[4]!]) {
        expect(row.querySelectorAll('button')).toHaveLength(0)
        const open = [...row.querySelectorAll('a')].find((link) => spacedWords(link) === 'Open the flow')
        expect([open?.getAttribute('href'), open?.getAttribute('aria-label')]).toEqual(['/flows/old-report/versions', 'Open the flow Old report'])
      }
    }
  })

  // Fails without: the flow in a button's name; two flows may hold a time of one name.
  it("names each button by its time and its flow, after the flow page's words, and sends the flow and the time", () => {
    const { rows, cards, sent } = draw(FLOWS, { may: true })

    for (const row of [rows[3]!, cards[3]!]) {
      const buttons = [...row.querySelectorAll<HTMLElement>('button:not([aria-haspopup])')]
      expect(buttons.map(spacedWords)).toEqual(['Edit', 'Switch on', 'Delete'])
      expect(buttons.map((button) => button.getAttribute('aria-label'))).toEqual([
        'Edit the time month-end of Daily news', 'Switch on the time month-end of Daily news', 'Delete the time month-end of Daily news',
      ])
      buttons.forEach((button) => button.click())
    }
    const once = [['edit', 'daily-news', 'month-end'], ['switch', 'daily-news', 'month-end'], ['remove', 'daily-news', 'month-end']]
    expect(sent).toEqual([...once, ...once])
  })

  it('says while a write is on its way that no button does anything', () => {
    const buttons = [...draw(FLOWS, { may: true, busy: true }).rows[0]!.querySelectorAll('button')]

    expect(buttons.map((button) => button.getAttribute('aria-disabled'))).toEqual(['true', 'true', 'true', 'true'])
  })
})

describe('TimesOfFlows: the menu of a row', () => {
  const MORNING = 'Actions for the time morning of Daily news'
  const dots = (root: Element) => [...root.querySelectorAll<HTMLElement>('button[aria-haspopup="menu"]')]
  const dotsOf = (root: Element, name: string) => dots(root).find((one) => one.getAttribute('aria-label') === name)!
  const type = (key: string) => document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))

  /** Presses a row's button as a person does, with the focus on it. */
  async function open(root: Element, name: string): Promise<HTMLElement> {
    const button = dotsOf(root, name)
    button.focus()
    button.click()
    await nextTick()

    return button
  }

  it('is behind one button in the table, named by the time and its flow, and in no card and no row with nothing to do', () => {
    const { root, cards } = draw(FLOWS, { may: true })

    expect(dots(root).map((one) => one.getAttribute('aria-label'))).toEqual([
      'Actions for the time poll of Request sorter', MORNING, 'Actions for the time monday-morning of Weekly summary', 'Actions for the time month-end of Daily news',
    ])
    expect(dots(root).map((one) => one.getAttribute('aria-expanded'))).toEqual(['false', 'false', 'false', 'false'])
    expect(cards.flatMap(dots)).toEqual([])
    expect(menus()).toEqual([])
  })

  // Fails without: the button's element, its classes in their order, its attributes and its icon, closed and open.
  it("draws the menu's button the same, closed and open", async () => {
    const { root } = draw(FLOWS, { may: true })
    const button = dotsOf(root, MORNING)

    const closed = '<button type="button" aria-label="Actions for the time morning of Daily news" aria-haspopup="menu" aria-expanded="false" class="cursor-pointer border border-solid border-line-strong bg-surface font-medium text-ink h-8 w-8 rounded-lg px-0 @min-[1100px]/times:hidden"><span aria-hidden="true" class="text-lg leading-none">⋯</span></button>'

    expect(button.outerHTML).toBe(closed)
    await open(root, MORNING)
    expect(button.outerHTML).toBe(closed.replace('aria-expanded="false"', 'aria-expanded="true"'))
  })

  it('holds what the buttons do, and says of its button that it is open', async () => {
    const { root } = draw(FLOWS, { may: true })
    const button = await open(root, MORNING)

    expect(menus().map((one) => one.getAttribute('aria-label'))).toEqual([MORNING])
    expect(entries().map(spacedWords)).toEqual(['Edit', 'Switch off', 'Delete'])
    expect(button.getAttribute('aria-expanded')).toBe('true')
    await open(root, 'Actions for the time month-end of Daily news')
    expect(entries().map(spacedWords)).toEqual(['Edit', 'Switch on', 'Delete'])
    expect(button.getAttribute('aria-expanded')).toBe('false')
  })

  // Fails without: the focus given to the button before the act is sent; a dialog closed again would have nothing to give it back to.
  it('sends the flow and the time, closed and with the focus on its button', async () => {
    const { root, sent } = draw(FLOWS, { may: true, sending: () => focused.push(document.activeElement) })
    const focused: (Element | null)[] = []

    for (const at of [0, 1, 2]) {
      await open(root, MORNING)
      entries()[at]!.click()
      await nextTick()
      expect(menus()).toEqual([])
    }
    expect(sent).toEqual([['edit', 'daily-news', 'morning'], ['switch', 'daily-news', 'morning'], ['remove', 'daily-news', 'morning']])
    expect(focused).toEqual(Array(3).fill(dotsOf(root, MORNING)))
  })

  it.each(['Escape', 'Tab'])('closes on %s and gives the focus back to its button', async (key) => {
    const { root, sent } = draw(FLOWS, { may: true })
    const button = await open(root, MORNING)
    expect(document.activeElement).toBe(entries()[0])

    type(key)
    await nextTick()
    expect(menus()).toEqual([])
    expect(document.activeElement).toBe(button)
    expect(sent).toEqual([])
  })

  it('closes when its button is pressed again, and when the window changes its width', async () => {
    const { root } = draw(FLOWS, { may: true })

    for (const close of [() => dotsOf(root, MORNING).click(), () => window.dispatchEvent(new Event('resize'))]) {
      const button = await open(root, MORNING)
      expect(menus()).toHaveLength(1)
      close()
      await nextTick()
      expect(menus()).toEqual([])
      expect(document.activeElement).toBe(button)
    }
  })

  it('does not open while a write is on its way', async () => {
    const { root } = draw(FLOWS, { may: true, busy: true })
    await open(root, MORNING)

    expect(menus()).toEqual([])
  })

  // Fails without: the look at the row after a read; the menu would be left over a time that is not there, and the focus nowhere.
  it.each([
    ['is gone', FLOWS.slice(1)],
    ['fell asleep', [{ ...FLOWS[0]!, asleep: SLEEPS }, ...FLOWS.slice(1)]],
  ])('closes when a read comes in which its time %s, with the focus in the list', async (_, read) => {
    const { root, redraw } = draw(FLOWS, { may: true })
    await open(root, MORNING)
    await redraw(read)
    await nextTick()

    expect(menus()).toEqual([])
    expect(document.activeElement).toBe(root.querySelector('section'))
  })

  describe('when what it stands by moves', () => {
    const watched = new Set<Element>()
    let resized = (): void => {}

    beforeEach(() => {
      vi.stubGlobal('ResizeObserver', class {
        constructor(heard: () => void) {
          resized = heard
        }

        observe(of: Element): void {
          watched.add(of)
        }

        disconnect(): void {
          watched.clear()
        }
      })
    })

    afterEach(() => void vi.unstubAllGlobals())

    /** Puts a button in the window, as if the page were scrolled `scrolled` px. */
    function put(button: HTMLElement, { right = 950, top = 300, scrolled = 0 }): void {
      button.getBoundingClientRect = () => new DOMRect(right - 32, top, 32, 32)
      vi.stubGlobal('scrollY', scrolled)
    }

    // Fails without: the button's place in the page compared when the list, or what holds it, changes its size; the menu would stand by another time.
    it.each([
      ['down, as when a line comes above the list', { top: 340 }],
      ['to the side, as when the list is narrower', { right: 935 }],
    ])('closes when its button goes %s, with the focus on the button', async (_, to) => {
      const { root } = draw(FLOWS, { may: true })
      const button = dotsOf(root, MORNING)
      put(button, {})
      await open(root, MORNING)
      const list = root.querySelector('section')!
      expect([...watched]).toEqual([list, list.parentElement])

      resized()
      await nextTick()
      expect(menus()).toHaveLength(1)

      put(button, to)
      resized()
      await nextTick()
      expect(menus()).toEqual([])
      expect(document.activeElement).toBe(button)
      expect([...watched]).toEqual([])
    })

    it('closes when a read moves its button', async () => {
      const { root, redraw } = draw(FLOWS, { may: true })
      const button = dotsOf(root, MORNING)
      put(button, {})
      await open(root, MORNING)
      put(button, { top: 363 })
      await redraw([...FLOWS])
      await nextTick()

      expect(menus()).toEqual([])
      expect(document.activeElement).toBe(button)
    })

    it('stays when the page is only scrolled', async () => {
      const { root } = draw(FLOWS, { may: true })
      const button = dotsOf(root, MORNING)
      put(button, {})
      await open(root, MORNING)
      put(button, { top: 200, scrolled: 100 })
      resized()
      await nextTick()

      expect(menus()).toHaveLength(1)
    })
  })

  it('stays over a read that leaves its row where it was, and says what the time became', async () => {
    const { root, redraw } = draw(FLOWS, { may: true })
    await open(root, 'Actions for the time month-end of Daily news')
    await redraw(FLOWS.map((one) => ({ ...one, schedules: one.schedules.map((entry) => ({ ...entry, on: true })) })))

    expect(entries().map(spacedWords)).toEqual(['Edit', 'Switch off', 'Delete'])
    expect(entries()).toContain(document.activeElement)
  })
})

describe('TimesOfFlows: the focus', () => {

  it("goes to the first button of a time's row, to the link of a time that has no button, and nowhere for a time that is not there", () => {
    const { list, root } = draw(FLOWS, { may: true })

    expect(list().focusTime('daily-news', 'morning')).toBe(true)
    expect(focusedLabel()).toBe('Edit the time morning of Daily news')
    expect(list().focusTime('old-report', 'nightly')).toBe(true)
    expect(document.activeElement?.getAttribute('href')).toBe('/flows/old-report/versions')
    expect(list().focusTime('old-report', 'morning')).toBe(false)
    expect(root.contains(document.activeElement)).toBe(true)
  })

  // Fails without: every button of a row tried; the table's narrower drawing hides the three and shows the one of the menu.
  it("goes to the button of a row's menu where the others take none", () => {
    const { list, rows } = draw(FLOWS, { may: true })
    rows.forEach((row) => row.querySelectorAll<HTMLButtonElement>('button:not([aria-haspopup])').forEach((button) => (button.disabled = true)))

    expect(list().focusTime('daily-news', 'morning')).toBe(true)
    expect(focusedLabel()).toBe('Actions for the time morning of Daily news')
  })

  // Fails without: the next of the two tried when the first takes no focus; a narrow window hides the table.
  it('goes to the card where the table takes none', () => {
    const { list, rows, cards } = draw(FLOWS, { may: true })
    rows.forEach((row) => row.querySelectorAll('button').forEach((button) => (button.disabled = true)))

    expect(list().focusTime('daily-news', 'morning')).toBe(true)
    expect(cards[1]!.contains(document.activeElement)).toBe(true)
  })

  it('goes to the list itself when it is asked to', () => {
    const { list, root } = draw(FLOWS)

    list().focusList()
    expect(document.activeElement).toBe(root.querySelector('section'))
  })
})
