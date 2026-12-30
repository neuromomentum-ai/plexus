import { describe, expect, it, vi } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import type { Graph } from '../graph/edit'
import { inputField } from './fields/testing'
import type { InputField } from './fields/inputFields'
import type { Given, GraphNode } from '../types'
import { sourcesFor, type Source } from '../values/offered'
import ValueList from './ValueList.vue'
import { button, mountsApps, type } from '../testing'
import { AGENT, NEWS } from '../values/testing'
import { givingNode, link } from '../graph/testing'

/** A line of trigger, agent `sort` and agent `write`. */
const line: Graph = {
  nodes: [givingNode('start', 'trigger.manual', [{ path: 'order', type: 'string' }], true), givingNode('sort', 'agent', AGENT), givingNode('write', 'agent', AGENT)],
  edges: [link('start', 'sort'), link('sort', 'write')],
}

/** A node `crm` whose type says nothing of what it gives, before `write`, under the trigger `start`. */
const silent = (start: GraphNode): Graph => ({
  nodes: [start, givingNode('crm', 'agent', undefined), givingNode('write', 'agent', AGENT)],
  edges: [link('start', 'crm'), link('crm', 'write')],
})

const { mount, unmount } = mountsApps()

/** Mounts the list as a field opens it: a choice or a close is kept, and a close takes the list away. */
async function shown(sources: Source[], field?: InputField, lists?: boolean): Promise<{ root: HTMLElement; chosen: string[]; closed: () => number }> {
  const held = reactive({ open: true })
  const chosen: string[] = []
  let closes = 0
  const { root } = mount({
    render: () =>
      held.open
        ? h(ValueList, {
            id: 'prompt',
            sources,
            at: null,
            field,
            lists,
            onChoose: (path: string) => chosen.push(path),
            onClose: () => {
              closes++
              held.open = false
            },
          })
        : null,
  })
  await nextTick()

  return { root, chosen, closed: () => closes }
}

const box = (root: HTMLElement): HTMLInputElement => root.querySelector<HTMLInputElement>('[role="combobox"]')!

async function press(target: HTMLElement, key: string): Promise<void> {
  target.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))
  await nextTick()
}

/** Each group's heading and its rows, a row its words and its type in words. */
const drawn = (root: HTMLElement): [string, string[]][] =>
  [...root.querySelectorAll<HTMLElement>('[role="listbox"]')].map((list) => [
    root.querySelector(`[id="${list.getAttribute('aria-labelledby')}"]`)!.textContent!.trim(),
    [...list.querySelectorAll('[role="option"]')].map((row) => row.textContent!.replace(/\s+/g, ' ').trim()),
  ])

describe('the list of values', () => {
  // Fails without: the heading naming the dialog for a screen reader alone, the list beginning at the box.
  it('names the dialog Choose a value by a heading that is not drawn', async () => {
    const { root } = await shown(sourcesFor(line, 'write'))
    const heading = document.getElementById(root.querySelector('[role="dialog"]')!.getAttribute('aria-labelledby')!)!

    expect(heading.textContent).toBe('Choose a value')
    expect(heading.className).toContain('sr-only')
  })

  // Fails without: a group for each source under its heading, a row its words and its type in words.
  it('draws the box and a group for each source of the first graph', async () => {
    const { root } = await shown(sourcesFor(line, 'write'))

    expect(box(root).getAttribute('aria-label')).toBe('Find a value')
    expect(drawn(root)).toEqual([
      ['What this run is given', ['order, Text']],
      ['sort, an agent', ['text, Text', 'structured, Group of fields', 'structured › tags, List of texts']],
      ['The step before', ['text, Text', 'structured, Group of fields', 'structured › tags, List of texts']],
    ])
  })

  // Fails without: the focus put in the box when the list opens, so its keys reach the list.
  it('opens with the focus in its box, which controls each group', async () => {
    const { root } = await shown(sourcesFor(line, 'write'))
    const lists = [...root.querySelectorAll('[role="listbox"]')].map((list) => list.id)

    expect(document.activeElement).toBe(box(root))
    expect(box(root).getAttribute('aria-controls')!.split(' ')).toEqual(lists)
  })

  // Fails without: the box narrowing the rows by their words.
  it('leaves the rows whose words hold what is typed', async () => {
    const { root } = await shown(sourcesFor(line, 'write'))

    await type(box(root), 'tags')

    expect(drawn(root)).toEqual([
      ['sort, an agent', ['structured › tags, List of texts']],
      ['The step before', ['structured › tags, List of texts']],
    ])
  })

  // Fails without: the rows of a source put best first by where the words match the key: its start, a word of it, inside it, the words of the row alone.
  it('puts the rows of a source best first by where the words match the key', async () => {
    const gives: Given[] = [
      { path: 'context', type: 'string' },
      { path: 'info.sub_text', type: 'string' },
      { path: 'text', type: 'string' },
      { path: 'text_two', type: 'string' },
      { path: 'text.more', type: 'string' },
    ]
    const graph: Graph = { nodes: [givingNode('start', 'trigger.manual', [], true), givingNode('sort', 'agent', gives), givingNode('write', 'agent', AGENT)], edges: [link('start', 'sort'), link('sort', 'write')] }
    const { root } = await shown(sourcesFor(graph, 'write'))

    await type(box(root), 'text')

    expect(drawn(root)[0]![1].map((row) => row.split(',')[0])).toEqual(['text', 'text_two', 'info › sub_text', 'context', 'text › more'])
  })

  // Fails without: a source's heading read with its rows' words, so typing a node's id finds what it gives.
  it("leaves every row of a source whose heading holds what is typed", async () => {
    const { root } = await shown(sourcesFor(line, 'write'))

    await type(box(root), 'sort')

    expect(drawn(root).map(([heading, rows]) => [heading, rows.length])).toEqual([['sort, an agent', 3]])
  })

  // Fails without: the sentence said when nothing is found.
  it('says so when no value is named so', async () => {
    const { root } = await shown(sourcesFor(line, 'write'))

    await type(box(root), 'nothing here')

    expect(drawn(root)).toEqual([])
    expect(root.querySelector('[role="status"]')!.textContent).toBe('No value is named so.')
  })

  // Fails without: the box said to be expanded only while it controls a listbox, as a combobox must be.
  it('says the box is collapsed while no listbox is drawn', async () => {
    const { root } = await shown(sourcesFor(line, 'write'))

    expect([box(root).getAttribute('aria-expanded'), box(root).hasAttribute('aria-controls')]).toEqual(['true', true])

    await type(box(root), 'nothing here')

    expect([box(root).getAttribute('aria-expanded'), box(root).hasAttribute('aria-controls')]).toEqual(['false', false])
  })

  // Fails without: the arrows walking the rows of every group from none active, and Enter choosing the active one.
  it('chooses the second row with ArrowDown twice and Enter', async () => {
    const { root, chosen } = await shown(sourcesFor(line, 'write'))

    await press(box(root), 'ArrowDown')
    await press(box(root), 'ArrowDown')
    await press(box(root), 'Enter')

    expect(chosen).toEqual(['nodes.sort.text'])
    expect(box(root).getAttribute('aria-activedescendant')).toBe(root.querySelectorAll('[role="option"]')[1]!.id)
  })

  // Fails without: a row chosen by the pointer.
  it('chooses a row that is clicked', async () => {
    const { root, chosen } = await shown(sourcesFor(line, 'write'))

    root.querySelectorAll<HTMLElement>('[role="option"]')[6]!.click()

    expect(chosen).toEqual(['last.structured.tags'])
  })

  // Fails without: Escape closing the list, from the box and from a box of a key.
  it('closes on Escape', async () => {
    const { root, closed } = await shown(sourcesFor(line, 'write'))

    await press(box(root), 'Escape')

    expect(closed()).toBe(1)
  })

  // Fails without: the focus given back on close to what had it when the list opened.
  it('gives the focus back on close to what had it before', async () => {
    const opener = document.createElement('button')
    document.body.append(opener)
    opener.focus()
    const { root } = await shown(sourcesFor(line, 'write'))

    await press(box(root), 'Escape')

    expect(document.activeElement).toBe(opener)
  })
})

describe('a source that says nothing', () => {
  const crm = sourcesFor(silent(givingNode('start', 'trigger.manual', [{ path: 'order', type: 'string' }], true)), 'write')

  // Fails without: the sentence, the box Key and the button under a source with byHand.
  it('draws its sentence, a box Key and the button Use this key after its rows', async () => {
    const { root } = await shown(crm)
    const part = root.querySelector('[id="prompt-key-1"]')!.closest('[role="group"]')!

    expect(part.textContent).toContain('This type does not say what it gives.')
    expect(part.querySelector('label')!.textContent!.trim()).toBe('Key')
    expect(button(root, 'Use this key').disabled).toBe(true)
  })

  // Fails without: the button emitting the source's prefix and the key typed.
  it('emits the key after the node', async () => {
    const { root, chosen } = await shown(crm)

    await type(root.querySelector<HTMLInputElement>('[id="prompt-key-1"]')!, 'total')
    button(root, 'Use this key').click()

    expect(chosen).toEqual(['nodes.crm.total'])
  })

  // Fails without: the prefix of an event trigger whose fields nothing names.
  it('emits the key after the fields of an event', async () => {
    const event = givingNode('start', 'trigger.event', [{ path: 'event', type: 'string' }], true)
    const { root, chosen } = await shown(sourcesFor({ nodes: [event, givingNode('write', 'agent', AGENT)], edges: [link('start', 'write')] }, 'write'))

    await type(root.querySelector<HTMLInputElement>('[id="prompt-key-0"]')!, 'total')
    await press(root.querySelector<HTMLInputElement>('[id="prompt-key-0"]')!, 'Enter')

    expect(root.textContent).toContain('Nothing names the fields of this event.')
    expect(chosen).toEqual(['input.fields.total'])
  })

  // Fails without: the button off for a key that holds a space or a brace, as no path holds one.
  it.each(['a b', 'a\tb', 'a{b', ''])('keeps the button off for %j', async (key) => {
    const { root, chosen } = await shown(crm)

    await type(root.querySelector<HTMLInputElement>('[id="prompt-key-1"]')!, key)
    button(root, 'Use this key').click()

    expect(button(root, 'Use this key').disabled).toBe(true)
    expect(chosen).toEqual([])
  })

  // Fails without: a no-break space read as a part of a path, as the server reads it.
  it('takes a key with a no-break space', async () => {
    const { root } = await shown(crm)

    await type(root.querySelector<HTMLInputElement>('[id="prompt-key-1"]')!, 'a\u00a0b')

    expect(button(root, 'Use this key').disabled).toBe(false)
  })

  // Fails without: the part of a key kept while the search narrows the rows.
  it('keeps the box of a key whatever is typed in the search', async () => {
    const { root } = await shown(crm)

    await type(box(root), 'tags')

    expect(root.querySelector('[id="prompt-key-1"]')).not.toBeNull()
  })

  // Fails without: Escape handled on the whole list, so it closes from the box of a key too.
  it('closes on Escape from the box of a key', async () => {
    const { root, closed } = await shown(crm)

    await press(root.querySelector<HTMLInputElement>('[id="prompt-key-1"]')!, 'Escape')

    expect(closed()).toBe(1)
  })
})

describe('a key composed with an input method', () => {
  // Fails without: Enter that ends a composition left to the input method, in the search box and in the box of a key.
  it('chooses nothing on an Enter that ends a composition', async () => {
    const { root, chosen } = await shown(sourcesFor(silent(givingNode('start', 'trigger.manual', [{ path: 'order', type: 'string' }], true)), 'write'))
    const key = root.querySelector<HTMLInputElement>('[id="prompt-key-1"]')!

    await press(box(root), 'ArrowDown')
    box(root).dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', isComposing: true, bubbles: true, cancelable: true }))
    await type(key, 'total')
    key.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', isComposing: true, bubbles: true, cancelable: true }))
    await nextTick()

    expect(chosen).toEqual([])
  })
})

describe('sources given anew', () => {
  // Fails without: the active row let go when the rows change, so Enter never chooses a row the person did not reach.
  it('lets the active row go when the sources change', async () => {
    const held = reactive({ sources: sourcesFor(line, 'write') })
    const chosen: string[] = []
    const { root } = mount({ render: () => h(ValueList, { id: 'prompt', sources: held.sources, at: null, onChoose: (path: string) => chosen.push(path) }) })
    await nextTick()

    await press(box(root), 'ArrowDown')
    await press(box(root), 'ArrowDown')
    held.sources = sourcesFor(line, 'sort')
    await nextTick()
    await press(box(root), 'Enter')

    expect(chosen).toEqual([])
    expect(box(root).getAttribute('aria-activedescendant')).toBeNull()
  })
})

describe('a node named as a source', () => {
  // Fails without: each source's parts named by its place in the list, so a node named input is not the run's input.
  it('keeps the key of a node named input apart from the run input', async () => {
    const graph: Graph = {
      nodes: [givingNode('start', 'trigger.manual', undefined, true), givingNode('input', 'agent', undefined), givingNode('write', 'agent', AGENT)],
      edges: [link('start', 'input'), link('input', 'write')],
    }
    const { root, chosen } = await shown(sourcesFor(graph, 'write'))
    const ids = [...root.querySelectorAll('[id]')].map((element) => element.id)
    const keyOf = (heading: string): HTMLInputElement =>
      [...root.querySelectorAll<HTMLElement>('[role="group"]')].find((group) => group.firstElementChild?.textContent === heading)!.querySelector('input')!

    await type(keyOf('input, an agent'), 'total')
    ;[...keyOf('input, an agent').closest('[role="group"]')!.querySelectorAll('button')].at(-1)!.click()

    expect(new Set(ids).size).toBe(ids.length)
    expect(keyOf('What this run is given').value).toBe('')
    expect(chosen).toEqual(['nodes.input.total'])
  })
})

describe('the focus leaving the list', () => {
  // Fails without: the list closed when the focus goes out of it, as Escape closes it.
  it('closes when the focus moves to something outside it', async () => {
    const outside = document.createElement('button')
    document.body.append(outside)
    const { closed } = await shown(sourcesFor(line, 'write'))

    outside.focus()
    await nextTick()

    expect(closed()).toBe(1)
  })

  // Fails without: a press outside, which leaves the focus nowhere, closing the list.
  it('closes when the focus goes to nothing', async () => {
    const { root, closed } = await shown(sourcesFor(line, 'write'))

    box(root).blur()
    await nextTick()

    expect(closed()).toBe(1)
  })

  // Fails without: the focus kept in the list by a press on its words, so such a press does not close it.
  it('keeps the focus on a press on its own words', async () => {
    const { root, closed } = await shown(sourcesFor(line, 'write'))
    const press = new MouseEvent('mousedown', { bubbles: true, cancelable: true })

    root.querySelector('p')!.dispatchEvent(press)

    expect(press.defaultPrevented).toBe(true)
    expect(closed()).toBe(0)
  })

  // Fails without: no close after a choice, so the field does not leave as words the braces a value took the place of.
  it('does not close after a row is chosen and the focus moves on', async () => {
    const outside = document.createElement('button')
    document.body.append(outside)
    const { root, chosen, closed } = await shown(sourcesFor(line, 'write'))

    root.querySelectorAll<HTMLElement>('[role="option"]')[0]!.click()
    outside.focus()
    await nextTick()

    expect(chosen).toEqual(['input.order'])
    expect(closed()).toBe(0)
  })
})

describe('the window losing the focus', () => {
  // Fails without: the list kept open when the whole window loses the focus, so it is there when the person comes back.
  it('stays open', async () => {
    const { root, closed } = await shown(sourcesFor(line, 'write'))
    const hasFocus = vi.spyOn(document, 'hasFocus').mockReturnValue(false)

    box(root).blur()
    await nextTick()
    hasFocus.mockRestore()

    expect(closed()).toBe(0)
  })
})

describe('a press inside the list', () => {
  const crm = (): Source[] => sourcesFor(silent(givingNode('start', 'trigger.manual', [{ path: 'order', type: 'string' }], true)), 'write')

  // Fails without: a press inside the list kept from closing it, where the engine blurs the box and focuses nothing.
  it('uses the key when its button is pressed in an engine that focuses no button', async () => {
    const { root, chosen, closed } = await shown(crm())
    const key = root.querySelector<HTMLInputElement>('[id="prompt-key-1"]')!
    key.focus()
    await type(key, 'total')

    button(root, 'Use this key').dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }))
    key.blur()
    await nextTick()

    expect(closed()).toBe(0)

    window.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }))
    button(root, 'Use this key').click()

    expect(chosen).toEqual(['nodes.crm.total'])
  })

  // Fails without: the press let go on mouseup, so a later loss of the focus closes the list again.
  it('closes again on a loss of the focus after the press is let go', async () => {
    const { root, closed } = await shown(crm())

    root.querySelector('p')!.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }))
    window.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }))
    box(root).blur()
    await nextTick()

    expect(closed()).toBe(1)
  })
})

describe('the list as a whole', () => {
  // Fails without: a source's heading naming its listbox alone, so it is not said twice.
  it('names each list of rows by its heading once', async () => {
    const { root } = await shown(sourcesFor(line, 'write'))
    const named = [...root.querySelectorAll('[role="group"], [role="listbox"]')].map((one) => one.getAttribute('aria-labelledby')).filter((id) => id !== null)

    expect(named.length).toBeGreaterThan(0)
    expect(new Set(named).size).toBe(named.length)
  })

  // Fails without: the mouseup listener of a press inside the list taken away when the list goes.
  it('takes its mouseup listener away when it goes during a press', async () => {
    const { root } = await shown(sourcesFor(line, 'write'))
    const removed = vi.spyOn(window, 'removeEventListener')

    root.querySelector('[role="option"]')!.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }))
    unmount()

    expect(removed.mock.calls.some(([type]) => type === 'mouseup')).toBe(true)
    removed.mockRestore()
  })
})

describe('the list of values for a field', () => {
  /** A line whose agent `sort` gives a text, a whole number and a list of texts, opened at `write` for the field. */
  const typed: Graph = {
    nodes: [
      givingNode('start', 'trigger.manual', [], true),
      givingNode('sort', 'agent', [{ path: 'title', type: 'string' }, { path: 'count', type: 'integer' }, { path: 'tags', type: 'string', list: true }]),
      givingNode('write', 'agent', AGENT),
    ],
    edges: [link('start', 'sort'), link('sort', 'write')],
  }
  const TAGS = inputField('tags', { list: true })
  const own = (): Source[] => sourcesFor(typed, 'write').filter((source) => source.key === 'sort')
  const pale = (root: HTMLElement): string[] => [...root.querySelectorAll('[role="option"][aria-disabled="true"]')].map((row) => row.firstElementChild!.textContent!)
  const rowOf = (root: HTMLElement, words: string): HTMLElement => [...root.querySelectorAll<HTMLElement>('[role="option"]')].find((row) => row.firstElementChild!.textContent === words)!

  // Fails without: a value of another type than the field's shown pale, in its place among the rest.
  it('marks the values of another type than the field', async () => {
    const { root } = await shown(own(), TAGS)

    expect(pale(root)).toEqual(['title', 'count'])
  })

  // Fails without: a pale value chosen by a press.
  it('chooses no pale value by a press, and stays open', async () => {
    const { root, chosen, closed } = await shown(own(), TAGS)
    rowOf(root, 'count').click()

    expect(chosen).toEqual([])
    expect(closed()).toBe(0)

    rowOf(root, 'tags').click()

    expect(chosen).toEqual(['nodes.sort.tags'])
  })

  // Fails without: a pale value chosen by Enter where the arrows stand at it.
  it('chooses no pale value by Enter', async () => {
    const { root, chosen } = await shown(own(), TAGS)
    await press(box(root), 'ArrowDown')
    await press(box(root), 'Enter')

    expect(chosen).toEqual([])

    await press(box(root), 'ArrowDown')
    await press(box(root), 'ArrowDown')
    await press(box(root), 'Enter')

    expect(chosen).toEqual(['nodes.sort.tags'])
  })

  // Fails without: every value offered as it is where no field is given.
  it('marks none with no field', async () => {
    const { root } = await shown(own())

    expect(pale(root)).toEqual([])
  })

  // Fails without: a value of a known type that is no list shown pale where a list is asked for, and one of no known type left to choose.
  it('lets a list be chosen where one is asked for, or a value of no known type', async () => {
    const { root, chosen } = await shown(sourcesFor(NEWS, 'each_item').filter((source) => source.key === 'pick_news'), undefined, true)

    expect(pale(root)).toEqual(['text', 'structured', 'turns'])
    rowOf(root, 'text').click()
    rowOf(root, 'structured › stories').click()

    expect(chosen).toEqual(['nodes.pick_news.structured.stories'])
  })
})
