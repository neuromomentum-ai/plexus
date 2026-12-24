import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, reactive, ref } from 'vue'
import { useUnsent } from '../components/fields/unsent'
import type { ResourceState } from '../resource'
import { configuredAt, mountsApps, settle } from '../testing'
import { useKeptForm, type KeptForm } from './form'
import { read, write } from './store'
import { draftEntry, leaves, writtenElsewhere, writtenWhileAsked } from './testing'

vi.mock('vue-router', async () => (await import('./testing')).routerStub)

const { mount, unmount } = mountsApps()

interface Held {
  text: string
}

interface Page {
  id: string | null
  state: ResourceState
  may: boolean
  stamp: string
  opened: Held
  form: Held
}

const Box = defineComponent({
  props: { text: { type: String, required: true } },
  setup(props) {
    const unsent = useUnsent(() => 'page-box')
    const shown = ref(unsent.was() ?? props.text)
    unsent.hold(() => (shown.value === '' || /^\d+$/.test(shown.value) ? null : shown.value))

    return () => h('input', { value: shown.value, onInput: (event: Event) => (shown.value = (event.target as HTMLInputElement).value) })
  },
})

function opened(over: Partial<Page> = {}, box = ''): { page: Page; form: KeptForm<Held>; root: HTMLElement; redrawn: ReturnType<typeof vi.fn> } {
  const page = reactive<Page>({ id: 'news/7', state: 'ready', may: true, stamp: 'a', opened: { text: 'stored' }, form: { text: 'stored' }, ...over }) as Page
  const redrawn = vi.fn()
  let form!: KeptForm<Held>

  const { root } = mount(
    defineComponent({
      setup() {
        form = useKeptForm<Held>({
          place: 'case',
          shape: 1,
          id: () => page.id,
          state: () => page.state,
          mayChange: () => page.may,
          name: () => 'seven',
          of: () => 'News',
          to: () => '/flows/news/cases/7',
          against: () => page.stamp,
          opened: () => page.opened,
          now: () => page.form,
          put: (held) => (page.form = held),
          question: 'Leave?',
          ids: 'page',
          redrawn,
        })
        form.begun()

        return () => h('main', [h('h1', { tabindex: -1 }, 'A page'), page.state === 'ready' ? h(Box, { key: form.drawn.value, text: box }) : null])
      },
    }),
  )

  return { page, form, root, redrawn }
}

const typed = async (page: Page, text: string): Promise<void> => {
  page.form = { text }
  await nextTick()
}

const boxTyped = async (root: HTMLElement, text: string): Promise<void> => {
  const input = root.querySelector('input')!
  input.value = text
  input.dispatchEvent(new Event('input'))
  await nextTick()
}

const draft = (): { form: Held; unsent: [string, string][] } | undefined => read('case', 'news/7')?.held as never

const kept = (over: object = {}): void => {
  write(draftEntry('case', 'news/7', { written: '2026-12-23T08:30:00', against: 'a', held: { form: { text: 'left' }, unsent: [['box', '12a']] }, ...over }))
}

beforeEach(() => {
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2026-12-23T10:00:00'))
  localStorage.clear()
  leaves.length = 0
  configuredAt('/plexus', 'anna')
})

afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
  localStorage.clear()
})

describe('what is kept', () => {
  // Fails without: a text only a box holds is not kept, though the person typed it.
  it('keeps the form and the texts of its boxes, and a text alone', async () => {
    const { root } = opened()
    await settle()

    await boxTyped(root, '12a')
    vi.advanceTimersByTime(2000)

    expect(draft()).toEqual({ form: { text: 'stored' }, unsent: [['box', '12a']] })
  })

  // Fails without: a text that only a box holds counted as an edit by "Continue", which would take the draft for what is stored and remove it.
  it('still keeps a text alone once it is continued', async () => {
    kept({ held: { form: { text: 'stored' }, unsent: [['box', '12a']] } })
    const { form, root } = opened()
    await settle()

    form.resume()
    await settle()

    expect(root.querySelector('input')!.value).toBe('12a')
    expect(draft()?.unsent).toEqual([['box', '12a']])
  })

  // Fails without: a box that is at fault as stored makes a draft that nobody typed.
  it('keeps nothing for a box that holds a text as the form is drawn, though the page is ready later than the form', async () => {
    const { page } = opened({ state: 'loading' }, 'stored wrong')
    await nextTick()

    page.state = 'ready'
    await settle()
    vi.advanceTimersByTime(2000)

    expect(draft()).toBeUndefined()
  })

  // Fails without: the page read again is taken for the person's own change back, and the draft goes.
  it('keeps the draft and offers it when the form begins again, the edit of the last two seconds in it', async () => {
    const { page, form } = opened()
    await settle()
    await typed(page, 'mine')

    page.stamp = 'b'
    page.opened = { text: 'theirs' }
    page.form = { text: 'theirs' }
    form.begun()
    await settle()

    expect(draft()?.form).toEqual({ text: 'mine' })
    expect(form.line.value?.offer).toEqual({ line: 'form', since: true })
    expect(form.waits.value).toBe(true)
  })

  // Fails without: rights lost as the page is read again take the draft away.
  it('keeps the draft when the thing read again may no longer be changed', async () => {
    const { page, form } = opened()
    await settle()
    await typed(page, 'mine')

    page.state = 'forbidden'
    page.form = { text: 'stored' }
    form.begun()
    await settle()

    expect(draft()?.form).toEqual({ text: 'mine' })
    expect(form.line.value?.offer).toEqual({ line: 'rights' })
  })
})

describe('what is offered', () => {
  // Fails without: a draft is offered over a thing not read yet, whose stamp it would be compared with is not known.
  it.each([
    ['loading', null],
    ['failed', null],
    ['missing', { line: 'gone' }],
    ['forbidden', { line: 'rights' }],
    ['ready', { line: 'form', since: false }],
  ] as const)('says of a page that is %s: %o', async (state, offer) => {
    kept()
    const { form } = opened({ state })
    await nextTick()

    expect(form.line.value?.offer ?? null).toEqual(offer)
  })

  // Fails without: the page says a second time that the thing is gone or refused, or a line that says something else silences it.
  it.each([
    ['missing', {}, true],
    ['forbidden', {}, true],
    ['missing', { shape: 0 }, false],
    ['ready', {}, false],
  ] as const)('of a page that is %s, a draft %o has a line that says so for it: %s', (state, over, says) => {
    kept(over)

    expect(opened({ state, may: false }).form.lineSays.value).toBe(says)
  })

  // Fails without: Continue changes the map mounted boxes hold, and a box at fault takes the kept text away as it goes; or no box is drawn again.
  it('puts the form back on Continue, with each text in its box drawn again, and keeps the draft', async () => {
    kept()
    const { page, form, root, redrawn } = opened({}, 'stored wrong')
    await settle()
    redrawn.mockClear()

    form.resume()
    await nextTick()

    expect(page.form).toEqual({ text: 'left' })
    expect(root.querySelector('input')!.value).toBe('12a')
    expect(redrawn).toHaveBeenCalledTimes(1)
    expect(form.waits.value).toBe(false)
    expect(draft()?.form).toEqual({ text: 'left' })
  })
})

describe('closing and leaving', () => {
  // Fails without: a second press asks while the first is still reading, and a no then stops nothing.
  it('reads again once at a time', async () => {
    configuredAt('/plexus', null)
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const { page, form } = opened()
    await settle()
    await typed(page, 'mine')
    let done!: () => void
    const reload = vi.fn(() => new Promise<void>((resolve) => (done = resolve)))

    void form.readAgain(reload)
    void form.readAgain(reload)
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(reload).toHaveBeenCalledTimes(1)

    done()
    await settle()
    void form.readAgain(reload)
    expect(reload).toHaveBeenCalledTimes(2)
  })

  // Fails without: Cancel over an unanswered line, with nothing edited here, removes the draft or asks.
  it('closes at once with no edit, and leaves a draft that waits', async () => {
    kept()
    const { form } = opened()
    await settle()
    const close = vi.fn()
    const confirm = vi.spyOn(window, 'confirm')

    form.cancel(close)

    expect(confirm).not.toHaveBeenCalled()
    expect(close).toHaveBeenCalledTimes(1)
    expect(draft()).toBeDefined()
  })

  // Fails without: a "Cancel" that asked about this form's edits takes the ones another tab wrote while it asked.
  it('closes on a yes to Cancel, and leaves the draft another tab wrote while it asked', async () => {
    const { page, form } = opened()
    await settle()
    await typed(page, 'mine')
    vi.advanceTimersByTime(2000)
    const close = vi.fn()
    writtenWhileAsked('case', 'news/7')

    expect(form.cancel(close)).toBe(true)

    expect(close).toHaveBeenCalledTimes(1)
    expect(draft()).toBeDefined()
    expect(form.line.value).not.toBeNull()
  })

  // Fails without: a save removes what was typed while it was on its way.
  it('removes the draft on a save of what the form holds, and keeps edits typed after it was sent', async () => {
    const { page, form } = opened()
    await settle()
    await typed(page, 'sent')
    vi.advanceTimersByTime(2000)
    const sent = form.sending()
    await typed(page, 'later')
    form.saved(sent)
    vi.advanceTimersByTime(2000)
    expect(draft()?.form).toEqual({ text: 'later' })

    form.saved(form.sending())
    expect(draft()).toBeUndefined()
  })

  // Fails without: the edits another tab wrote last go with a save of this form, unseen by anybody.
  it('leaves the draft another tab wrote last on a save, and offers it', async () => {
    const { page, form } = opened()
    await settle()
    await typed(page, 'mine')
    vi.advanceTimersByTime(2000)
    writtenElsewhere('case', 'news/7', { form: { text: 'theirs' }, unsent: [] })

    form.saved(form.sending())
    page.opened = { text: 'mine' }
    await settle()

    expect(draft()?.form).toEqual({ text: 'theirs' })
    expect(form.line.value).not.toBeNull()
  })

  // Fails without: Cancel between a save and the page going on asks about the edits another tab wrote, and a yes removes them; or edits typed since the save go with no question.
  it('asks nothing on Cancel right after a save, and asks of what was typed since', async () => {
    const { page, form } = opened()
    await settle()
    await typed(page, 'mine')
    vi.advanceTimersByTime(2000)
    const sent = form.sending()
    writtenElsewhere('case', 'news/7', { form: { text: 'theirs' }, unsent: [] })
    form.saved(sent)
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)

    expect(form.cancel(vi.fn())).toBe(true)
    expect(confirm).not.toHaveBeenCalled()
    expect(draft()?.form).toEqual({ text: 'theirs' })

    await typed(page, 'later')
    expect(form.cancel(vi.fn())).toBe(false)
  })

  // Fails without: Cancel leaves edits typed after a save and taken back in the browser, and the next opening offers what is stored already.
  it.each([0, 2000])('leaves no draft on Cancel where what was typed since a save is taken back after %i ms', async (wait) => {
    const { page, form } = opened()
    await settle()
    await typed(page, 'mine')
    form.saved(form.sending())
    const confirm = vi.spyOn(window, 'confirm')

    await typed(page, 'later')
    vi.advanceTimersByTime(wait)
    await typed(page, 'mine')
    expect(form.cancel(vi.fn())).toBe(true)
    unmount()

    expect(confirm).not.toHaveBeenCalled()
    expect(draft()).toBeUndefined()
  })

  // Fails without: leaving the thing open now asks nothing of its edits, since one saved before it went on.
  it('goes on asking of the thing open now after a save of the one before it', async () => {
    configuredAt('/plexus', null)
    vi.spyOn(window, 'confirm').mockReturnValue(false)
    const { page, form } = opened()
    await settle()
    await typed(page, 'sent')
    const sent = form.sending()

    Object.assign(page, { id: 'news/8', form: { text: 'stored' } })
    form.begun()
    await settle()
    await typed(page, 'mine')
    form.saved(sent)

    expect(leaves.map((leave) => leave())).toContain(false)
  })

  // Fails without: a host that names no person is not asked as before, or is asked with nothing edited.
  it('asks on leaving with edits where the page keeps none, and asks nothing with no edit', async () => {
    configuredAt('/plexus', null)
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const { page, form } = opened()
    await settle()

    expect(leaves.map((leave) => leave())).not.toContain(false)
    await typed(page, 'mine')
    expect(leaves.map((leave) => leave())).toContain(false)
    expect(form.asks.value).toBe(true)

    form.saved(form.sending())
    expect(leaves.map((leave) => leave())).not.toContain(false)
    expect(confirm).toHaveBeenCalledTimes(1)
  })
})
