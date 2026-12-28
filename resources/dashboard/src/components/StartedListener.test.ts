import { describe, expect, it } from 'vitest'
import { h, nextTick, reactive, ref } from 'vue'
import { eventListenerOf, flowListenerOf, goneFlowListenerOf, listenerOf, mailListenerOf } from '../listener/fixture'
import type { FlowListener } from '../types'
import StartedListener from './StartedListener.vue'
import { PlaceStub, SCHEDULE_NEVER_RAN, TRIGGER_QUEUE, mountsApps } from '../testing'
import { groupOf } from './testing'

interface Props {
  listener: FlowListener
  may: boolean
  queue: string | null
  busy?: boolean
}

const { mount } = mountsApps()

/** The listener's part in the page, with what it emits; `props` can be changed as a read of the box changes them. */
function draw(over: Partial<Props> = {}) {
  const props = reactive<Props>({ listener: listenerOf(), may: true, queue: null, ...over })
  const emitted: (string | [string, string])[] = []
  const part = ref<InstanceType<typeof StartedListener> | null>(null)
  const { root } = mount({
    render: () =>
      h(StartedListener, {
        ...props,
        ref: part,
        slug: 'order-follow-up',
        firings: props.listener.firings,
        more: props.listener.more,
        onSet: (mode: string) => emitted.push(['set', mode]),
        onMore: () => emitted.push('more'),
      }),
  }, { before: (app) => app.component('RouterLink', PlaceStub) })

  return { root, props, emitted, part }
}

const trimmedWords = (of: Element): string => (of.textContent ?? '').trim()
const buttonsOf = (root: HTMLElement): HTMLButtonElement[] => [...groupOf(root).querySelectorAll('button')]
const factsOf = (root: HTMLElement): string[][] => [...root.querySelectorAll('dl > div')].map((fact) => [...fact.children].map(trimmedWords))

/** What the mode's part says from its pill to its buttons, the words in semibold between stars; then the rows of what was recorded. */
function drawn(root: HTMLElement) {
  const [head, ...said] = [...groupOf(root).querySelectorAll('p')].filter((line) => line.querySelector('button') === null)
  const starred = (line: Element): string => {
    const copy = line.cloneNode(true) as Element
    copy.querySelectorAll('b').forEach((strong) => strong.replaceWith(`*${strong.textContent}*`))

    return trimmedWords(copy)
  }

  return { pill: trimmedWords(head!.lastElementChild!), said: said.map(starred), buttons: buttonsOf(root).map(trimmedWords), rows: root.querySelectorAll('li').length }
}

describe('StartedListener', () => {
  // Fails without: the lead, the facts, the mode's part and what was recorded.
  it('draws a watching record trigger: what it listens to, its mode with the count, its two buttons and what it recorded', () => {
    const { root } = draw()

    expect(trimmedWords(root.querySelector('p')!)).toBe("A run starts when a record of orders is created or updated, once the change is committed. Each run is queued and meets this flow's fences.")
    expect(root.querySelector('p code')?.textContent).toBe('orders')
    expect(factsOf(root)).toEqual([['Record', 'orders'], ['Events', 'created, updated'], ['Fields that may go', 'id, status, total']])
    expect([...root.querySelectorAll('dd:last-child code')].map(trimmedWords)).toEqual(['orders', 'id', 'status', 'total'])
    expect(drawn(root)).toEqual({
      pill: 'Watching only',
      said: ['It starts nothing. It records what it would have started: *4,012 runs* since 9 Dec 2026, 14:20 UTC.'],
      buttons: ['Turn on', 'Turn off'],
      rows: 5,
    })
    expect(buttonsOf(root).map((button) => [button.getAttribute('aria-label'), button.classList.contains('primary-action')])).toEqual([['Turn on the trigger', true], ['Turn off the trigger', false]])
    expect(document.getElementById(groupOf(root).getAttribute('aria-labelledby')!)?.textContent).toBe('The trigger')
  })

  // Fails without: the mode's part described by its pill, its warnings and the sentence of the mode, each only where it stands.
  it.each<[string, Partial<Props>, string[]]>([
    ['on', { listener: listenerOf({ mode: 'on' }) }, ['On', 'It starts a run for each event it listens to. Its runs are in the list of runs.']],
    ['on, on a host whose queue cannot play its runs', { listener: listenerOf({ mode: 'on' }), queue: TRIGGER_QUEUE }, ['On', TRIGGER_QUEUE]],
    [
      'watching again, on such a host',
      { listener: listenerOf({ note: { words: 'Version 4 listens to more.', names: [] } }), queue: TRIGGER_QUEUE },
      ['Watching only', 'Version 4 listens to more.', TRIGGER_QUEUE, 'It records what it would have started: 4,012 runs since 9 Dec 2026, 14:20 UTC.'],
    ],
  ])('tells one who comes to its part that it is %s', (_, props, expected) => {
    const part = groupOf(draw(props).root)

    expect(part.getAttribute('aria-describedby')?.split(' ').map((id) => trimmedWords(document.getElementById(id)!))).toEqual(expected)
  })

  // Fails without: an event's facts, which name no events.
  it("draws an event's trigger with where its fields come from", () => {
    const { root } = draw({ listener: eventListenerOf() })

    expect(factsOf(root)).toEqual([['Event', 'order-paid'], ['Fields that may go', "what the application's code answers for this event"]])
    expect(root.querySelectorAll('li')).toHaveLength(2)
  })

  // Fails without: a mail's lead and facts in the box.
  it("shows a mail trigger's mailbox and conditions", () => {
    const { root } = draw({ listener: mailListenerOf() })

    expect(trimmedWords(root.querySelector('p')!)).toBe("A run starts when the application hands over a mail for support and it meets the conditions. Each run is queued and meets this flow's fences.")
    expect(root.querySelector('p code')?.textContent).toBe('support')
    expect(factsOf(root)).toEqual([['Mailbox', 'support'], ['Only when', 'subject contains "invoice"']])
  })

  // Fails without: the kept mail drawn under its date, with its fields as one line.
  it("shows a kept mail's four fields", () => {
    const { root } = draw({ listener: mailListenerOf() })

    expect([...root.querySelectorAll('li span')].map(trimmedWords)).toEqual(['13 Dec 2026, 09:12:44 UTC'])
    expect(root.querySelector('li code')?.textContent).toBe('{ "from": "anna@example.com", "to": "support@example.com", "subject": "Invoice 1042 is wrong", "text": "Hello" }')
  })

  // Fails without: a mail's arm of the sentence of a trigger that is on.
  it('says that a mail trigger that is on starts a run for each mail', () => {
    const { root } = draw({ listener: mailListenerOf({ mode: 'on' }) })

    expect(drawn(root).said).toEqual(['It starts a run for each mail that meets its conditions. Its runs are in the list of runs.'])
    expect(root.querySelector('.text-warn-ink')).toBeNull()
  })

  // Fails without: the note of a mailbox that is gone, drawn with no way to turn the trigger on.
  it('shows the sign of a mailbox that is gone', () => {
    const gone = mailListenerOf({ fixed: true, watched: null, watched_since: null, note: { words: 'The application no longer registers support, so nothing starts this flow.', names: ['support'] } })
    const { root } = draw({ listener: gone })

    expect(drawn(root)).toEqual({ pill: 'Watching only', said: ['The application no longer registers *support*, so nothing starts this flow.'], buttons: ['Turn off'], rows: 0 })
  })

  // Fails without: the parts of the lead, the fact and the row that lead somewhere drawn as links, the flow's name in semibold and its slug in code.
  it("draws a flow's trigger with links to the flow's page and to the run that ended", () => {
    const { root } = draw({ listener: flowListenerOf() })
    const page = JSON.stringify({ name: 'versions', params: { slug: 'order-follow-up' } })

    expect(trimmedWords(root.querySelector('p')!)).toBe("A run starts when a run of Order follow-up ends done or failed, however that run was started. Each run is queued and meets this flow's fences.")
    expect(factsOf(root)).toEqual([['Flow', 'order-follow-up'], ['When its run ends', 'done, failed'], ['Fields that may go', 'summary, order.id']])
    expect([...root.querySelectorAll('a')].map((link) => [trimmedWords(link), link.getAttribute('href')])).toEqual([['Order follow-up', page], ['order-follow-up', page], ['Run 4180', '/runs/4180']])
    expect(root.querySelector('p a')!.classList.contains('font-semibold')).toBe(true)
    expect(root.querySelector('dd a code')?.textContent).toBe('order-follow-up')
    expect([...root.querySelectorAll('li span')].map(trimmedWords)).toEqual(['Run 4180 ended done', '13 Dec 2026, 10:42:31 UTC'])
  })

  // Fails without: a flow that is gone drawn with its note, with no link and no button.
  it('draws a trigger whose flow is gone with why nothing starts it, no link and no button', () => {
    const { root } = draw({ listener: goneFlowListenerOf() })

    expect(drawn(root)).toEqual({ pill: 'Watching only', said: ['No flow is named *order-follow-up* here any more, so nothing starts this flow.'], buttons: [], rows: 0 })
    expect(root.querySelector('a')).toBeNull()
    expect(root.textContent).not.toContain('php artisan')
  })

  // Fails without: the two facts of facts() drawn, a condition a line, with the field and each value in code.
  it('draws the conditions, one a line, and the window, with the fields and the values in code', () => {
    const { root } = draw({ listener: listenerOf({ when: [{ field: 'status', is: 'changed', value: null }, { field: 'total', is: 'in', value: [129, 'none'] }], coalesce: { seconds: 30, subject: true } }) })
    const when = [...root.querySelectorAll('dl > div')][3]!

    expect(factsOf(root).slice(3)).toEqual([['Only when', 'status changed', 'total is one of 129, "none"'], ['One run for', 'the events of one record within 30 seconds']])
    expect([...when.querySelectorAll('dd code')].map((code) => code.textContent)).toEqual(['status', 'total', '129', '"none"'])
  })

  // Fails without: the source in code inside the sentence of an event that gives no subject.
  it('says of an event that gives no subject that each event makes a run', () => {
    const { root } = draw({ listener: eventListenerOf({ coalesce: { seconds: 30, subject: false } }) })

    expect(factsOf(root).at(-1)).toEqual(['One run for', 'Each event makes a run: the application gives order-paid no subject to gather by.'])
    expect(root.querySelector('dl > div:last-child code')?.textContent).toBe('order-paid')
  })

  // Fails without: a long value wrapped inside the box, its spaces kept; it would be cut or push the page wider than the window.
  it('draws a condition of 5,000 characters whole, in lines that wrap', () => {
    const value = `two  spaces ${'x'.repeat(5000)}`
    const { root } = draw({ listener: listenerOf({ when: [{ field: 'note', is: 'equals', value }] }) })
    const code = root.querySelector('dl > div:last-child dd code:last-child')!

    expect(code.textContent).toBe(`"${value}"`)
    expect(code.classList.contains('whitespace-pre-wrap')).toBe(true)
    expect(code.closest('dl > div')!.classList.contains('min-w-0')).toBe(true)
    expect(root.firstElementChild!.classList.contains('[overflow-wrap:anywhere]')).toBe(true)
    for (let of: Element | null = code; of !== null && of !== root; of = of.parentElement) {
      expect(of.className).not.toMatch(/nowrap|truncate|overflow-hidden|break-keep/)
    }
  })

  // Fails without: pendingWords() under the sentence of the mode and among what describes the part, and only where that sentence is drawn.
  it('says under an on trigger how many runs wait, and not where the box shows its warning alone', async () => {
    const waiting = { mode: 'on' as const, coalesce: { seconds: 30, subject: true }, pending: 2 }
    const { root, props } = draw({ listener: listenerOf(waiting) })
    const described = () => groupOf(root).getAttribute('aria-describedby')!.split(' ').map((id) => trimmedWords(document.getElementById(id)!))
    const said = 'It starts one run for the events of one record within 30 seconds, within a minute after them. Its runs are in the list of runs.'

    expect(drawn(root).said).toEqual([said, '2 runs wait for their time.'])
    expect(described()).toEqual(['On', said, '2 runs wait for their time.'])

    props.queue = TRIGGER_QUEUE
    await nextTick()
    expect(drawn(root).said).toEqual([TRIGGER_QUEUE])
    expect(described()).toEqual(['On', TRIGGER_QUEUE])
  })

  // Fails without: the scheduler's sentence in the warning's ink between the mode's and what waits, among what describes the part, and only while the trigger is on.
  it('warns under the sentence of an on trigger that nothing asks for its runs, and says the queue alone where that stands', async () => {
    const never = { coalesce: { seconds: 30, subject: true }, pending: 2, scheduler: { known: true, ran_at: null, now: '2026-12-13T08:00:00+00:00' } }
    const { root, props } = draw({ listener: listenerOf({ ...never, mode: 'on' }) })
    const described = () => groupOf(root).getAttribute('aria-describedby')!.split(' ').map((id) => trimmedWords(document.getElementById(id)!))
    const said = 'It starts one run for the events of one record within 30 seconds, within a minute after them. Its runs are in the list of runs.'

    expect(drawn(root).said).toEqual([said, SCHEDULE_NEVER_RAN, '2 runs wait for their time.'])
    expect(described()).toEqual(['On', said, SCHEDULE_NEVER_RAN, '2 runs wait for their time.'])
    const warned = () => [...groupOf(root).querySelectorAll('p.text-warn-ink')].map((line) => [trimmedWords(line), line.querySelector('svg') !== null])
    expect(warned()).toEqual([[SCHEDULE_NEVER_RAN, true]])

    props.queue = TRIGGER_QUEUE
    await nextTick()
    expect(warned()).toEqual([[TRIGGER_QUEUE, true]])
    expect(drawn(root).said).toEqual([TRIGGER_QUEUE])

    props.queue = null
    for (const mode of ['trial', 'off'] as const) {
      props.listener = listenerOf({ ...never, mode })
      await nextTick()
      expect(warned()).toEqual([])
    }
  })

  // Fails without: each state's own sentences, buttons and rows (while the fields differ, one button and never "Turn on"); the fixture keeps its firings in every one of them.
  it.each<[string, Partial<Props>, ReturnType<typeof drawn>]>([
    ['on', { listener: listenerOf({ mode: 'on' }) }, { pill: 'On', said: ['It starts a run for each event it listens to. Its runs are in the list of runs.'], buttons: ['Watch only', 'Turn off'], rows: 0 }],
    ['off', { listener: listenerOf({ mode: 'off' }) }, { pill: 'Off', said: ['Events start nothing and are not recorded.'], buttons: ['Watch only', 'Turn on'], rows: 0 }],
    [
      'watching, with nothing recorded yet',
      { listener: listenerOf({ watched: 0, watched_since: '2026-12-13T09:00:00+00:00', firings: [], more: false, kept: 0 }) },
      { pill: 'Watching only', said: ['It starts nothing. Nothing has happened yet that it would have started, since 13 Dec 2026, 09:00 UTC.'], buttons: ['Turn on', 'Turn off'], rows: 0 },
    ],
    [
      'watching again after a new version',
      {
        listener: listenerOf({
          note: { words: 'Version 4 listens to more than version 3 did: deleted was added. The trigger watches again until you turn it on.', names: ['deleted'] },
          watched: 12,
          watched_since: '2026-12-13T09:00:00+00:00',
        }),
      },
      {
        pill: 'Watching only',
        said: [
          'Version 4 listens to more than version 3 did: *deleted* was added. The trigger watches again until you turn it on.',
          'It records what it would have started: *12 runs* since 13 Dec 2026, 09:00 UTC.',
        ],
        buttons: ['Turn on', 'Turn off'],
        rows: 5,
      },
    ],
    [
      'watching because the application changed the fields',
      {
        listener: listenerOf({
          note: { words: 'The application now gives other fields of orders than this version was made with: email was added. The trigger watches until a new version is made, evaluated and turned on.', names: ['orders', 'email'] },
          fixed: true,
          watched: null,
          watched_since: null,
        }),
      },
      {
        pill: 'Watching only',
        said: ['The application now gives other fields of *orders* than this version was made with: *email* was added. The trigger watches until a new version is made, evaluated and turned on.'],
        buttons: ['Turn off'],
        rows: 0,
      },
    ],
    [
      'off because the application changed the fields',
      {
        listener: listenerOf({
          mode: 'off',
          given: 'off',
          note: { words: 'The application now gives other fields of orders than this version was made with: email was added. The trigger is off, and can be turned on again once a new version is made and evaluated.', names: ['orders', 'email'] },
          fixed: true,
          watched: null,
          watched_since: null,
          firings: [],
          more: false,
          kept: 0,
        }),
      },
      {
        pill: 'Off',
        said: ['The application now gives other fields of *orders* than this version was made with: *email* was added. The trigger is off, and can be turned on again once a new version is made and evaluated.'],
        buttons: ['Watch only'],
        rows: 0,
      },
    ],
    ['on, on a host whose queue cannot play its runs', { listener: listenerOf({ mode: 'on' }), queue: TRIGGER_QUEUE }, { pill: 'On', said: [TRIGGER_QUEUE], buttons: ['Watch only', 'Turn off'], rows: 0 }],
  ])('says it is %s', (_, props, expected) => {
    expect(drawn(draw(props).root)).toEqual(expected)
  })

  // Fails without: the queue's sentence given to buttons(); the one filled button would be a press that starts nothing.
  it('fills no button on a host whose queue cannot play its runs', () => {
    const { root } = draw({ queue: TRIGGER_QUEUE })

    expect(buttonsOf(root).map((button) => [trimmedWords(button), button.classList.contains('primary-action')])).toEqual([['Turn on', false], ['Turn off', false]])
  })

  // Fails without: the classes of the plain buttons and of the filled one, in their order.
  it('draws the plain buttons and the one that asks for more alike, and the filled one filled', () => {
    const { root } = draw()
    const plain = 'h-8 cursor-pointer rounded-lg border border-solid border-line-strong bg-surface px-2.5 font-medium text-ink'

    expect(buttonsOf(root).map((button) => button.className)).toEqual(['h-8 primary-action px-3', plain])
    expect(root.querySelector('ul + p button')!.className).toBe(plain)
  })

  // Fails without: the sentence for one who may not, under the mode's part, and left out while the fields differ, for the command is refused there too.
  it('tells one who may not set it who may and with which command, and still shows what was recorded', async () => {
    const { root, props } = draw({ may: false })
    const told = (): Element | null => groupOf(root).nextElementSibling

    expect(drawn(root)).toMatchObject({ buttons: [], rows: 5 })
    expect(trimmedWords(told()!)).toBe("It is turned on by someone who may set this flow's times, or with php artisan plexus:settings order-follow-up --trigger=on.")
    expect(told()!.querySelector('code')?.textContent).toBe('php artisan plexus:settings order-follow-up --trigger=on')

    props.listener = listenerOf({ mode: 'on' })
    await nextTick()
    expect(told()!.querySelector('code')?.textContent).toBe('php artisan plexus:settings order-follow-up --trigger=off')

    props.listener = listenerOf({ fixed: true, watched: null, watched_since: null })
    await nextTick()
    expect(told()).toBeNull()
  })

  // Fails without: `set` with the mode of the button, `more` handed on, and the hold while the box is busy.
  it('emits the mode of the button pressed and the wish for more, and no mode while the box is busy', async () => {
    const { root, props, emitted } = draw()

    buttonsOf(root)[0]!.click()
    buttonsOf(root)[1]!.click()
    root.querySelector<HTMLButtonElement>('ul + p button')!.click()
    expect(emitted).toEqual([['set', 'on'], ['set', 'off'], 'more'])

    props.busy = true
    await nextTick()
    buttonsOf(root)[0]!.click()
    expect(emitted).toHaveLength(3)
    expect(buttonsOf(root).map((button) => button.getAttribute('aria-disabled'))).toEqual(['true', 'true'])
  })
})

describe('StartedListener: the focus once the mode has changed', () => {
  /** The buttons drawn again, and then the part's look at where the focus is. */
  async function settled(): Promise<void> {
    await nextTick()
    await nextTick()
  }

  // Fails without: the mode's part taking the focus of a button that is gone.
  it('goes to the part when the button that held it is gone', async () => {
    const { root, props } = draw()

    buttonsOf(root)[1]!.focus()
    props.listener = listenerOf({ mode: 'off' })
    await settled()

    expect(document.activeElement).toBe(groupOf(root))
  })

  // Fails without: the look at where the focus was over the whole component; the list of what was recorded goes with the mode.
  it('goes to the part when the list that held it is gone', async () => {
    const { root, props } = draw()

    root.querySelector<HTMLButtonElement>('ul + p button')!.focus()
    props.listener = listenerOf({ mode: 'off' })
    await settled()

    expect(document.activeElement).toBe(groupOf(root))
  })

  // Fails without: the buttons keyed by their mode.
  it('stays on a button that is still there', async () => {
    const { root, props } = draw({ listener: listenerOf({ mode: 'off' }) })
    const turnOn = buttonsOf(root)[1]!

    turnOn.focus()
    props.listener = listenerOf()
    await settled()

    expect(document.activeElement).toBe(turnOn)
    expect(trimmedWords(turnOn)).toBe('Turn on')
  })

  // Fails without: the check of where the focus was; a read of the box by itself would take it.
  it('is not taken when no button held it', async () => {
    const { props } = draw()

    props.listener = listenerOf({ mode: 'off' })
    await settled()

    expect(document.activeElement).toBe(document.body)
  })

  // Fails without: the exposed focus(), for the page that asked a question first.
  it('goes to the part when the page asks for it', () => {
    const { root, part } = draw()
    part.value!.focus()

    expect(document.activeElement).toBe(groupOf(root))
  })
})
