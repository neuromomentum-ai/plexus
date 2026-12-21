import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import newsFile from '../../../../tests/fixtures/forms/news-answer.json?raw'
import AnswerLines from './AnswerLines.vue'

const news = JSON.parse(newsFile) as { schema: Record<string, unknown>; lines: { path: string; words: string }[] }

let app: App | null = null

afterEach(() => {
  app?.unmount()
  app = null
  document.body.innerHTML = ''
})

async function shown(value: unknown): Promise<HTMLElement> {
  const root = document.createElement('div')
  document.body.append(root)
  app = createApp({ render: () => h(AnswerLines, { value }) })
  app.mount(root)
  await nextTick()

  return root
}

const items = (root: HTMLElement): { path: string; words: string }[] =>
  [...root.querySelectorAll('li')].map((one) => ({ path: one.querySelector('code')!.textContent!.trim(), words: one.querySelector('span')!.textContent!.trim() }))

describe('AnswerLines', () => {
  // Fails without: each field of the news answer said by its path and its type in words, depth first.
  it('says the news answer a line a field', async () => {
    const root = await shown(news.schema)

    expect(items(root)).toEqual(news.lines)
  })

  // Fails without: a field's values and its sentence said with it, and a field with neither said as its type alone.
  it('says the values of a field and what it is', async () => {
    const root = await shown({ type: 'object', properties: { kind: { type: 'string', enum: ['answer', 'decline'], description: 'How it ends.' }, note: { type: 'string' } }, required: ['kind'] })

    expect(root.textContent).toContain('kind')
    expect(root.textContent).toContain('Text, required, one of answer, decline')
    expect(root.textContent).toContain('How it ends.')
    expect(root.textContent).toContain('Text')
    expect(root.querySelectorAll('li')).toHaveLength(2)
    expect(root.textContent?.match(/How it ends\./g)).toHaveLength(1)
  })

  // Fails without: the keys the rows do not draw listed under their own label, read only.
  it('lists the keys kept beside the rows with no button', async () => {
    const root = await shown({ type: 'object', additionalProperties: false, properties: { text: { type: 'string', format: 'date' } }, required: ['text'] })

    expect(root.textContent).toContain('Also stored in this answer')
    expect(root.textContent).toContain('additionalProperties')
    expect(root.textContent).toContain('text › format')
    expect(root.querySelector('button')).toBeNull()
  })

  // Fails without: an answer the rows cannot draw shown as stored, with the reason as a sentence.
  it('shows an answer the rows cannot draw as stored, with the reason', async () => {
    const root = await shown({ type: 'object', properties: { when: { anyOf: [{ type: 'string' }, { type: 'number' }] } } })

    expect(root.textContent).toContain('Rows cannot draw this setting as it is stored.')
    expect(root.textContent).toContain('The property when holds anyOf.')
    expect(root.querySelector('pre')?.textContent).toContain('"anyOf"')
    expect(root.querySelector('button')).toBeNull()
  })
})
