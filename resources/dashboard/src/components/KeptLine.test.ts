import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import KeptLine from './KeptLine.vue'
import type { Offer } from '../drafts/offer'
import { read, write } from '../drafts/store'
import { draftEntry, writtenWhileAsked } from '../drafts/testing'
import { secondaryButton28Class } from '../style'
import { configuredAt, mountsApps, words } from '../testing'

const { mount } = mountsApps()

const entry = draftEntry('case', 'case-1', { written: '2026-12-20T14:32:00Z', held: { name: 'Edited', turn: { text: 'Hello' } } })

function draw(offer: Offer, emitted: string[] = []) {
  const { root } = mount({
    render: () =>
      h(KeptLine, {
        entry,
        offer,
        onContinue: () => emitted.push('continue'),
        onDiscard: () => emitted.push('discard'),
        onOpen: () => emitted.push('open'),
      }),
  })

  return root
}

const labels = (root: Element): string[] => [...root.querySelectorAll('button')].map((button) => words(button))
const press = (root: Element, label: string): void => {
  ;[...root.querySelectorAll('button')].find((button) => words(button) === label)!.click()
}

beforeEach(() => {
  localStorage.clear()
  configuredAt('/plexus', 'anna')
  write(entry)
})

afterEach(() => {
  vi.restoreAllMocks()
  localStorage.clear()
})

describe('KeptLine', () => {
  // Fails without: the line is a named region holding the offer's sentence, so a screen reader finds it.
  it('is a region named Unsaved edits that says the offer', async () => {
    const root = draw({ line: 'form', since: false })
    await nextTick()
    const region = root.querySelector('section')!

    expect(region.getAttribute('aria-label')).toBe('Unsaved edits')
    expect(words(region)).toContain('There are unsaved edits to this case from')
  })

  // Fails without: the line drawn as the mockup has it, a plain box with buttons of 28 px, and not as a note with its sign.
  it('is a plain box with buttons of 28 px', async () => {
    const root = draw({ line: 'form', since: false })
    await nextTick()

    expect(root.querySelector('svg')).toBeNull()
    expect(root.querySelector('[role="note"]')).toBeNull()
    expect(root.querySelector('button')!.className).toBe(secondaryButton28Class)
  })

  // Fails without: each kind of offer shows its own buttons, and the elsewhere line names the version to open.
  it('shows the buttons of the offer', async () => {
    const forms = draw({ line: 'form', since: false })
    const elsewhere = draw({ line: 'elsewhere', number: 4 })
    const gone = draw({ line: 'gone' })
    await nextTick()

    expect(labels(forms)).toEqual(['Continue', 'Discard'])
    expect(labels(elsewhere)).toEqual(['Open version 4', 'Discard'])
    expect(labels(gone)).toEqual(['Show them', 'Discard'])
  })

  // Fails without: Continue and the open button emit their events.
  it('emits continue and open', async () => {
    const emitted: string[] = []
    const forms = draw({ line: 'form', since: false }, emitted)
    const elsewhere = draw({ line: 'elsewhere', number: 4 }, emitted)
    await nextTick()

    press(forms, 'Continue')
    press(elsewhere, 'Open version 4')

    expect(emitted).toEqual(['continue', 'open'])
  })

  // Fails without: Discard asks the question with the time it was kept, and removes the draft on a yes alone.
  it('asks before it removes the draft and emits discard', async () => {
    const emitted: string[] = []
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true)
    const root = draw({ line: 'form', since: false }, emitted)
    await nextTick()

    press(root, 'Discard')
    expect(emitted).toEqual([])
    expect(read('case', 'case-1')).not.toBeNull()

    press(root, 'Discard')
    expect(emitted).toEqual(['discard'])
    expect(read('case', 'case-1')).toBeNull()
    expect(confirm.mock.calls[0]![0]).toMatch(/^Discard the unsaved edits from .+\? They cannot be brought back\.$/)
  })

  // Fails without: a "Discard" that asked about the older edits takes the ones another tab wrote since.
  it('removes nothing that was written again while the question stood', async () => {
    const emitted: string[] = []
    writtenWhileAsked('case', 'case-1')
    const root = draw({ line: 'form', since: false }, emitted)
    await nextTick()

    press(root, 'Discard')

    expect(emitted).toEqual([])
    expect(read('case', 'case-1')?.written).toBe('2026-12-20T14:33:00.000Z')
  })

  // Fails without: Show them draws the kept edits and their two sentences, and puts nothing out for the other lines.
  it('shows the kept edits when Show them is pressed', async () => {
    const root = draw({ line: 'shape' })
    await nextTick()

    expect(root.querySelector('pre')).toBeNull()

    press(root, 'Show them')
    await nextTick()

    expect(words(root)).toContain('The edits, as they were kept')
    expect(words(root.querySelector('pre'))).toContain('"Edited"')
  })
})
