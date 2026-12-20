import { describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, ref, type Ref } from 'vue'
import StartedBox from './StartedBox.vue'
import { listenerOf } from '../listener/fixture'
import { staleWords } from '../trigger'
import type { FlowTrigger, ScheduleEntry } from '../types'

const trigger: FlowTrigger = { kind: 'trigger.schedule', schedules: [], hooks: { address: null, off: null, tokens: [] }, asleep: [], queue: null, stamp: 'a' }
/** The rows a page gives every box: none, but where a test gives its own. */
const ROWS = { firings: [], moreKept: false, loadingFirings: false }
const SENTENCE = /^What this box says was read at (\d\d:\d\d)\. Reading it again failed, so it may be out of date\.$/

function draw(extra: Record<string, unknown>) {
  const root = document.createElement('div')
  const app = createApp({
    render: () => h(StartedBox, { trigger, active: 4, slug: 'decide', can: { run: false, trigger: false }, runNow: null, ...ROWS, ...extra }),
  })
  app.mount(root)

  return { root, app }
}

const said = (root: HTMLElement): string[] => [...root.querySelectorAll('p, div')].map((p) => p.textContent ?? '').filter((text) => text.startsWith('What this box says'))

describe('StartedBox: a failed quiet read', () => {
  it('says when the box was read, under its heading, when the failed time is set', () => {
    const { root, app } = draw({ readAt: new Date(2026, 11, 8, 10, 42, 7), failedAt: new Date(2026, 11, 8, 10, 50) })

    expect(said(root)).toEqual(['What this box says was read at 10:42. Reading it again failed, so it may be out of date.'])
    expect(root.querySelector('section > :nth-child(2)')?.textContent).toMatch(SENTENCE)
    expect(root.querySelector('.text-muted')?.textContent).toMatch(SENTENCE)
    expect(root.querySelector('[aria-live="polite"]')?.textContent).toMatch(SENTENCE)
    app.unmount()
  })

  it('says nothing when no read failed, or when the box is drawn without the new props', () => {
    const none = draw({ readAt: new Date(2026, 11, 8, 10, 42), failedAt: null })
    const bare = draw({})

    expect(said(none.root)).toEqual([])
    // The live line is there from the start, empty, so the sentence is heard when it comes.
    expect(none.root.querySelector('[aria-live="polite"]')?.textContent).toBe('')
    expect(said(bare.root)).toEqual([])
    none.app.unmount()
    bare.app.unmount()
  })

  it('shows the time of the last good read, and goes after the next good read', async () => {
    const readAt = ref<Date | null>(new Date(2026, 11, 8, 9, 5))
    const failedAt = ref<Date | null>(new Date(2026, 11, 8, 9, 30))
    const root = document.createElement('div')
    const app = createApp({
      render: () => h(StartedBox, { trigger, active: 4, slug: 'decide', can: { run: false, trigger: false }, runNow: null, ...ROWS, readAt: readAt.value, failedAt: failedAt.value }),
    })
    app.mount(root)

    expect(said(root)).toEqual([staleWords(new Date(2026, 11, 8, 9, 5))])
    expect(said(root)[0]).toContain('read at 09:05.')

    readAt.value = new Date(2026, 11, 8, 9, 40)
    failedAt.value = null
    await nextTick()
    expect(said(root)).toEqual([])
    app.unmount()
  })
})

const MISSED = "Its time of 7 Dec 2026, 07:00 came and started no run: the host's scheduler may not be running php artisan plexus:schedule."

const morning = (change: Partial<ScheduleEntry> = {}): ScheduleEntry => ({
  name: 'morning', cron: '0 7 * * *', words: 'Every day at 07:00', timezone: 'Europe/Vilnius', on: true,
  last: null, next: '2026-12-08T07:00:00+02:00', fault: null, input: {}, ...change,
})

/** The box of a flow with these times, with a RouterLink that is a plain link, as no router is here. */
function drawTimes(schedules: ScheduleEntry[]) {
  const root = document.createElement('div')
  const app = createApp({
    render: () => h(StartedBox, { trigger: { ...trigger, schedules }, active: 4, slug: 'decide', can: { run: false, trigger: false }, runNow: null, ...ROWS }),
  })
  app.component(
    'RouterLink',
    defineComponent({ props: { to: { type: String, required: true } }, setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default?.()) }),
  )
  app.mount(root)

  return { root, app }
}

const lines = (item: Element): string[] => [...item.querySelectorAll(':scope > p')].map((p) => (p.textContent ?? '').replace(/\s+/g, ' ').trim())

describe('StartedBox: a time that came and started no run', () => {
  it('says it in the warning colour for an entry with missed, and nothing for null or none', () => {
    const { root, app } = drawTimes([morning({ missed: '2026-12-07T07:00:00+02:00' }), morning({ name: 'evening', missed: null }), morning({ name: 'night' })])
    const items = [...root.querySelectorAll('li')]

    expect(items).toHaveLength(3)
    const said = [...root.querySelectorAll('p')].filter((p) => p.textContent === MISSED)
    expect(said).toHaveLength(1)
    expect(said[0]?.classList.contains('text-warn-ink')).toBe(true)
    expect(items[0]?.contains(said[0] ?? null)).toBe(true)
    expect(lines(items[1]!).some((line) => line.includes('came and started no run'))).toBe(false)
    expect(lines(items[2]!).some((line) => line.includes('came and started no run'))).toBe(false)
    app.unmount()
  })

  it('stands after "Last:" and before "Next:"', () => {
    const last = { id: 7, status: 'done', failure: null, expired: false, at: '2026-12-06T07:00:00+02:00', cost_usd: null, called_model: false }
    const { root, app } = drawTimes([morning({ last, missed: '2026-12-07T07:00:00+02:00' }), morning({ name: 'never', missed: '2026-12-07T07:00:00+02:00' })])
    const [ran, never] = [...root.querySelectorAll('li')]

    expect(lines(ran!)).toEqual([expect.stringMatching(/^Last:\s?6 Dec 2026, 07:00/), MISSED, 'Next: 8 Dec 2026, 07:00.'])
    expect(lines(never!)).toEqual(['No run yet.', MISSED, 'Next: 8 Dec 2026, 07:00.'])
    app.unmount()
  })
})

const ASLEEP_TIME = 'Version 5 of this flow does not start at a schedule trigger, so this time starts nothing.'
const ASLEEP_TOKEN = 'This flow holds 1 token, and its address answers nobody: its active version, 5, is started by a chat, not by a webhook.'
const TIMES_ASLEEP = 'A time is changed here at once, with no new version. It runs once a version that starts at a schedule trigger is active.'
const TIMES_ASLEEP_CONSOLE = 'A time is changed at once, with no new version, by php artisan plexus:settings. It runs once a version that starts at a schedule trigger is active.'
const token = { id: 3, name: 'crm', last_four: 'k2Qd', author: 'ada@example.com', created_at: '2026-12-04T09:00:00Z', last_used_at: null }

/** The box of a chat flow that holds these, with the buttons' events collected. */
function drawAsleep(may: boolean, held: Partial<FlowTrigger> = {}, kind: string | null = 'trigger.chat') {
  const events: [string, unknown][] = []
  const root = document.createElement('div')
  const app = createApp({
    render: () =>
      h(StartedBox, {
        trigger: { ...trigger, kind: kind as FlowTrigger['kind'], schedules: [morning()], hooks: { address: null, off: null, tokens: [token] }, asleep: [ASLEEP_TIME, ASLEEP_TOKEN], ...held },
        active: 5, slug: 'decide', can: { run: false, trigger: may }, runNow: null, ...ROWS,
        onEdit: (name: string) => events.push(['edit', name]),
        onSwitch: (name: string) => events.push(['switch', name]),
        onRemove: (name: string) => events.push(['remove', name]),
        onAdd: () => events.push(['add', null]),
        onMakeToken: () => events.push(['makeToken', null]),
        onRemoveToken: (one: unknown) => events.push(['removeToken', one]),
      }),
  })
  app.component('RouterLink', defineComponent({ props: { to: { type: String, required: true } }, setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default?.()) }))
  app.mount(root)

  return { root, app, events }
}

const texts = (root: HTMLElement, selector: string): string[] => [...root.querySelectorAll(selector)].map((el) => (el.textContent ?? '').replace(/\s+/g, ' ').trim())
const button = (root: HTMLElement, label: string): HTMLElement | null => root.querySelector(`button[aria-label="${label}"]`)

describe('StartedBox: the times and tokens that are asleep', () => {
  it('lists the time and the token under the server sentences, each under its heading', () => {
    const { root, app } = drawAsleep(true)
    const all = texts(root, 'section > p')

    expect(all).toContain(ASLEEP_TIME)
    expect(all).toContain(ASLEEP_TOKEN)
    expect(all.indexOf('Times, asleep')).toBeGreaterThan(all.indexOf(ASLEEP_TOKEN))
    expect(all).toContain('Tokens, asleep')
    expect(texts(root, 'li h3')).toEqual(['morning', 'crm'])
    expect(all).toContain(TIMES_ASLEEP)
    expect(all).toContain('A token is shown once, when it is made. Deleting one shuts out whoever holds it, at once.')
    app.unmount()
  })

  it('gives one who may set Edit, Switch and Delete on the time and Delete on the token, and no Add and no Make', () => {
    const { root, app } = drawAsleep(true)

    expect(button(root, 'Edit the time morning')).not.toBeNull()
    expect(button(root, 'Switch off the time morning')).not.toBeNull()
    expect(button(root, 'Delete the time morning')).not.toBeNull()
    expect(button(root, 'Delete the token crm')).not.toBeNull()
    const words = texts(root, 'button')
    expect(words.some((word) => /add a time/i.test(word))).toBe(false)
    expect(words.some((word) => /make a token/i.test(word))).toBe(false)
    app.unmount()
  })

  it('says no "Next:" and no missed time of an asleep time', () => {
    const { root, app } = drawAsleep(true, { schedules: [morning({ missed: '2026-12-07T07:00:00+02:00' })] })

    expect(root.textContent).not.toContain('Next:')
    expect(root.textContent).not.toContain('came and started no run')
    app.unmount()
  })

  it('gives one who may not set the lists without buttons, and the console sentence', () => {
    const { root, app } = drawAsleep(false)
    const all = texts(root, 'section > p')

    expect(root.querySelectorAll('li')).toHaveLength(2)
    expect(root.querySelectorAll('button')).toHaveLength(0)
    expect(all).toContain(TIMES_ASLEEP_CONSOLE)
    expect(all).not.toContain(TIMES_ASLEEP)
    app.unmount()
  })

  it('emits from each button what the awake list emits', () => {
    const { root, app, events } = drawAsleep(true)

    button(root, 'Edit the time morning')!.click()
    button(root, 'Switch off the time morning')!.click()
    button(root, 'Delete the time morning')!.click()
    button(root, 'Delete the token crm')!.click()

    expect(events).toEqual([['edit', 'morning'], ['switch', 'morning'], ['remove', 'morning'], ['removeToken', token]])
    app.unmount()
  })

  it('shows nothing new for a flow with nothing asleep', () => {
    const none = drawAsleep(true, { schedules: [], hooks: { address: null, off: null, tokens: [] }, asleep: [] })

    expect(none.root.textContent).not.toContain('asleep')
    expect(none.root.querySelectorAll('li')).toHaveLength(0)
    expect(none.root.querySelectorAll('button')).toHaveLength(0)
    none.app.unmount()
  })

  it('leaves an awake schedule flow as it was: no asleep heading, Add a time, Next', () => {
    const { root, app } = drawAsleep(true, { hooks: { address: null, off: null, tokens: [] }, asleep: [] }, 'trigger.schedule')

    expect(root.textContent).not.toContain('Times, asleep')
    expect(root.textContent).not.toContain('Tokens, asleep')
    expect(texts(root, 'button')).toContain('Add a time')
    expect(root.textContent).toContain('Next:')
    expect(root.querySelectorAll('li')).toHaveLength(1)
    app.unmount()
  })

  it('gives an awake webhook flow its tokens and Make a token, and no asleep list of times', () => {
    const { root, app } = drawAsleep(true, { schedules: [], hooks: { address: '/hooks/decide', off: null, tokens: [token] }, asleep: [] }, 'trigger.webhook')

    expect(root.textContent).not.toContain('Tokens, asleep')
    expect(texts(root, 'button')).toContain('Make a token')
    app.unmount()
  })

  it('puts an awake schedule block first, and the asleep tokens after it, of a schedule flow that holds a token', () => {
    const { root, app } = drawAsleep(true, { asleep: [ASLEEP_TOKEN] }, 'trigger.schedule')
    const text = root.textContent ?? ''

    expect(text).toContain('Tokens, asleep')
    expect(text).not.toContain('Times, asleep')
    expect(texts(root, 'button')).toContain('Add a time')
    expect(text).toContain('Next:')
    expect(button(root, 'Delete the token crm')).not.toBeNull()
    expect(texts(root, 'button')).not.toContain('Make a token')
    expect(text.indexOf('Add a time')).toBeLessThan(text.indexOf('Tokens, asleep'))
    expect(text.indexOf('Next:')).toBeLessThan(text.indexOf('Tokens, asleep'))
    expect(text.indexOf(ASLEEP_TOKEN)).toBeLessThan(text.indexOf('Next:'))
    app.unmount()
  })

  it('puts the awake tokens and Make a token first, and the asleep times after them, of a webhook flow that holds a time', () => {
    const { root, app } = drawAsleep(true, { asleep: [ASLEEP_TIME], hooks: { address: '/hooks/decide', off: null, tokens: [token] } }, 'trigger.webhook')
    const text = root.textContent ?? ''

    expect(text).toContain('Times, asleep')
    expect(text).not.toContain('Tokens, asleep')
    expect(texts(root, 'button')).toContain('Make a token')
    expect(texts(root, 'button')).not.toContain('Add a time')
    expect(text).not.toContain('Next:')
    expect(button(root, 'Edit the time morning')).not.toBeNull()
    expect(text.indexOf('Make a token')).toBeLessThan(text.indexOf('Times, asleep'))
    expect(text.indexOf('Delete the token crm')).toBeLessThan(text.indexOf('Times, asleep'))
    expect(text.indexOf(ASLEEP_TIME)).toBeLessThan(text.indexOf('Make a token'))
    app.unmount()
  })

  it('lists the time of a flow with no active version, asleep, with its buttons and no Add a time', () => {
    const { root, app } = drawAsleep(true, { asleep: [], hooks: { address: null, off: null, tokens: [] } }, null)

    expect(root.textContent).toContain('Times, asleep')
    expect(root.textContent).not.toContain('Tokens, asleep')
    expect(button(root, 'Edit the time morning')).not.toBeNull()
    expect(button(root, 'Delete the time morning')).not.toBeNull()
    expect(texts(root, 'button')).not.toContain('Add a time')
    expect(root.textContent).not.toContain('Next:')
    app.unmount()
  })
})

describe('StartedBox: each time keeps its row', () => {
  /** The box of a flow whose times are `schedules`, drawn again when they change. */
  function drawList(schedules: Ref<ScheduleEntry[]>) {
    const root = document.createElement('div')
    const app = createApp({
      render: () => h(StartedBox, { trigger: { ...trigger, schedules: schedules.value }, active: 4, slug: 'decide', can: { run: false, trigger: false }, runNow: null, ...ROWS }),
    })
    app.component(
      'RouterLink',
      defineComponent({ props: { to: { type: String, required: true } }, setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default?.()) }),
    )
    app.mount(root)

    return { root, app }
  }

  const rowOf = (root: HTMLElement, name: string): Element | undefined =>
    [...root.querySelectorAll('li')].find((item) => item.querySelector('h3')?.textContent === name)

  it('by its name: a time deleted above it leaves the row of the one under it as it was', async () => {
    const schedules = ref<ScheduleEntry[]>([morning({ name: 'first' }), morning({ name: 'second' })])
    const { root, app } = drawList(schedules)
    const second = rowOf(root, 'second')

    schedules.value = [morning({ name: 'second' })]
    await nextTick()
    expect(root.querySelectorAll('li')).toHaveLength(1)
    expect(rowOf(root, 'second')).toBe(second)
    app.unmount()
  })

  it('lists two times whose names are the same (a stored name that is not a string is said as none), each in its row', () => {
    const schedules = ref<ScheduleEntry[]>([morning({ name: '' }), morning({ name: '', cron: '0 9-17 * * *', words: null })])
    const { root, app } = drawList(schedules)

    expect(root.querySelectorAll('li')).toHaveLength(2)
    expect(root.textContent).toContain('0 9-17 * * *')
    app.unmount()
  })
})

const CANNOT = 'The trigger cannot start a run on this host: its queue would play the run inside the request that raised the event.'
const MAY_RUN = { can: { run: true, trigger: true }, runNow: { version: 4, calls_model: false, refusal: null, reason: null, spent: { amount: '0', currency: 'USD', day: null } } }

describe('StartedBox: a flow a record starts', () => {
  const listening = (held: Partial<FlowTrigger> = {}): FlowTrigger => ({ ...trigger, kind: 'trigger.record', listener: listenerOf(), ...held })
  const part = (root: HTMLElement): HTMLElement => root.querySelector('[role="group"]')!

  // Fails without: the listener's part under the heading and "Run now", above the times the version does not start.
  it('draws its heading, "Run now", what it listens to, its mode and what is asleep, in this order', () => {
    const { root, app } = draw({ ...MAY_RUN, trigger: listening({ asleep: [ASLEEP_TIME] }) })
    const text = root.textContent ?? ''
    const places = ["How this flow is started: by a record's event", 'Run now', 'A run starts when a record of orders', 'Watching only', ASLEEP_TIME].map((words) => text.indexOf(words))

    expect(places).not.toContain(-1)
    expect(places).toEqual([...places].sort((a, b) => a - b))
    app.unmount()
  })

  // Fails without: a listener drawn only where the flow has one, and "Run now" beside either heading.
  it('draws "Run now" as for a schedule, whose box has no listener', () => {
    const schedule = draw({ ...MAY_RUN, trigger: { ...trigger, listener: null } })
    const record = draw({ ...MAY_RUN, trigger: listening() })

    expect(texts(schedule.root, 'button')).toEqual(['Run now', 'Add a time'])
    expect(part(schedule.root)).toBeNull()
    expect(texts(record.root, 'button')).toEqual(['Run now', 'Turn on', 'Turn off'])
    schedule.app.unmount()
    record.app.unmount()
  })

  // Fails without: the queue's sentence handed to the listener's part and kept from the box.
  it("says the queue's sentence once, in the trigger's part", () => {
    const { root, app } = draw({ trigger: listening({ queue: CANNOT }) })

    expect(part(root).textContent).toContain(CANNOT)
    expect(root.textContent?.split(CANNOT)).toHaveLength(2)
    app.unmount()
  })

  // Fails without: the rows, whether more are kept and the two emits handed through.
  it('hands the rows down, and the mode pressed and the wish for more up', async () => {
    const events: unknown[] = []
    const firings = listenerOf().firings.slice(0, 2)
    const loadingFirings = ref(false)
    const root = document.createElement('div')
    const app = createApp({
      render: () =>
        h(StartedBox, {
          trigger: listening(), active: 4, slug: 'decide', ...MAY_RUN, firings, moreKept: true, loadingFirings: loadingFirings.value,
          onSetMode: (mode: string) => events.push(mode), onMoreFirings: () => events.push('more'),
        }),
    })
    app.mount(root)
    const more = [...root.querySelectorAll('button')].find((one) => one.textContent?.trim() === 'Show 20 more')!

    expect(root.querySelectorAll('li')).toHaveLength(2)
    button(root, 'Turn off the trigger')!.click()
    more.click()
    loadingFirings.value = true
    await nextTick()
    more.click()
    expect(events).toEqual(['off', 'more'])
    app.unmount()
  })

  // Fails without: focusTrigger(), for the page that gives the focus back after its question.
  it("gives the focus to the trigger's part when the page asks", () => {
    const box = ref<InstanceType<typeof StartedBox> | null>(null)
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({ render: () => h(StartedBox, { ref: box, trigger: listening(), active: 4, slug: 'decide', can: { run: false, trigger: false }, runNow: null, ...ROWS }) })
    app.mount(root)

    box.value!.focusTrigger()
    expect(document.activeElement).toBe(part(root))
    app.unmount()
    root.remove()
  })

  // Fails without: the alert's going while the focus stood on it; the focus would be lost to the body.
  it("gives the focus to the trigger's part when the alert it stood on goes, and leaves it where it stood otherwise", async () => {
    const alert = ref<string | null>(null)
    const root = document.createElement('div')
    document.body.append(root)
    const app = createApp({ render: () => h(StartedBox, { trigger: listening(), active: 4, slug: 'decide', can: { run: false, trigger: false }, runNow: null, ...ROWS, alert: alert.value }) })
    app.mount(root)
    alert.value = 'The earlier ones could not be read.'
    await nextTick()
    await nextTick()
    const alertBox = root.querySelector<HTMLElement>('[role="alert"]')!

    expect(document.activeElement).toBe(alertBox)
    alert.value = null
    await nextTick()
    await nextTick()
    expect(document.activeElement).toBe(part(root))

    alert.value = 'The trigger could not be set.'
    await nextTick()
    await nextTick()
    const other = document.createElement('button')
    root.append(other)
    other.focus()
    alert.value = null
    await nextTick()
    await nextTick()
    expect(document.activeElement).toBe(other)
    app.unmount()
    root.remove()
  })

  // Fails without: the look at where the focus is once the alert has gone; the trigger of the flow left would take it from the heading of the page gone to.
  it('leaves the focus with what took it as the alert went, as the heading does on the way to another flow', async () => {
    const alert = ref<string | null>(null)
    const heading = document.createElement('button')
    const root = document.createElement('div')
    document.body.append(heading, root)
    const app = createApp({ render: () => h(StartedBox, { trigger: listening(), active: 4, slug: 'decide', can: { run: false, trigger: false }, runNow: null, ...ROWS, alert: alert.value }) })
    app.mount(root)
    alert.value = 'The trigger could not be set.'
    await nextTick()
    await nextTick()
    expect(document.activeElement).toBe(root.querySelector('[role="alert"]'))

    alert.value = null
    void nextTick(() => heading.focus())
    await nextTick()
    await nextTick()
    expect(document.activeElement).toBe(heading)
    app.unmount()
    root.remove()
    heading.remove()
  })
})

describe('StartedBox: a save that went through with a warning', () => {
  const WARNING = "Version 4, which runs now, does not take this: order is required. This time's runs are refused until version 5 is activated."
  const entry = (name: string): ScheduleEntry => ({ name, cron: '0 7 * * *', words: 'Every day at 07:00', timezone: 'UTC', on: true, last: null, next: null, fault: null, input: {} })

  // Fails without: the notes of the last save handed down to the time they are of, and drawn there with no alert.
  it('says the warning under the time it is of, and under no other', () => {
    const { root, app } = draw({ trigger: { ...trigger, schedules: [entry('morning'), entry('evening')] }, timeNotes: { morning: [WARNING] } })
    const items = [...root.querySelectorAll('li')]

    expect(items[0]!.textContent).toContain(WARNING)
    expect(items[1]!.textContent).not.toContain(WARNING)
    expect(root.querySelector('[role="alert"]')).toBeNull()
    app.unmount()
  })

  // Fails without: the notes keyed by their place; two worded the same share a key, which Vue warns of on the next drawing.
  it('draws two warnings worded the same as two lines among others', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const notes = ref<Record<string, string[]>>({ morning: ['Version 6 is newer.', WARNING] })
    const root = document.createElement('div')
    const app = createApp({
      render: () => h(StartedBox, { trigger: { ...trigger, schedules: [entry('morning')] }, active: 4, slug: 'decide', can: { run: false, trigger: false }, runNow: null, ...ROWS, timeNotes: notes.value }),
    })
    app.mount(root)
    const lines = () => [...root.querySelectorAll('li p')].map((line) => line.textContent).filter((text) => text?.startsWith('Version'))

    expect(lines()).toEqual(['Version 6 is newer.', WARNING])
    notes.value = { morning: [WARNING, WARNING, 'Version 6 is newer.'] }
    await nextTick()
    expect(lines()).toEqual([WARNING, WARNING, 'Version 6 is newer.'])
    expect(warn.mock.calls.flat().join(' ')).not.toContain('Duplicate keys')
    warn.mockRestore()
    app.unmount()
  })
})
