import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick, reactive } from 'vue'
import { configuredAt, mountsApps, setVisible } from '../testing'
import { read, remove, write, type Entry } from './store'
import { useKept, type Keeping } from './kept'
import { draftEntry } from './testing'

const leaves: Array<() => unknown> = []

vi.mock('vue-router', () => ({
  onBeforeRouteLeave: (hook: () => unknown) => leaves.push(hook),
  onBeforeRouteUpdate: (hook: () => unknown) => leaves.push(hook),
}))

const { mount, unmount } = mountsApps()

interface Page {
  held: { text: string } | null
  mine: boolean
  id: string | null
}

function kept(page: Page, over: Partial<Keeping<{ text: string }>> = {}): { use: ReturnType<typeof useKept<{ text: string }>> } {
  let use!: ReturnType<typeof useKept<{ text: string }>>

  mount(
    defineComponent({
      setup() {
        use = useKept<{ text: string }>({
          place: 'case',
          id: () => page.id,
          shape: 1,
          name: () => 'A case',
          of: () => 'news',
          to: () => '/plexus/flows/news/cases/7',
          against: () => 'stamp',
          held: () => page.held,
          mine: () => page.mine,
          ...over,
        })

        return () => null
      },
    }),
  )

  return { use }
}

const page = (over: Partial<Page> = {}): Page => reactive({ held: null, mine: true, id: '7', ...over }) as Page

const earlier = (over: Partial<Entry> = {}): Entry => draftEntry('case', '7', { against: 'stamp', held: { text: 'earlier' }, ...over })

const change = async (target: Page, text: string | null): Promise<void> => {
  target.held = text === null ? null : { text }
  await nextTick()
}

const heldText = (): unknown => (read('case', '7')?.held as { text: string } | undefined)?.text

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

describe('writing', () => {
  // Fails without: the write waits two seconds after the change, so an edit is neither lost nor written on every keystroke.
  it('writes two seconds after a change and not before', async () => {
    const target = page()
    kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(1999)
    expect(heldText()).toBeUndefined()

    vi.advanceTimersByTime(1)
    expect(heldText()).toBe('one')
  })

  // Fails without: the named one of the three, which alone tells of this way of putting the page away: a mobile browser's tab sent to the back fires only the third.
  it.each([
    ['beforeunload', () => void window.dispatchEvent(new Event('beforeunload'))],
    ['pagehide', () => void window.dispatchEvent(new Event('pagehide'))],
    ['visibilitychange', () => setVisible('hidden')],
  ])('writes at once on %s', async (_, leave) => {
    const target = page()
    kept(target)

    await change(target, 'one')
    leave()
    expect(heldText()).toBe('one')
  })

  // Fails without: leaving by a link inside the two seconds loses the edit.
  it('writes before a route leaves and as the page unmounts', async () => {
    const target = page()
    kept(target)

    await change(target, 'one')
    expect(leaves[0]!()).toBeUndefined()
    expect(heldText()).toBe('one')

    await change(target, 'two')
    unmount()
    expect(heldText()).toBe('two')
  })

  // Fails without: the page's own edit back to what is saved leaves a stale draft behind.
  it('removes the draft when the person takes the edit back', async () => {
    const target = page()
    kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)
    await change(target, null)

    expect(read('case', '7')).toBeNull()
  })

  // Fails without: a page that reads or forgets by itself would remove a draft the person made.
  it('removes nothing when the edit is gone but is not the person own', async () => {
    const target = page()
    kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)
    target.mine = false
    await change(target, null)

    expect(heldText()).toBe('one')
  })

  // Fails without: a page that reads an edit in would write it as the person's own.
  it('writes nothing while the edit is not the person own', async () => {
    const target = page({ mine: false })
    kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)

    expect(read('case', '7')).toBeNull()
  })
})

describe('edits the page takes away before they are written', () => {
  // Fails without: a version read again inside the two seconds loses what was changed last.
  it('are written as they were', async () => {
    const target = page()
    kept(target)

    await change(target, 'one')
    target.mine = false
    await change(target, null)

    expect(heldText()).toBe('one')
  })

  // Fails without: an edit waiting when another thing is opened is lost, or its end removes the other thing's draft.
  it('are written under the thing they were made on, and the next one keeps its own draft', async () => {
    write(earlier({ id: '8', held: { text: 'of the other' } }))
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    target.id = '8'
    await change(target, null)

    expect(heldText()).toBe('one')
    expect(use.found.value?.held).toEqual({ text: 'of the other' })
    expect(read('case', '8')).not.toBeNull()
  })

  // Fails without: a thing read again shows no line over the draft, or offers it without the last change.
  it('are offered when the page asks again', async () => {
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    use.again()

    expect(use.found.value?.held).toEqual({ text: 'one' })
    expect(use.answered.value).toBe(false)

    await change(target, null)
    expect(heldText()).toBe('one')
  })
})

describe('a draft found', () => {
  // Fails without: a change made before the answer overwrites the draft the person was about to continue.
  it('is not overwritten before it is answered', async () => {
    write(earlier())
    const target = page()
    const { use } = kept(target)

    expect(use.found.value?.held).toEqual({ text: 'earlier' })
    expect(use.answered.value).toBe(false)

    await change(target, 'new')
    vi.advanceTimersByTime(2000)
    window.dispatchEvent(new Event('pagehide'))

    expect(heldText()).toBe('earlier')
  })

  // Fails without: Continue does not hand over the kept value, or writing never starts again after it.
  it('is given by take and writing starts again', async () => {
    write(earlier())
    const target = page()
    const { use } = kept(target)

    expect(use.take()).toEqual({ text: 'earlier' })
    expect(use.found.value).toBeNull()
    expect(use.answered.value).toBe(true)

    await change(target, 'new')
    vi.advanceTimersByTime(2000)

    expect(heldText()).toBe('new')
  })

  // Fails without: a confirmed discard leaves the draft in the browser.
  it('is removed by drop', async () => {
    write(earlier())
    const { use } = kept(page())

    use.drop()

    expect(read('case', '7')).toBeNull()
    expect(use.found.value).toBeNull()
    expect(use.answered.value).toBe(true)
  })

  // Fails without: a place opened with nothing kept waits for an answer nobody can give.
  it('leaves a place with nothing kept answered', () => {
    const { use } = kept(page())

    expect(use.found.value).toBeNull()
    expect(use.answered.value).toBe(true)
  })
})

describe('a save that was stored', () => {
  // Fails without: edits that are stored by now go on being offered once the page has gone to another thing, or the draft of the thing open now goes in their place.
  it('removes the draft it was made of, and not that of the thing open since', async () => {
    write(earlier({ id: '8', held: { text: 'sent' } }))
    const target = page()
    const { use } = kept(target)
    await change(target, 'sent')
    const sent = use.sending()

    Object.assign(target, { id: '8', held: null })
    await nextTick()
    expect(heldText()).toBe('sent')
    use.saved(sent)

    expect(heldText()).toBeUndefined()
    expect(use.found.value?.held).toEqual({ text: 'sent' })
    expect(read('case', '8')).not.toBeNull()
  })

  // Fails without: the edit still waiting for its two seconds brings back the draft of what was saved.
  it('leaves nothing to write of what was sent', async () => {
    const target = page()
    const { use } = kept(target)
    await change(target, 'sent')

    use.saved(use.sending())
    vi.advanceTimersByTime(2000)
    window.dispatchEvent(new Event('pagehide'))

    expect(heldText()).toBeUndefined()
  })

  // Fails without: an edit made after the press goes with the draft of what was sent.
  it('leaves the draft that holds what was typed since', async () => {
    const target = page()
    const { use } = kept(target)
    await change(target, 'sent')
    vi.advanceTimersByTime(2000)
    const sent = use.sending()
    await change(target, 'later')

    use.saved(sent)

    expect(heldText()).toBe('later')
    expect(use.elsewhere.value).toBeNull()
  })

  // Fails without: the thing left while it was saved, and opened again, says that another tab removed its edits, or loses the one just typed.
  it.each([
    ['holds what was sent', 'sent', undefined],
    ['holds more by then', 'later', 'later'],
  ])('is no doing of another tab where the thing is open again and %s', async (_, text, left) => {
    const first = page()
    const before = kept(first).use
    await change(first, 'sent')
    const sent = before.sending()
    unmount()
    const target = page()
    const { use } = kept(target)
    await change(target, use.take().text)
    await change(target, text)

    before.saved(sent)
    vi.advanceTimersByTime(2000)

    expect(heldText()).toBe(left)
    expect(use.elsewhere.value).toBeNull()
    expect(use.asks()).toBe(false)
  })
})

describe('the storage failing', () => {
  // Fails without: a full storage is silent, and leaving stops asking while nothing is kept.
  it('sets failed and makes leaving ask', async () => {
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('full')
    })
    const target = page()
    const { use } = kept(target)

    expect(use.asks()).toBe(false)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)

    expect(use.failed.value).toBe(true)
    expect(use.asks()).toBe(true)
  })

  // Fails without: a thing read again forgets that the edits still on the page are not kept, or offers an older draft over them.
  it.each([0, 1])('goes on asking after the page asks again, with %i drafts written before', async (written) => {
    const target = page()
    const { use } = kept(target)

    if (written === 1) {
      await change(target, 'one')
      vi.advanceTimersByTime(2000)
    }

    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('full')
    })
    await change(target, 'two')
    use.again()

    expect(use.failed.value).toBe(true)
    expect(use.answered.value).toBe(true)
    expect(use.asks()).toBe(true)
  })

  // Fails without: a host that names no person keeps edits it cannot find again, and leaving stops asking.
  it('writes nothing and asks when the host names no person', async () => {
    configuredAt()
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)

    expect(localStorage.length).toBe(0)
    expect(use.asks()).toBe(true)
  })
})

describe('what is said of the keeping', () => {
  // Fails without: a tab closed inside the two seconds asks nothing where the storage refuses the edit.
  it('is known as the tab closes', async () => {
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('full')
    })
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    window.dispatchEvent(new Event('beforeunload'))

    expect(use.asks()).toBe(true)
  })

  // Fails without: a write refused for edits since taken back goes on asking, and is said of the next thing opened.
  it('goes with the edits it was said of', async () => {
    const refusal = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('full')
    })
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)
    await change(target, null)
    expect(use.asks()).toBe(false)

    refusal.mockRestore()
    await change(target, 'two')
    vi.advanceTimersByTime(2000)
    expect(use.keptAt.value).toBe('10:00')

    target.id = '8'
    await nextTick()
    expect(use.keptAt.value).toBeNull()
  })
})

describe('another tab', () => {
  // Fails without: Continue puts back an older copy and then writes it over what the other tab kept.
  it('changes the draft that waits for an answer', () => {
    write(earlier())
    const { use } = kept(page())

    write(earlier({ held: { text: 'theirs' } }))
    expect(use.found.value?.held).toEqual({ text: 'theirs' })

    remove('case', '7')
    expect(use.answered.value).toBe(true)
  })

  // Fails without: a page open with no edit of its own writes its first one over what another tab kept meanwhile.
  it('offers its draft where this tab holds no edit', () => {
    const { use } = kept(page())

    write(earlier({ held: { text: 'theirs' } }))

    expect(use.found.value?.held).toEqual({ text: 'theirs' })
    expect(use.answered.value).toBe(false)
  })

  // Fails without: edits given up here take away the ones another tab has kept since.
  it('keeps its draft when this tab gives its own edits up', async () => {
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)
    write(earlier({ held: { text: 'theirs' } }))
    await change(target, null)
    expect(heldText()).toBe('theirs')

    use.drop()
    expect(heldText()).toBe('theirs')
    expect(use.found.value?.held).toEqual({ text: 'theirs' })
  })

  // Fails without: an edit still waiting for its write is written over what another tab kept when this page is left.
  it('write stops the pending edit until the next change', async () => {
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)
    await change(target, 'two')
    write(earlier({ held: { text: 'theirs' } }))

    expect(use.elsewhere.value?.did).toBe('wrote')

    window.dispatchEvent(new Event('pagehide'))
    vi.advanceTimersByTime(2000)
    expect(heldText()).toBe('theirs')

    await change(target, 'three')
    vi.advanceTimersByTime(2000)
    expect(heldText()).toBe('three')
  })

  describe('where another tab clears the whole storage', () => {
    const cleared = (): void => {
      localStorage.clear()
      window.dispatchEvent(new StorageEvent('storage', { key: null, storageArea: localStorage }))
    }

    // Fails without: the page goes on saying that its edits are kept, though none is.
    it('says that its draft was removed, and keeps the next edit', async () => {
      const target = page()
      const { use } = kept(target)
      await change(target, 'new')
      vi.advanceTimersByTime(2000)

      cleared()
      expect(use.elsewhere.value?.did).toBe('removed')
      expect(use.asks()).toBe(true)

      await change(target, 'newer')
      vi.advanceTimersByTime(2000)
      expect(heldText()).toBe('newer')
    })

    // Fails without: the line of a draft that is gone goes on offering it.
    it('offers a waiting draft no more', () => {
      write(earlier())
      const { use } = kept(page())

      cleared()
      expect(use.found.value).toBeNull()
      expect(use.answered.value).toBe(true)
    })

    // Fails without: an edit that was never written told as one removed, and its write given up.
    it('writes an edit still inside its two seconds, and says nothing', async () => {
      const target = page()
      const { use } = kept(target)
      await change(target, 'new')

      cleared()
      vi.advanceTimersByTime(2000)
      expect(use.elsewhere.value).toBeNull()
      expect(heldText()).toBe('new')
    })
  })

  // Fails without: an edit still waiting for its write brings back a draft another tab removed when this page is left.
  it('removal stops the pending edit until the next change', async () => {
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)
    await change(target, 'two')
    remove('case', '7')

    expect(use.elsewhere.value?.did).toBe('removed')

    window.dispatchEvent(new Event('pagehide'))
    vi.advanceTimersByTime(2000)
    expect(read('case', '7')).toBeNull()

    await change(target, 'three')
    vi.advanceTimersByTime(2000)
    expect(heldText()).toBe('three')
  })

  // Fails without: a thing read again forgets that another tab stopped the keeping, and the edits still on the page go with no question.
  it('is still told of after the page asks again', async () => {
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)
    remove('case', '7')
    use.again()

    expect(use.elsewhere.value?.did).toBe('removed')
    expect(use.asks()).toBe(true)
  })

  // Fails without: this tab's own writes and removals would be told to the person as another tab's.
  it('is not told of this tab own writes', async () => {
    const target = page()
    const { use } = kept(target)

    await change(target, 'one')
    vi.advanceTimersByTime(2000)
    use.drop()

    expect(use.elsewhere.value).toBeNull()
  })
})
