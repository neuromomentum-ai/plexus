import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import { ApiError } from '../api'
import { notOffered, offered } from '../offers/fixture'
import type { ToolRead } from '../offers'
import { button, buttons, configuredAt, control, describing, flush, mountsApps, PlaceStub, press, settle, type, words } from '../testing'
import type { FlowShown } from '../types'
import FlowTool from './FlowTool.vue'

const put = vi.hoisted(() => vi.fn())

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), put }))

const { mount } = mountsApps()
const STALE = 'The tool of this flow has been changed since the page read it: read it again.'
const CHANGED = 'The tool of this flow had been changed since the page read it. It is read again as it is now: nothing was changed.'
const UNSHOWN = 'No answer came, and the tool read again does not show the change. Try it again.'
const INACTIVE = 'Not shown to agents now: the flow has no active version.'
const NO_ADDRESS = 'No address answers on this host: its configuration names no path for outside agents.'
const renamed: ToolRead = { ...offered, offer: { ...offered.offer!, name: 'stories' }, stamp: 'b' }

let root: HTMLElement
let said: string[]
/** What the page reads next: another tool, or a read that fails. */
let next: ToolRead | 'failed'
/** What a read of the page waits for. */
let reading: Promise<void>
const tool = ref<ToolRead>(offered)
const may = ref(true)

beforeEach(() => {
  configuredAt()
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'z' })
})

/** The box of the flow Morning stories, with this tool, for one who may offer it. */
function box(read: ToolRead, { may: allowed = true, active = true } = {}): void {
  tool.value = read
  may.value = allowed
  next = read
  reading = Promise.resolve()
  said = []
  const shown = (): FlowShown =>
    ({ flow: { slug: 'morning-stories', name: 'Morning stories', active_version: active ? {} : null }, can: { trigger: may.value }, tool: tool.value }) as unknown as FlowShown
  const reread = async (): Promise<boolean> => {
    await reading

    if (next !== 'failed') {
      tool.value = next
    }

    return next !== 'failed'
  }
  const drawn = () => h(FlowTool, { shown: shown(), reread, onSaid: (sentence: string) => said.push(sentence) })
  ;({ root } = mount({ render: drawn }, { before: (app) => app.component('RouterLink', PlaceStub) }))
}

/** Holds the reads of the page until what it gives is called. */
function holdRead(): () => void {
  let answer = (): void => {}
  reading = new Promise((resolve) => (answer = resolve))

  return () => answer()
}

/** The box's lines under its lead, those of its buttons left out. */
const lines = () => [...root.querySelectorAll('section p')].map((line) => words(line)).filter((line) => line !== 'Stop offering').slice(1)
const names = () => [...root.querySelectorAll('button')].map((one) => words(one))
const dialog = () => root.querySelector<HTMLElement>('dialog[open]')
const alert = () => words(root.querySelector('[role="alert"]'))

async function submit(): Promise<void> {
  dialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush()
  await settle()
}

describe('the box of a flow as a tool', () => {
  // Fails without: the way in for a flow with an active version, and the sentence that stands in its place without one.
  it('offers a flow once a version of it is active', () => {
    box(notOffered)
    expect([lines(), names()]).toEqual([['This flow is not offered.'], ['Offer as a tool']])

    box({ ...notOffered, shown: false }, { active: false })
    expect([lines(), names()]).toEqual([['This flow is not offered.', 'It can be offered once a version of it is active.'], []])
  })

  // Fails without: the lines of an offer, the page Triggers a link.
  it('says how an offered flow is offered', () => {
    box(offered)

    expect(lines()).toEqual([
      'On morning_stories',
      offered.offer!.text,
      'Takes topic and language. Gives a text.',
      'Offered since 30 Dec 2026, by Ona. Outside agents called it 14 times in the last 24 hours.',
      'An agent reaches it at the address on the page Triggers, with a token made there.',
    ])
    expect(root.querySelector('a')!.getAttribute('href')).toBe('/triggers')
    expect(names()).toEqual(['Edit', 'Stop offering'])
  })

  // Fails without: each reason that agents do not reach the tool, alone and together, in the place of where they do.
  it.each([
    ['the flow has no active version', false, null, [INACTIVE]],
    ['no address answers', true, NO_ADDRESS, [NO_ADDRESS]],
    ['neither is there', false, NO_ADDRESS, [INACTIVE, NO_ADDRESS]],
  ])('says why agents do not reach it when %s', (_, active, off, warnings) => {
    box({ ...offered, shown: active, off }, { active })

    expect(lines().slice(4)).toEqual(warnings)
    expect(names()).toEqual(['Edit', 'Stop offering'])
  })

  // Fails without: the missing tables said in the place of where agents reach it, and no count of calls.
  it('says that no agent reaches it without the tables of outside agents', () => {
    box({ ...offered, calls: null })

    expect(lines().slice(3)).toEqual([
      'Offered since 30 Dec 2026, by Ona.',
      'Outside agents need tables that are not in this database yet. Run php artisan migrate.',
    ])
    expect(words(root.querySelector('section .text-warn-ink code'))).toBe('php artisan migrate')
  })

  // Fails without: the buttons kept from one the gate does not allow, and the sentence that says so.
  it.each([
    ['offered', offered],
    ['not offered', notOffered],
  ])('gives a reader no button for a flow %s', (_, read) => {
    box(read, { may: false })

    expect(names()).toEqual([])
    expect(lines().at(-1)).toBe('You may read this; offering a flow and making or deleting a token are for one the triggerPlexus gate allows.')
  })
})

describe("a button of the box that a read takes away", () => {
  // Fails without: the focus on a button that goes with a read moved to the head's button, or to the box where there is none.
  it('leaves the focus in the box', async () => {
    box(offered)
    button(root, 'Stop offering').focus()
    tool.value = notOffered
    await flush()
    expect(document.activeElement).toBe(button(root, 'Offer as a tool'))

    may.value = false
    await flush()
    expect(document.activeElement).toBe(root.querySelector('section'))
  })

  // Fails without: the focus left where it stands outside the box as the box is read again.
  it('takes no focus from elsewhere', async () => {
    box(offered)
    tool.value = notOffered
    await flush()

    expect(document.activeElement).toBe(document.body)
  })
})

describe("the window of a flow's tool", () => {
  // Fails without: the slug's name, the rows of what it takes, the server's wait and the words of a new offer.
  it('offers a flow', async () => {
    box(notOffered)
    await press(root, 'Offer as a tool')
    expect(control(root, "The tool's name").value).toBe('morning_stories')
    expect(document.activeElement).toBe(control(root, "The tool's name"))
    expect(words(dialog())).toContain('Offer Morning stories as a tool')
    expect([...dialog()!.querySelectorAll('li')].map((row) => words(row))).toEqual(['topic · Text, required', 'language · Text, one of en, lt'])
    expect(words(dialog())).toContain('within 50 s')

    await type(control(root, 'What it does'), 'Tells the news.')
    next = { ...offered, offer: { ...offered.offer!, text: 'Tells the news.' } }
    await submit()

    expect(put.mock.calls).toEqual([['flows/morning-stories/tool', { tool: { name: 'morning_stories', text: 'Tells the news.' }, stamp: 'a' }]])
    expect([dialog(), said, document.activeElement]).toEqual([null, ['The tool is saved.'], button(root, 'Edit')])
  })

  // Fails without: the newest version named as what the fields are of, where none is active.
  it.each([
    [true, "What the form of Run now asks for, by the flow's active version."],
    [false, "What the form of Run now asks for, by the flow's newest version. No version is active now."],
  ])('says whose fields the tool takes, a version active: %s', async (active, says) => {
    box({ ...offered, shown: active }, { active })
    await press(root, 'Edit')

    expect(words(dialog()!.querySelector('[role="group"] p:last-child'))).toBe(says)
  })

  // Fails without: the sentence in the place of rows that cannot be drawn.
  it('says so where it cannot show the fields the version names', async () => {
    box({ ...notOffered, takes: { ...offered.takes!, fields: [{ name: 'topic', type: 'colour' }] } })
    await press(root, 'Offer as a tool')

    expect(words(dialog()!.querySelector('[role="group"]'))).toBe('What it takesThis form cannot show the fields version 2 of Morning stories names.')
  })

  // Fails without: the server's sentences under their fields until one is typed in, and the focus on the first.
  it('says the faults of a save under their fields', async () => {
    box(offered)
    await press(root, 'Edit')
    expect([words(dialog()!.querySelector('h2')), buttons(dialog()!, 'Save').length]).toEqual(['The tool of Morning stories', 1])
    button(root, 'Save').focus()
    put.mockRejectedValueOnce(new ApiError(422, null, { problems: { name: ['Another flow is offered as morning_stories.'], text: ['Say what the flow does.'] } }))
    await submit()

    const name = control(root, "The tool's name")
    expect(describing(root, name)).toContain('Another flow is offered as morning_stories.')
    expect(describing(root, control(root, 'What it does'))).toContain('Say what the flow does.')
    expect([document.activeElement, said]).toEqual([name, []])

    await type(name, 'stories')
    expect(words(dialog())).not.toContain('Another flow')
    expect(words(dialog())).toContain('Say what the flow does.')
  })

  // Fails without: a refusal of no field said as the window's alert.
  it('says a refusal in the window', async () => {
    box(offered)
    await press(root, 'Edit')
    put.mockRejectedValueOnce(new ApiError(403))
    await submit()

    expect(alert()).toBe('You may not offer a flow or change its tool.')
  })

  // Fails without: the save made from the read the window was opened with, also once the page has read again behind it.
  it('is stale by the stamp it was opened with, reads the tool again and keeps what was typed', async () => {
    box(offered)
    await press(root, 'Edit')
    await type(control(root, 'What it does'), 'Mine.')
    tool.value = renamed
    await nextTick()
    next = 'failed'
    put.mockRejectedValueOnce(new ApiError(409, null, { message: STALE }))
    await submit()
    expect([put.mock.calls[0]![1].stamp, words(root.querySelector('[role="alert"] p')), document.activeElement?.getAttribute('role')]).toEqual(['a', STALE, 'alert'])

    await press(root, 'Read it again')
    await flush()
    expect(words(root.querySelector('[role="alert"] p'))).toBe('The flow could not be read again: try once more, or reload the page.')

    next = renamed
    await press(root, 'Read it again')
    await flush()
    await settle()
    expect(root.querySelector('[role="alert"]')).toBeNull()
    expect([control(root, "The tool's name").value, control(root, 'What it does').value]).toEqual(['stories', 'Mine.'])

    await submit()
    expect(put.mock.lastCall![1]).toEqual({ tool: { name: 'stories', text: 'Mine.' }, stamp: 'b' })
  })

  // Fails without: the flow read again after no answer, whose reading says whether the save was made.
  it.each([
    [offered, offered.offer!.text, UNSHOWN, []],
    ['failed' as const, offered.offer!.text, 'No answer came: the tool may have been saved. Reload the page to see it.', []],
    [renamed, 'Mine.', UNSHOWN, []],
    [renamed, offered.offer!.text, null, ['The tool is saved.']],
  ])('looks for a save that got no answer', async (read, text, alerted, told) => {
    box(offered)
    await press(root, 'Edit')
    await type(control(root, "The tool's name"), 'stories')
    await type(control(root, 'What it does'), text)
    put.mockRejectedValueOnce(new ApiError(502))
    next = read
    await submit()

    expect([alert() || null, said, dialog() === null]).toEqual([alerted, told, alerted === null])
  })

  // Fails without: the sentence of the read after no answer, for as long as it lasts.
  it('says that it reads the tool again', async () => {
    box(offered)
    await press(root, 'Edit')
    put.mockRejectedValueOnce(new ApiError(502))
    const answer = holdRead()
    await submit()
    expect(words(dialog())).toContain('No answer came. Reading the tool again…')

    next = 'failed'
    answer()
    await flush()
    expect(words(dialog())).not.toContain('Reading the tool again…')
  })

  // Fails without: the focus given to the box as the window closes, where a read has taken the button that opened it.
  it('leaves the focus in the box once the right went', async () => {
    box(offered)
    button(root, 'Edit').focus()
    await press(root, 'Edit')
    await type(control(root, "The tool's name"), 'stories')
    put.mockRejectedValueOnce(new ApiError(502))
    await submit()
    may.value = false
    await nextTick()
    await press(root, 'Cancel')
    await settle()

    expect([dialog(), document.activeElement]).toEqual([null, root.querySelector('section')])
  })
})

describe('ending an offer', () => {
  // Fails without: the question before the offer is ended, and what is said and focused once it is.
  it('asks first', async () => {
    box(offered)
    await press(root, 'Stop offering')
    expect([words(dialog()!.querySelector('h2')), words(dialog()!.querySelector('p'))]).toEqual([
      'Stop offering Morning stories?',
      'Outside agents no longer see the tool morning_stories, from now on. The tokens stay. The name and the text are not kept.',
    ])
    expect([...dialog()!.querySelectorAll('button')].map((one) => words(one))).toEqual(['Keep offering', 'Stop offering'])
    expect(put).not.toHaveBeenCalled()

    next = notOffered
    await submit()
    expect(put.mock.calls).toEqual([['flows/morning-stories/tool', { tool: null, stamp: 'a' }]])
    expect([dialog(), said, document.activeElement]).toEqual([null, ['The flow is no longer offered.'], button(root, 'Offer as a tool')])
  })

  // Fails without: the stamp taken at the press, before the question; a tool changed while it stands would be ended unseen.
  it('ends the tool that was read when the button was pressed', async () => {
    box(offered)
    await press(root, 'Stop offering')
    tool.value = renamed
    await nextTick()
    await submit()

    expect(put.mock.calls).toEqual([['flows/morning-stories/tool', { tool: null, stamp: 'a' }]])
  })

  // Fails without: the flow read again after no answer, whose reading shows no offer.
  it('looks for an end that got no answer', async () => {
    box(offered)
    await press(root, 'Stop offering')
    put.mockRejectedValueOnce(new ApiError(502))
    next = notOffered
    await submit()

    expect([dialog(), said]).toEqual([null, ['The flow is no longer offered.']])
  })

  // Fails without: the box's own alert of an offer changed meanwhile, which takes the focus, gone as the window opens.
  it('says in the box that the tool was changed meanwhile', async () => {
    box(offered)
    await press(root, 'Stop offering')
    next = renamed
    put.mockRejectedValueOnce(new ApiError(409))
    await submit()

    expect([dialog(), alert(), said]).toEqual([null, CHANGED, []])
    expect(document.activeElement?.getAttribute('role')).toBe('alert')
    await press(root, 'Edit')
    expect(root.querySelector('[role="alert"]')).toBeNull()
  })
})
