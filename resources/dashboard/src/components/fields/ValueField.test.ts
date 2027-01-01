import { describe, expect, it } from 'vitest'
import { h, reactive } from 'vue'
import { describing, mountsApps, press, settle, words } from '../../testing'
import type { Field } from '../../types'
import { NEWS, NEWS_PASSED_ROUND } from '../../values/testing'
import ValueField from './ValueField.vue'

const LIST: Field = { key: 'list', label: 'The list', kind: 'value', only: 'list' }
const GIVES: Field = { key: 'gives', label: 'Each item gives', kind: 'value', from: 'loop' }
const STORIES = 'nodes.pick_news.structured.stories'

const { mount } = mountsApps()

async function drawn(
  field: Field,
  value: unknown,
  more: { problems?: string[]; graph?: typeof NEWS; help?: string } = {},
): Promise<{ root: HTMLElement; sent: unknown[] }> {
  const held = reactive<{ value: unknown }>({ value })
  const sent: unknown[] = []
  const { root } = mount({
    render: () =>
      h(ValueField, {
        field,
        value: held.value,
        id: 'one',
        describedBy: more.help === undefined ? '' : 'one-help',
        nodeId: 'each_item',
        help: more.help ?? null,
        changed: null,
        graph: more.graph ?? NEWS,
        problems: more.problems ?? [],
        onUpdate: (next: unknown) => {
          sent.push(next)
          held.value = next
        },
      }),
  })
  await settle()

  return { root, sent }
}

const choice = (root: HTMLElement): HTMLButtonElement => root.querySelector<HTMLButtonElement>('button#one')!
const options = (root: HTMLElement): HTMLElement[] => [...root.querySelectorAll<HTMLElement>('[role="option"]')]
const nameOf = (control: HTMLElement): string =>
  words(document.getElementById(control.getAttribute('aria-labelledby')!.split(' ')[0]!))
const headings = (root: HTMLElement): string[] =>
  [...root.querySelectorAll<HTMLElement>('[role="listbox"]')].map(nameOf)
const offered = (root: HTMLElement): string[] =>
  options(root)
    .filter((row) => row.getAttribute('aria-disabled') === null)
    .map((row) => words(row.firstElementChild))

async function open(root: HTMLElement): Promise<void> {
  choice(root).click()
  await settle()
}

describe('ValueField', () => {
  // Fails without: a row chosen stored as its bare path, under the field's own label.
  it('stores the bare path of the value chosen', async () => {
    const { root, sent } = await drawn(LIST, undefined)

    expect(nameOf(choice(root))).toBe('The list')
    await open(root)
    options(root).find((row) => words(row).startsWith('structured › stories'))!.click()
    await settle()

    expect(sent).toEqual([STORIES])
  })

  // Fails without: the key taken out of the config when the value is taken out.
  it('stores no key once the value is taken out', async () => {
    const { root, sent } = await drawn(LIST, STORIES)

    root.querySelector<HTMLButtonElement>('button[aria-label="Remove pick_news › structured › stories"]')!.click()
    await settle()

    expect(sent).toEqual([undefined])
    expect(words(choice(root))).toBe('Choose a value')
  })

  // Fails without: `only` and `from` of the field handed to the choice.
  it('offers lists alone, or what the loop holds, as the field says', async () => {
    const { root } = await drawn(LIST, undefined)
    await open(root)

    const lists = ['structured › stories', 'structured › tags', 'tool_calls']

    // Once under its own node, once as the step before.
    expect(offered(root)).toEqual([...lists, ...lists])

    const { root: gives } = await drawn(GIVES, undefined)
    await open(gives)

    expect(headings(gives)).toEqual(['each_item, a for each', 'summarize, an agent', 'translate, an agent'])
  })

  // Fails without: the note under the help that some items give nothing, the step in code, and the choice described by it.
  it('says under its help that not every item passes the step chosen', async () => {
    const { root } = await drawn(GIVES, 'nodes.translate.text', { graph: NEWS_PASSED_ROUND, help: 'A value of the steps.' })
    const line = 'Not every item passes translate. An item that does not gives nothing to results.'

    expect([...root.querySelectorAll('p')].map(words)).toEqual(['A value of the steps.', line])
    expect(words(root.querySelector('p code'))).toBe('translate')
    expect(describing(root, choice(root))).toContain(line)
  })

  // Fails without: the note kept from a step that every item passes, and from what the loop itself gives an item.
  it.each([
    ['a step of a straight loop', 'nodes.translate.text', NEWS],
    ['a step before the ways part', 'nodes.summarize.text', NEWS_PASSED_ROUND],
    ['the item', 'nodes.each_item.item', NEWS_PASSED_ROUND],
  ])('says nothing of items under %s', async (_, path, graph) => {
    const { root } = await drawn(GIVES, path, { graph })

    expect(root.querySelector('p')).toBeNull()
  })

  // Fails without: the sentence of a value that is gone under the choice, and the choice described by it before its help.
  it('says under the choice that its value is gone', async () => {
    const line = 'Reads pick_news › news, and pick_news gives no news'
    const problems = ['reads nodes.pick_news.news, and pick_news gives no news', 'at_most must be a whole number']
    const { root } = await drawn(LIST, 'nodes.pick_news.news', { problems, help: 'The list it reads.' })

    expect(words(root.querySelector('[role="alert"]'))).toBe(line)
    expect(describing(root, choice(root))).toContain(`${line} The list it reads.`)
  })

  // Fails without: the sentence of a loop's setting, which begins with the setting's key, or the one of a wrong side.
  it.each([
    ['list reads nodes.pick_news.text, which is no list', 'Reads pick_news › text, which is no list'],
    ['reads nodes.pick_news.text, which each_item gives when its loop has ended', 'Reads pick_news › text, which each_item gives when its loop has ended'],
    ['gives reads nodes.pick_news.text, which no step of the loop each_item gives', undefined],
  ])('says at the field what is wrong with its value: %s', async (problem, line) => {
    const { root } = await drawn(LIST, 'nodes.pick_news.text', { problems: [problem] })

    expect(root.querySelector('[role="alert"]')?.textContent).toBe(line)
  })

  // Fails without: the sentence of a setting that holds no path, under a choice drawn at fault.
  it('says at the field that it needs a value', async () => {
    const problems = ['list must be a path of the run', 'at_most must be a whole number']
    const { root } = await drawn(LIST, undefined, { problems })

    expect(words(root.querySelector('[role="alert"]'))).toBe('list must be a path of the run')
    expect(choice(root).classList).toContain('border-fail')
  })

  // Fails without: a stored value that is no path shown as stored, and taken out in one press.
  it('shows a stored value that is no path as stored, and starts again', async () => {
    const { root, sent } = await drawn(LIST, ['a'])

    expect(root.querySelector('pre')!.textContent).toContain('"a"')
    await press(root, 'Start again')

    expect(sent).toEqual([undefined])
    expect(words(choice(root))).toBe('Choose a value')
  })
})
