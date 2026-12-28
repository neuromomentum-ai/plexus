import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { AnchorStub, configuredAt, flush, mountsApps, NO_ANSWERS, settle, words } from '../testing'
import KnowledgeBase from './KnowledgeBase.vue'

vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const { mount } = mountsApps()

beforeEach(() => configuredAt())

afterEach(() => {
  vi.unstubAllGlobals()
})

const MESSAGE = { message: 'As the server says it.' }
const document = (id: number, name: string) => ({ id, name, text: 'Text.', bytes: 5, stamp: 7 })
const BASE = {
  base: { id: 2, name: 'harbour', description: null, documents: 2, bytes: 10, stamp: 7, saved_at: null, author: null, contents: [document(1, 'One.md'), document(2, 'Two.md')], versions: [] },
  can: { edit: true },
}

/** The page after "Move down" of its first document, answered so; every later reading of the base fails, so that a quiet one leaves the list and a loud one does not. */
async function moved(status: number, body: unknown) {
  let reads = 0
  const answer = async (_path: string, init?: RequestInit): Promise<Response> => {
    if (init?.method !== 'PUT') {
      reads += 1

      return reads === 1 ? new Response(JSON.stringify(BASE), { status: 200 }) : new Response(null, { status: 500 })
    }

    if (status === 0) {
      throw new TypeError('Failed to fetch')
    }

    return new Response(typeof body === 'string' ? body : JSON.stringify(body), { status })
  }
  vi.stubGlobal('fetch', vi.fn(answer))
  const { root } = mount(defineComponent({ setup: () => () => h(KnowledgeBase, { name: 'harbour' }) }), { before: (app) => app.component('RouterLink', AnchorStub) })
  await flush()
  await settle()
  root.querySelector<HTMLElement>('[data-move="1-down"]')!.click()
  await flush()
  await settle()
  await flush()
  const alert = root.querySelector('#base-documents')?.closest('section')?.querySelector('[role="alert"]') ?? null

  return { alert: alert === null ? null : words(alert), said: root.textContent!.includes('One.md is now 2 of 2.'), reread: reads === 2, list: root.querySelector('ol') !== null }
}

// Fails without: any success read as a move, whatever 2xx it came with and whatever its body, and the base read again quietly.
it.each([
  [200, { written: {} }],
  [200, null],
  [201, {}],
])('has moved the document after a %i, %j', async (status, body) => {
  expect(await moved(status, body)).toEqual({ alert: null, said: true, reread: true, list: true })
})

// Fails without: a base that is gone read again loudly, so that the page says it is missing.
it('reads a base that is gone again loudly', async () => {
  expect(await moved(404, MESSAGE)).toEqual({ alert: null, said: false, reread: true, list: false })
})

// Fails without: an answer that could not be read, no answer or a refusal, each in its own words, and only those that may have moved it, or are stale, read again.
it.each<readonly [number, unknown, string, boolean]>([
  [200, '<html></html>', 'The answer could not be read: the order may be saved. It is read again as it is now.', true],
  [201, '', 'The answer could not be read: the order may be saved. It is read again as it is now.', true],
  [401, null, 'Your session has ended: reload the page to save.', false],
  [403, MESSAGE, 'You may not write the library of knowledge.', false],
  [409, { message: 'This knowledge base has been changed since you opened it: read it again before you save.' }, 'The documents of this base have changed since you opened it. They are read again as they are now: nothing was moved.', true],
  [409, MESSAGE, 'As the server says it.', false],
  [409, null, 'The order could not be saved.', false],
  [422, { ...MESSAGE, problems: { order: ['order must name each document once'] } }, 'order must name each document once', false],
  [422, null, 'The order could not be saved.', false],
  ...NO_ANSWERS.map(([status, body]) => [status, body, 'No answer came: the order may have been saved. This page reads it again.', true] as const),
])('says of a %i, %j why nothing is moved', async (status, body, alert, reread) => {
  expect(await moved(status, body)).toEqual({ alert, said: false, reread, list: true })
})
