import { describe, expect, it } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import { eventListenerOf, listenerOf } from '../listener/fixture'
import type { FlowListener, KeptFiring } from '../types'
import StartedFirings from './StartedFirings.vue'
import { mountsApps } from '../testing'

interface Props {
  listener: FlowListener
  firings: KeptFiring[]
  more: boolean
  loading?: boolean
}

const { mount } = mountsApps()

/** What was recorded, in the page, with the presses of "Show 20 more" counted; `props` can be changed as the page changes them. */
function draw(over: Partial<Props> = {}) {
  const listener = over.listener ?? listenerOf()
  const props = reactive<Props>({ listener, firings: listener.firings, more: listener.more, ...over })
  const asked = { times: 0 }
  const { root } = mount({ render: () => h(StartedFirings, { ...props, onMore: () => asked.times++ }) })

  return { root, props, asked }
}

const rows = (root: HTMLElement): HTMLElement[] => [...root.querySelectorAll('li')]
const factsOf = (row: HTMLElement): (string | null)[] => [...row.querySelectorAll('span')].map((fact) => fact.textContent)
const showMore = (root: HTMLElement): HTMLButtonElement => root.querySelector('button')!

const firingOf = (id: number): KeptFiring => ({ ...listenerOf().firings[0]!, id })

describe('StartedFirings', () => {
  // Fails without: the rows with their facts and fields, the list's name and the foot.
  it('draws a row for each firing, newest first, under the heading that names the list, and how many are kept', () => {
    const { root } = draw()

    expect(rows(root)).toHaveLength(5)
    expect(factsOf(rows(root)[0]!)).toEqual(['13 Dec 2026, 10:42:31 UTC', 'updated', 'orders 4713', 'changed: total'])
    expect(rows(root).map((row) => row.querySelector('code')?.textContent).slice(0, 2)).toEqual(['{ "id": 4713, "status": "new", "total": 58 }', '{ "id": 4713, "status": "new", "total": 0 }'])
    expect(document.getElementById(root.querySelector('ul')!.getAttribute('aria-labelledby')!)?.textContent).toBe('What it would have started, newest first')
    expect(root.textContent).toContain('The 5 newest of 100 kept.')
    expect(showMore(root).textContent?.trim()).toBe('Show 20 more')
  })

  // Fails without: the facts taken by the listener's kind.
  it("draws an event's row as its date and its fields", () => {
    const { root } = draw({ listener: eventListenerOf() })

    expect(factsOf(rows(root)[0]!)).toEqual(['13 Dec 2026, 10:42:31 UTC'])
    expect(rows(root)[0]!.querySelector('code')?.textContent).toBe('{ "order": 4713, "total": 58 }')
  })

  // Fails without: the foot's condition.
  it('draws no foot where all that are kept are shown', () => {
    const { root } = draw({ listener: listenerOf({ kept: 5, more: false }) })

    expect(showMore(root)).toBeNull()
    expect(root.textContent).not.toContain('newest of')
  })

  // Fails without: the stored text interpolated as it is, cut nowhere.
  it('draws a value of 5,000 characters and a key of 191 whole, and stored markup as text', () => {
    const value = `<b>${'x'.repeat(4997)}`
    const subject = 'k'.repeat(191)
    const { root } = draw({ firings: [{ ...firingOf(1), subject, fields: { body: value } }] })

    expect(factsOf(rows(root)[0]!)).toContain(`orders ${subject}`)
    expect(rows(root)[0]!.querySelector('code')?.textContent).toBe(`{ "body": "${value}" }`)
  })

  // Fails without: the line drawn inside the row of a cut firing, and drawn for no row that was not cut or whose server does not say.
  it('says under a row that was cut that its values are cut, and under no other', () => {
    const older = firingOf(3)
    delete older.cut
    const { root } = draw({ firings: [{ ...firingOf(1), cut: true }, firingOf(2), older] })
    const said = rows(root).map((row) => row.querySelector('p')?.textContent ?? null)

    expect(said).toEqual(['Values longer than 255 characters are cut here. A run gets them whole.', null, null])
    expect(rows(root)[0]!.querySelector('p')!.previousElementSibling?.tagName).toBe('CODE')
  })

  // Fails without: the press held while `loading`, and the button's own word for it.
  it('asks for more once while the earlier ones are read, and says that it reads them', async () => {
    const { root, props, asked } = draw()

    showMore(root).click()
    props.loading = true
    await nextTick()
    showMore(root).click()

    expect(asked.times).toBe(1)
    expect([showMore(root).getAttribute('aria-disabled'), showMore(root).textContent?.trim()]).toEqual(['true', 'Reading…'])
  })

  // Fails without: the small mark inside the button.
  it('draws the small mark in the button while the earlier ones are read', async () => {
    const { root, props } = draw()

    props.loading = true
    await nextTick()

    expect(showMore(root).querySelector('svg.plexus-mark')).not.toBeNull()
  })
})

describe('StartedFirings: the focus once the earlier ones have come', () => {
  // Fails without: the row after the last one shown at the press focused when it is drawn.
  it('goes to the first of them after the press that asked for them', async () => {
    const { root, props } = draw()

    showMore(root).focus()
    showMore(root).click()
    props.firings = [...props.firings, firingOf(9115), firingOf(9114)]
    props.more = false
    await nextTick()

    expect(rows(root)).toHaveLength(7)
    expect(document.activeElement).toBe(rows(root)[5])
  })

  // Fails without: the press remembered; a read of the box by itself would take the focus.
  it('stays where it is when rows come that no press asked for', async () => {
    const { root, props } = draw()
    props.firings = [...props.firings, firingOf(9115)]
    await nextTick()

    expect(document.activeElement).toBe(document.body)
    expect(rows(root)).toHaveLength(6)
  })

  // Fails without: the press forgotten once another read has replaced the rows.
  it('stays where it is when the box was read again before the earlier ones came', async () => {
    const { root, props } = draw()
    const read = props.firings

    showMore(root).focus()
    showMore(root).click()
    props.firings = [firingOf(9121), ...read.slice(0, 4)]
    await nextTick()
    expect(document.activeElement).toBe(showMore(root))

    props.firings = [...read, firingOf(9115)]
    await nextTick()
    expect(document.activeElement).toBe(showMore(root))
  })

  // Fails without: the last row shown taking the focus of a row or of the button that the read took away, and of nothing else.
  it('goes to the last row shown when a read of the box takes away what held it, and stays on a row that is still there', async () => {
    const { root, props } = draw()
    const read = props.firings
    props.firings = [...read, firingOf(9115), firingOf(9114)]
    await nextTick()

    rows(root)[6]!.focus()
    props.firings = [...read]
    await nextTick()
    expect(document.activeElement).toBe(rows(root)[4])

    showMore(root).focus()
    props.firings = read.slice(0, 3)
    props.more = false
    await nextTick()
    expect(document.activeElement).toBe(rows(root)[2])

    rows(root)[0]!.focus()
    props.firings = read.slice(0, 2)
    await nextTick()
    expect(document.activeElement).toBe(rows(root)[0])
  })

  // Fails without: the same rule after a press that brings no rows, where none of them is the next one.
  it('goes to the last row shown when the press brought no rows and its button is gone', async () => {
    const { root, props } = draw()

    showMore(root).focus()
    showMore(root).click()
    props.firings = [...props.firings]
    props.more = false
    await nextTick()

    expect(showMore(root)).toBeNull()
    expect(document.activeElement).toBe(rows(root)[4])
  })
})
