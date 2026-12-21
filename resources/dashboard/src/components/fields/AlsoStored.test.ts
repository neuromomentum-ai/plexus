import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import AlsoStored from './AlsoStored.vue'
import type { StoredEntry } from './values'

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

type Group = { help: string; entries: StoredEntry[] }

async function shown(entries: StoredEntry[], help: string | null, more: Group[] = [], readOnly = false): Promise<{ root: HTMLElement; removed: string[][] }> {
  const root = document.createElement('div')
  document.body.append(root)
  const removed: string[][] = []
  app = createApp({ render: () => h(AlsoStored, { id: 'also', label: 'Also stored in this node', help, entries, more, onRemove: (path: string[]) => removed.push(path), readOnly }) })
  app.mount(root)
  await nextTick()

  return { root, removed }
}

const buttons = (root: HTMLElement, words: string): HTMLButtonElement[] => [...root.querySelectorAll('button')].filter((one) => one.textContent?.trim() === words)
const button = (root: HTMLElement, words: string): HTMLButtonElement => buttons(root, words)[0]!
const describing = (root: HTMLElement, control: Element): string =>
  (control.getAttribute('aria-describedby') ?? '')
    .split(' ')
    .map((id) => root.querySelector(`[id="${id}"]`)?.textContent ?? '')
    .join(' ')

describe('AlsoStored', () => {
  // Fails without: the list left undrawn where nothing is to be shown, heading and all.
  it('draws nothing with no entry', async () => {
    const { root } = await shown([], 'Keys.', [{ help: 'Settings.', entries: [] }])

    expect(root.textContent).toBe('')
  })

  // Fails without: each entry shown by its path and its value on one line, with nothing to type in.
  it('shows each entry by its path and its value as JSON on one line, read only', async () => {
    const { root } = await shown([{ path: ['options', 'thinking'], value: { type: 'enabled', budget_tokens: 2000 } }], 'Settings.')

    expect(root.querySelector('input, textarea, select, [contenteditable]')).toBeNull()
    expect(root.textContent).toContain('Also stored in this node')
    expect(root.textContent).toContain('options › thinking')
    expect(root.textContent).toContain('{"type":"enabled","budget_tokens":2000}')
  })

  // Fails without: an entry's path and its value on one line, its reason and its Remove under them.
  it('draws the path and the value on one line, the reason and Remove under it', async () => {
    const { root } = await shown([{ path: ['temperature'], value: 0.7, why: 'No model is chosen, so it is not sent.' }], null)
    const path = [...root.querySelectorAll('code')].find((one) => one.textContent?.trim() === 'temperature')!
    const line = path.parentElement!
    const why = [...root.querySelectorAll('p')].find((one) => one.textContent?.trim() === 'No model is chosen, so it is not sent.')!

    expect(line.textContent?.replace(/\s+/g, '')).toBe('temperature0.7')
    expect(line.compareDocumentPosition(why) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(why.compareDocumentPosition(button(root, 'Remove temperature')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })

  // Fails without: the button naming what it removes and the reason and the help tied to it for a screen reader.
  it('ties the reason and the help to the button that removes the entry, and emits its path', async () => {
    const { root, removed } = await shown([{ path: ['temperature'], value: 0.7, why: 'gpt-5-mini takes no temperature, so it is not sent.' }], null, [{ help: 'Keys.', entries: [{ path: ['note'], value: 1 }] }])

    expect(describing(root, button(root, 'Remove temperature'))).toContain('gpt-5-mini takes no temperature, so it is not sent.')
    expect(describing(root, button(root, 'Remove note'))).toContain('Keys.')
    button(root, 'Remove note').click()

    expect(removed).toEqual([['note']])
  })

  // Fails without: read only drawing the list with no Remove button, where the list is only to be read.
  it('draws no button when it is read only', async () => {
    const { root } = await shown([{ path: ['note'], value: 1, why: 'Kept.' }], 'Keys.', [], true)

    expect(root.querySelector('button')).toBeNull()
    expect(root.textContent).toContain('note')
    expect(root.textContent).toContain('Kept.')
  })

  // Fails without: focus moved on to the button that takes the place of the one removed, so a keyboard is not left nowhere.
  it('moves focus to the next button once an entry is removed', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const held = reactive({ entries: [{ path: ['a'], value: 1 }, { path: ['b'], value: 2 }] as StoredEntry[] })
    app = createApp({ render: () => h(AlsoStored, { id: 'also', label: 'Also stored in this node', help: 'Keys.', entries: held.entries, onRemove: (path: string[]) => (held.entries = held.entries.filter((entry) => entry.path[0] !== path[0])) }) })
    app.mount(root)
    await nextTick()

    button(root, 'Remove a').focus()
    button(root, 'Remove a').click()
    await nextTick()
    await nextTick()

    expect(document.activeElement).toBe(button(root, 'Remove b'))
  })

  // Fails without: a group's help drawn only over a group that has an entry, in the order the groups are given.
  it('says the help of each group that has an entry, in order', async () => {
    const { root } = await shown([], null, [
      { help: 'Keys.', entries: [] },
      { help: 'Settings.', entries: [{ path: ['options', 'foo'], value: 'x' }] },
    ])

    expect(root.textContent).not.toContain('Keys.')
    expect(root.textContent).toContain('Settings.')
  })

  // Fails without: the entry emitted with its path, so Remove tells apart two entries of one path.
  it('emits the entry removed of two of one path', async () => {
    const root = document.createElement('div')
    document.body.append(root)
    const first: StoredEntry = { path: ['tags', 'each item', 'format'], value: 'date' }
    const second: StoredEntry = { path: ['tags', 'each item', 'format'], value: 'email' }
    const held = reactive({ entries: [first, second] })
    const removed: StoredEntry[] = []
    app = createApp({
      render: () =>
        h(AlsoStored, {
          id: 'also',
          label: 'Also stored in this answer',
          help: null,
          entries: held.entries,
          onRemove: (_path: string[], entry: StoredEntry) => {
            removed.push(entry)
            held.entries = held.entries.filter((one) => one.value !== entry.value)
          },
        }),
    })
    app.mount(root)
    await nextTick()

    buttons(root, 'Remove tags › each item › format')[1]!.click()
    await nextTick()

    expect(removed.map((entry) => entry.value)).toEqual(['email'])
    expect([...root.querySelectorAll('li')].map((card) => card.textContent)).toEqual([expect.stringContaining('"date"')])
  })
})
