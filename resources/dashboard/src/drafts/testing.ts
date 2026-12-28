import { afterEach, beforeEach, expect, it, vi, type Mock } from 'vitest'
import { h, shallowReactive, type Component } from 'vue'
import { ApiError } from '../api'
import { submitting } from '../pages/testing'
import { AnchorStub, button, configuredAt, mountsApps, NO_ANSWERS, typeNoNumber, words } from '../testing'
import { KEPT } from './offer'
import { read, write, type Entry, type Place } from './store'

/** How a test drives one of the forms whose edits are kept. A root is what `open` gave. */
export interface FormUnderTest {
  place: Place
  id: string
  shape: number
  /** Opens the form anew, as a page reloaded does. */
  open: () => Promise<HTMLElement>
  /** The box the list types in; none while the form is not drawn. */
  box: (root: HTMLElement) => HTMLInputElement | HTMLTextAreaElement | undefined
  /** The mock a save goes through. */
  sends: Mock
  /** From now on the server has a later save, with the second stamp; until then it is the first. */
  savedSince: () => void
  /** The stamps before and after that save; `a` and `b` where left out. */
  stamps?: [unknown, unknown]
  /** The key a save sends the stamp under; `stamp` where left out. */
  stampKey?: string
  /** What a save answers, so that the form goes on; `{ saved: true, stamp: 'c' }` where left out. */
  answer?: object
  /** The refusal of a save after another's, as the server words it, for a form with no "Read them again"; left out where it has one. */
  stale?: string
  /** For such a form: the mock its reads go through, and what it says of a read before a save over it that failed, the button that reads. */
  over?: { reads: Mock; failed: string; button: string }
  /** For a form whose refusal stands in a box: the box's heading, and what a save that got no answer says there. */
  boxed?: { heading: string; unanswered: string }
  /** From now on the person may not change the thing. */
  denied: () => void
  /** What leaving asks where the edits are not kept. */
  question: string
  /** How the line of a thing saved since begins its second sentence; null for a new thing, whose line says none. */
  since: string | null
  /** A box that takes numbers alone, where the form has one. */
  numberBox?: (root: HTMLElement) => HTMLInputElement
  /** Whether the form went on, after a save or a Cancel; how often it was sent elsewhere where left out. */
  wentOn?: (root: HTMLElement) => boolean
  /** The form has no Cancel. */
  noCancel?: true
  /** The page draws the thing for reading, and no form, while the line waits. */
  unformed?: true
  /** A stored thing that can be gone: from now on it is, and what the page says of one that is not there. */
  gone?: { now: () => void; says: string }
  /** The form of a new thing of this kind: typed into the boxes, saved through `sends`. */
  fresh?: { id: string; open: () => Promise<HTMLElement>; boxes: (root: HTMLElement) => (HTMLInputElement | HTMLTextAreaElement)[]; values: string[]; sends: Mock; unnamed?: (root: HTMLElement) => HTMLInputElement | HTMLTextAreaElement }
}

/** A kept draft, of now unless said otherwise. */
export const draftEntry = (place: Place, id: string, over: Partial<Entry> = {}): Entry => ({ place, id, shape: 1, written: new Date().toISOString(), name: id, of: null, to: `/opens/${id}`, against: null, held: {}, ...over })

/** Another tab keeps the draft again, a minute later; `held` in place of what it holds. */
export function writtenElsewhere(place: Place, id: string, held?: unknown): void {
  const key = Object.keys(localStorage).find((one) => one.endsWith(`:${place}:${id}`))!
  const entry = read(place, id)!
  const newValue = JSON.stringify({ ...entry, ...(held === undefined ? {} : { held }), written: new Date(Date.parse(entry.written) + 60_000).toISOString() })
  localStorage.setItem(key, newValue)
  window.dispatchEvent(new StorageEvent('storage', { key, newValue }))
}

/** Says yes to the question of a discard, once another tab has kept the draft again while it stood. */
export function writtenWhileAsked(place: Place, id: string): Mock {
  return vi.spyOn(window, 'confirm').mockImplementation(() => {
    writtenElsewhere(place, id)

    return true
  })
}

/** The hooks a page gave the router for leaving, and where it was sent. */
export const leaves: (() => unknown)[] = []
export const push = vi.fn()
/** The address a page is at: its query, which `replace` changes. */
export const route = shallowReactive<{ name: string | null; query: Record<string, string> }>({ name: null, query: {} })
export const replace = vi.fn(async (to: { query: Record<string, string> }) => void (route.query = to.query))

/** What a page's test puts in the place of vue-router. */
export const routerStub = {
  useRouter: () => ({ push, replace, resolve: (place: unknown) => ({ fullPath: `address of ${JSON.stringify(place)}`, href: '#' }) }),
  useRoute: () => route,
  onBeforeRouteLeave: (hook: () => unknown) => leaves.push(hook),
  onBeforeRouteUpdate: vi.fn(),
  RouterLink: AnchorStub,
}

/** Gives the function that opens a page anew, the one before it closed. */
export function opensPage(page: Component, props: Record<string, unknown>): () => Promise<HTMLElement> {
  const { mount, unmount } = mountsApps()

  return async () => {
    unmount()
    document.querySelector('main')?.remove()
    leaves.length = 0
    const { root } = mount({ render: () => h(page, props) }, { tag: 'main', before: (app) => app.component('RouterLink', AnchorStub) })
    await drawn()

    return root
  }
}

/** Lets what the page reads and draws in turns be done, under the faked clock and well inside the two seconds. */
export const drawn = (): Promise<unknown> => vi.advanceTimersByTimeAsync(20)

export const typeIn = async (box: HTMLInputElement | HTMLTextAreaElement, text: string): Promise<void> => {
  box.value = text
  box.dispatchEvent(new Event('input'))
  await drawn()
}

/** Submits the form drawn. */
export const save = (root: ParentNode): Promise<void> => submitting(() => root.querySelector('form')!, drawn)()

export const pressed = async (root: ParentNode, name: string): Promise<void> => {
  button(root, name).click()
  await drawn()
}

export const line = (root: ParentNode): string | null => {
  const section = root.querySelector('[aria-label="Unsaved edits"]')

  return section === null ? null : words(section)
}

/** What a box shows; null while its form is not drawn, or is not to be typed in. */
const shownIn = (box: HTMLInputElement | HTMLTextAreaElement | undefined): string | null =>
  box === undefined || box.readOnly || box.closest('fieldset[disabled]') !== null ? null : box.value

const EDITED = 'left here'

/** The list every form whose edits are kept passes. */
export function keepsItsEdits(form: FormUnderTest): void {
  const draft = (): Entry | null => read(form.place, form.id)
  const thing = KEPT.newThing(form.place).replace('A new ', '')
  const [stored, later] = form.stamps ?? ['a', 'b']
  const sentStamp = { [form.stampKey ?? 'stamp']: later }
  const shown = (root: HTMLElement): string | null => shownIn(form.box(root))
  /** How often the form went on: once is right after a save, and never where it is to stay. */
  const wentOn = (root: HTMLElement): number => (form.wentOn === undefined ? push.mock.calls.length : Number(form.wentOn(root)))
  const edit = (root: HTMLElement): Promise<void> => typeIn(form.box(root)!, EDITED)
  const kept = async (root: HTMLElement): Promise<void> => {
    await edit(root)
    await vi.advanceTimersByTimeAsync(2000)
  }
  /** Another tab removes the draft. */
  const removedElsewhere = async (): Promise<void> => {
    const key = Object.keys(localStorage).find((one) => one.endsWith(form.id))!
    localStorage.removeItem(key)
    window.dispatchEvent(new StorageEvent('storage', { key, newValue: null, storageArea: localStorage }))
    await drawn()
  }
  const leftAndOpened = async (): Promise<HTMLElement> => {
    await kept(await form.open())

    return form.open()
  }

  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-23T10:00:00'))
    localStorage.clear()
    leaves.length = 0
    push.mockReset()
    configuredAt('/plexus', 'anna')
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
    localStorage.clear()
  })

  // Fails without: edits left for two seconds are gone after a reload, or are put into the form unasked.
  it('keeps an edit after two seconds, and offers it over the thing as it is read', async () => {
    const root = await form.open()
    await edit(root)
    expect(draft()).toBeNull()

    await vi.advanceTimersByTimeAsync(2000)
    expect(draft()).toMatchObject({ shape: form.shape, against: stored })
    expect([...root.querySelectorAll('[role="status"]')].map(words)).toContainEqual(expect.stringContaining('Kept in this browser at'))
    expect(root.textContent).not.toContain(KEPT.leaving)

    const again = await form.open()
    expect(line(again)).toMatch(/kept in this browser\. ?Continue/)
    expect(shown(again)).toBeNull()
  })

  // Fails without: Continue loses a part of the form, or what it puts back is no longer kept.
  it('gives the form as it was left on Continue, equal as JSON, and saves it', async () => {
    const again = await leftAndOpened()
    const before = JSON.stringify(draft()?.held)

    await pressed(again, 'Continue')
    await vi.advanceTimersByTimeAsync(2000)

    expect(line(again)).toBeNull()
    expect(shown(again)).toBe(EDITED)
    expect(JSON.stringify(draft()?.held)).toBe(before)

    await save(again)
    expect(form.sends).toHaveBeenCalledTimes(1)
    expect(draft()).toBeNull()
    expect(wentOn(again)).toBe(1)
  })

  // Fails without: Discard leaves the draft, or leaves the form shut.
  it('removes the edits on Discard, and opens the thing as it is read', async () => {
    const again = await leftAndOpened()
    vi.spyOn(window, 'confirm').mockReturnValue(true)

    await pressed(again, 'Discard')

    expect(draft()).toBeNull()
    expect(line(again)).toBeNull()
    await edit(again)
    expect(shown(again)).toBe(EDITED)
  })

  // Fails without: a save the server refuses takes the only copy of the edits.
  it.each([403, 409, 422, 500])('keeps the edits when the save is refused with %i', async (status) => {
    const root = await form.open()
    await kept(root)
    form.sends.mockRejectedValueOnce(new ApiError(status, null, { message: 'Refused.' }))

    await save(root)
    await vi.advanceTimersByTimeAsync(2000)

    expect(draft()).not.toBeNull()
    expect(shown(root)).toBe(EDITED)
    expect(wentOn(root)).toBe(0)
  })

  // Fails without: a save takes away what was typed while it was on its way, which it did not send.
  it('keeps what is typed while a save is on its way', async () => {
    const root = await form.open()
    await kept(root)
    let answered!: (saved: object) => void
    form.sends.mockReturnValueOnce(new Promise((resolve) => (answered = resolve)))

    await save(root)
    await typeIn(form.box(root)!, 'typed later')
    answered(form.answer ?? { saved: true, stamp: 'c' })
    await vi.advanceTimersByTimeAsync(2000)

    expect(wentOn(root)).toBe(1)
    expect(JSON.stringify(draft()?.held)).toContain('typed later')
  })

  if (form.noCancel !== true) {
    // Fails without: Cancel closes over edits unasked, or leaves the draft it was told to give up.
    it('asks on Cancel where it holds edits, and removes and closes on a yes alone', async () => {
      const root = await form.open()
      await kept(root)
      const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)

      await pressed(root, 'Cancel')
      expect(confirm).toHaveBeenCalledWith('Discard the unsaved edits from today, 10:00? They cannot be brought back.')
      expect(wentOn(root)).toBe(0)
      expect(draft()).not.toBeNull()

      confirm.mockReturnValue(true)
      await pressed(root, 'Cancel')
      expect(wentOn(root)).toBe(1)
      expect(draft()).toBeNull()
    })

    if (form.unformed !== true) {
      // Fails without: Cancel off with the fields while the line waits, or taking edits nobody was shown.
      it('leaves on Cancel while the line waits, asks nothing and keeps the edits', async () => {
        const again = await leftAndOpened()
        const confirm = vi.spyOn(window, 'confirm')
        const cancel = button(again, 'Cancel')

        expect(again.querySelector('button[type="submit"]')!.matches(':disabled')).toBe(true)
        expect(cancel.matches(':disabled')).toBe(false)
        cancel.click()
        await drawn()

        expect(confirm).not.toHaveBeenCalled()
        expect(wentOn(again)).toBe(1)
        expect(draft()).not.toBeNull()
      })
    }

    // Fails without: Cancel asks of a form nobody typed in.
    it('closes at once on Cancel with no edit', async () => {
      const confirm = vi.spyOn(window, 'confirm')
      const root = await form.open()

      await pressed(root, 'Cancel')

      expect(confirm).not.toHaveBeenCalled()
      expect(wentOn(root)).toBe(1)
    })
  }

  // Fails without: an edit typed back is offered though nothing differs.
  it('removes the draft when the edit is typed back', async () => {
    const root = await form.open()
    const before = shown(root)!
    await kept(root)

    await typeIn(form.box(root)!, before)
    await vi.advanceTimersByTimeAsync(2000)

    expect(draft()).toBeNull()
  })

  // Fails without: a form put back by Continue differs from the one read by the order of its keys alone, and its draft stays.
  it('removes the draft when the edit is typed back after Continue', async () => {
    const first = await form.open()
    const before = shown(first)!
    await kept(first)
    const again = await form.open()
    await pressed(again, 'Continue')

    await typeIn(form.box(again)!, before)
    await vi.advanceTimersByTimeAsync(2000)

    expect(draft()).toBeNull()
  })

  const sinceLine = `${form.since} been saved since. Continuing shows it as you left it, and saving that puts it in the place of what was saved since.`

  if (form.stale === undefined) {
    // Fails without: "Read them again" loses what was typed, or a later save goes with the old stamp and is refused for ever.
    it('keeps and offers the edits after "Read them again" with no question, and sends the stamp read now', async () => {
      const confirm = vi.spyOn(window, 'confirm')
      const root = await form.open()
      await edit(root)
      form.sends.mockRejectedValueOnce(new ApiError(409))
      await save(root)
      form.savedSince()

      await pressed(root, 'Read them again')
      expect(confirm).not.toHaveBeenCalled()
      expect(line(root)).toContain(form.since === null ? 'There is an unsaved new ' : sinceLine)
      expect(shown(root)).toBeNull()

      await pressed(root, 'Continue')
      expect(shown(root)).toBe(EDITED)
      await save(root)
      expect(form.sends.mock.calls.at(-1)!.at(-1)).toMatchObject(sentStamp)
      expect(draft()).toBeNull()
    })

    // Fails without: "Read them again" gives up edits that are kept nowhere with no question, or reads though the answer was no.
    it.each<[string, string | null, (root: HTMLElement) => Promise<void>]>([
      ['the host names no person', null, edit],
      [
        'the storage is full, inside the two seconds',
        'anna',
        (root) => {
          vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('full')
          })

          return edit(root)
        },
      ],
      ['another tab removed the draft', 'anna', (root) => kept(root).then(removedElsewhere)],
    ])('asks on "Read them again" where %s, and reads on a yes alone', async (_, person, editUnkept) => {
      configuredAt('/plexus', person)
      const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
      const root = await form.open()
      await editUnkept(root)
      form.sends.mockRejectedValueOnce(new ApiError(409))
      await save(root)
      form.savedSince()

      await pressed(root, 'Read them again')
      expect(confirm.mock.calls).toEqual([['Discard the unsaved edits from today, 10:00? They cannot be brought back.']])
      expect(shown(root)).toBe(EDITED)
      expect(button(root, 'Read them again')).toBeDefined()

      confirm.mockReturnValue(true)
      await pressed(root, 'Read them again')
      expect(shown(root)).not.toBe(EDITED)
      expect(button(root, 'Read them again')).toBeUndefined()
    })
  } else {
    // Fails without: the refusal of a save after another's takes the edits, or a later save goes with the old stamp.
    it('keeps and offers the edits after a save refused as stale, and sends the stamp read now', async () => {
      const root = await form.open()
      await edit(root)
      form.sends.mockRejectedValueOnce(new ApiError(409, null, { message: form.stale }))
      await save(root)
      form.savedSince()

      const again = await form.open()
      expect(line(again)).toContain(sinceLine)
      expect(shown(again)).toBeNull()

      await pressed(again, 'Continue')
      expect(shown(again)).toBe(EDITED)
      await save(again)
      expect(form.sends.mock.calls.at(-1)!.at(-1)).toMatchObject(sentStamp)
      expect(draft()).toBeNull()
    })
  }

  if (form.over !== undefined) {
    const { reads, failed, button: over } = form.over

    // Fails without: a read that failed before the save, which sent nothing, said as a save that may have been made.
    it.each(NO_ANSWERS)('says that nothing was saved where the read before a save over another\'s fails with %s, %s', async (status, body) => {
      const root = await form.open()
      await edit(root)
      form.sends.mockRejectedValueOnce(new ApiError(409, null, { message: form.stale }))
      await save(root)
      reads.mockRejectedValueOnce(status === 0 ? new TypeError('Failed to fetch') : new ApiError(status, null, body))

      await pressed(root, over)

      expect(words(root.querySelector('[role="alert"]'))).toBe(failed)
      expect(form.sends).toHaveBeenCalledTimes(1)
      expect(shown(root)).toBe(EDITED)
    })
  }

  if (form.boxed !== undefined) {
    const { heading, unanswered } = form.boxed
    const boxOf = (root: HTMLElement): HTMLElement => root.querySelector<HTMLElement>('[role="alert"]')!
    const headingOf = (root: HTMLElement): string | null => boxOf(root).querySelector('h2')?.textContent ?? null
    const refusedWith = async (root: HTMLElement, status: number, body: unknown = null): Promise<void> => {
      form.sends.mockRejectedValueOnce(status === 0 ? new TypeError('Failed to fetch') : new ApiError(status, null, body))
      await save(root)
    }

    // Fails without: a heading that says the thing was not saved, over a save that may have been made or over the change it made itself.
    it('says under no heading that a save got no answer, nor that the thing was changed since, until the form is begun again', async () => {
      const root = await form.open()
      await edit(root)
      await refusedWith(root, 409)
      expect(headingOf(root)).toBe(heading)

      for (const [status, body] of NO_ANSWERS) {
        await refusedWith(root, status, body)
        expect(words(boxOf(root)), String(status)).toBe(unanswered)
        expect(document.activeElement, String(status)).toBe(boxOf(root))
      }

      await refusedWith(root, 422, { problems: {} })
      expect(headingOf(root)).toBe(heading)
      await refusedWith(root, 409)
      expect(headingOf(root)).toBeNull()

      form.savedSince()
      await pressed(root, 'Read them again')
      await pressed(root, 'Continue')
      await refusedWith(root, 409)
      expect(headingOf(root)).toBe(heading)
    })
  }

  // Fails without: edits of a thing the person may no longer change are offered to be continued, are not to be read, or stand under a second word of it.
  it('says that the thing may no longer be changed, and shows the edits', async () => {
    await kept(await form.open())
    form.denied()
    const again = await form.open()

    expect(line(again)).toContain('You may no longer change it.')
    expect(words(again.querySelector('[role="status"]')!)).toBe('')
    expect(button(again, 'Continue')).toBeUndefined()
    await pressed(again, 'Show them')
    expect(line(again)).toContain('The edits, as they were kept')
    expect(draft()).not.toBeNull()
  })

  // Fails without: a draft another dashboard wrote is put into a form of another shape.
  it('shows a draft of another shape, and does not open it', async () => {
    await kept(await form.open())
    write({ ...draft()!, shape: form.shape + 1 })
    const again = await form.open()

    expect(line(again)).toContain('They were made before the dashboard was updated and cannot be continued here.')
    expect(button(again, 'Continue')).toBeUndefined()
    expect(shown(again)).toBeNull()
  })

  // Fails without: an edit of the last two seconds is lost as the page is left, or leaving asks about edits that are kept.
  it('keeps an edit as the page is left inside the two seconds, and asks nothing', async () => {
    const confirm = vi.spyOn(window, 'confirm')
    await edit(await form.open())

    expect(leaves.map((leave) => leave())).not.toContain(false)

    expect(confirm).not.toHaveBeenCalled()
    expect(draft()).not.toBeNull()
  })

  // Fails without: another tab's save takes the edits this page holds, and leaving lets the last copy go.
  it('asks before leaving once another tab removed the draft, and says that leaving asks', async () => {
    const root = await form.open()
    await kept(root)
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    await removedElsewhere()

    expect(root.textContent).toContain('were removed in another tab. This page still holds them.')
    expect(root.textContent).toContain(KEPT.leaving)
    expect(leaves.map((leave) => leave())).toContain(false)
    expect(confirm).toHaveBeenCalledWith(form.question)
  })

  if (form.numberBox !== undefined) {
    const box = form.numberBox

    // Fails without: a box left with what is no number comes back as if it had been emptied, and a save drops the number.
    it('gives a number box back at fault where it was left with what is no number', async () => {
      await typeNoNumber(box(await form.open()))
      await vi.advanceTimersByTimeAsync(2000)

      const again = await form.open()
      await pressed(again, 'Continue')

      expect(box(again).getAttribute('aria-invalid')).toBe('true')
      expect(again.textContent).toContain('This is not a number.')
    })
  }

  if (form.gone !== undefined) {
    const gone = form.gone

    // Fails without: edits of a thing that is gone are lost, are said to be only barred from the person, or cannot be read.
    it('says of a thing that is gone that it is no longer there, and shows the edits', async () => {
      await kept(await form.open())
      gone.now()

      const root = await form.open()

      const gonePhrase = form.place === 'fences' ? 'to fences no longer there.' : `to a ${thing} no longer there.`
      expect(line(root)).toContain(gonePhrase)
      expect(root.textContent).not.toContain(gone.says)
      await pressed(root, 'Show them')
      expect(line(root)).toContain(`"${EDITED}"`)
      expect(draft()).not.toBeNull()

      vi.spyOn(window, 'confirm').mockReturnValue(true)
      await pressed(root, 'Discard')
      expect(root.textContent).toContain(gone.says)
    })
  }

  if (form.fresh !== undefined) {
    const fresh = form.fresh

    if (fresh.unnamed !== undefined) {
      const unnamed = fresh.unnamed

      // Fails without: a new thing with no name typed is listed by the heading of its form and not as "A new" one.
      it('is listed as a new one while no name is typed', async () => {
        await typeIn(unnamed(await fresh.open()), '7')
        await vi.advanceTimersByTimeAsync(2000)

        expect(read(form.place, fresh.id)?.name).toBe(`A new ${thing}`)
      })
    }

    // Fails without: the edits of a new thing are not kept, its form is drawn before the line is answered, or a save leaves them.
    it('keeps a new thing, offers the line alone, and drops it once saved', async () => {
      const root = await fresh.open()

      for (const [at, value] of fresh.values.entries()) {
        await typeIn(fresh.boxes(root)[at]!, value)
      }

      await vi.advanceTimersByTimeAsync(2000)

      const again = await fresh.open()
      expect(line(again)).toContain(`There is an unsaved new ${thing} from today, 10:00`)

      expect(again.querySelectorAll('input, select, textarea, button[type="submit"]')).toHaveLength(0)

      await pressed(again, 'Continue')
      expect(fresh.boxes(again).map((box) => box.value)).toEqual(fresh.values)
      await save(again)

      expect(fresh.sends).toHaveBeenCalledTimes(1)
      expect(read(form.place, fresh.id)).toBeNull()
    })
  }
}
