import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { type Component, defineComponent, h, ref } from 'vue'
import { push } from '../drafts/testing'
import { FILE_REFUSALS } from '../knowledge/files'
import { REFUSED } from '../skills/write'
import { button, configuredAt, control, DELETE_UNANSWERED, flush, mountsApps, NO_ANSWERS, settle, type, words } from '../testing'
import DeleteKnowledge from './DeleteKnowledge.vue'
import DeleteSkill from './DeleteSkill.vue'
import MakeToken from './MakeToken.vue'
import NewFlow from './NewFlow.vue'
import RenameKnowledge from './RenameKnowledge.vue'
import UploadFiles from './UploadFiles.vue'

vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const { mount } = mountsApps()

beforeEach(() => {
  configuredAt()
  push.mockReset()
})

afterEach(() => {
  vi.unstubAllGlobals()
})

type Row = readonly [number, unknown, string | null]

const MESSAGE = { message: 'As the server says it.' }
/** An answer that is no JSON. */
const HTML = '<html></html>'

/** Opens the dialog, lets `fill` type into it, and presses `submit` with one answer to give: 0 is a request that never came back. */
async function sent(dialog: Component, given: Record<string, unknown>, open: unknown[], submit: string, status: number, body: unknown, fill: (root: HTMLElement) => Promise<void> = async () => {}) {
  const answer = async (): Promise<Response> => {
    if (status === 0) {
      throw new TypeError('Failed to fetch')
    }

    return new Response(typeof body === 'string' ? body : JSON.stringify(body), { status })
  }
  const fetched = vi.fn(answer)
  vi.stubGlobal('fetch', fetched)
  const opened = ref<{ open: (...of: unknown[]) => Promise<void> } | null>(null)
  const { root } = mount(defineComponent({ setup: () => () => h(dialog, { ref: opened, ...given }) }))
  await opened.value!.open(...open)
  await fill(root)
  button(root, submit).form!.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush()
  await settle()
  expect(fetched).toHaveBeenCalledTimes(1)

  const said = (role: string): string | null => {
    const line = root.querySelector(`[role="${role}"]`)

    return line === null ? null : words(line)
  }

  return { root, said }
}

describe('MakeToken', () => {
  const TOKEN = `plx_${'a'.repeat(40)}`
  const ENDED = 'Your session has ended: reload the page to make it.'
  const LOST = 'No answer came: the token may have been made. Look at the list before making it again.'
  const NOT_MADE = 'The token could not be made.'

  async function made(status: number, body: unknown) {
    const emitted: string[] = []
    const heard = { slug: 'news', onMade: () => emitted.push('made'), onFailed: () => emitted.push('failed') }
    const { root, said } = await sent(MakeToken, heard, [], 'Make the token', status, body, (form) => type(control(form, 'Name'), 'ci'))

    return { token: root.querySelector('code')?.textContent ?? null, alert: said('alert'), emitted }
  }

  // Fails without: any success read as the 201 of a made token, whatever 2xx it came with.
  it.each([200, 201, 202])('shows the token of a %i', async (status) => {
    expect(await made(status, { made: null, token: TOKEN })).toEqual({ token: TOKEN, alert: null, emitted: [] })
  })

  // Fails without: a success that gives no token, or cannot be read, said as one that may have been made; or a refusal in its own words.
  it.each<Row>([
    [200, {}, LOST],
    [201, {}, LOST],
    [201, null, LOST],
    [201, HTML, LOST],
    [401, null, ENDED],
    [419, MESSAGE, ENDED],
    [403, MESSAGE, "You may not make or delete this flow's tokens."],
    [404, MESSAGE, 'The flow is no longer here.'],
    [409, MESSAGE, NOT_MADE],
    [413, null, NOT_MADE],
    [422, MESSAGE, 'As the server says it.'],
    [422, null, NOT_MADE],
    [429, MESSAGE, NOT_MADE],
    ...NO_ANSWERS.map(([status, body]) => [status, body, LOST] as const),
  ])('says of a %i, %j why there is no token', async (status, body, alert) => {
    expect(await made(status, body)).toEqual({ token: null, alert, emitted: ['failed'] })
  })
})

describe('NewFlow', () => {
  const LOST = 'No answer came: the flow may have been made. Look at the flows before making it again.'
  const NOT_MADE = 'The flow could not be made.'
  const ENDED = 'Your session has ended: reload the page to make a flow.'
  const made = (status: number, body: unknown) => sent(NewFlow, {}, [], 'Make the flow', status, body, (form) => type(control(form, 'Name'), 'Demo'))

  // Fails without: any success read as the 201 of a made flow, whatever 2xx it came with.
  it.each([200, 201, 202])('goes to the flow of a %i', async (status) => {
    await made(status, { flow: { slug: 'demo', name: 'Demo' }, version: { id: 3, number: 1, state: 'draft' } })

    expect(push).toHaveBeenCalledTimes(1)
  })

  // Fails without: a success that names no flow, or cannot be read, said as one that may have been made; or a refusal in its own words.
  it.each<Row>([
    [200, {}, LOST],
    [201, {}, LOST],
    [201, null, LOST],
    [201, { version: { number: 1 } }, LOST],
    [201, HTML, LOST],
    [401, null, ENDED],
    [419, MESSAGE, ENDED],
    [403, MESSAGE, 'You may not make a flow.'],
    [404, null, NOT_MADE],
    [409, MESSAGE, 'As the server says it.'],
    [413, null, NOT_MADE],
    [422, MESSAGE, 'As the server says it.'],
    [422, null, NOT_MADE],
    [429, MESSAGE, 'As the server says it.'],
    ...NO_ANSWERS.map(([status, body]) => [status, body, LOST] as const),
  ])('says of a %i, %j why there is no flow', async (status, body, says) => {
    expect((await made(status, body)).said('status')).toBe(says)
    expect(push).not.toHaveBeenCalled()
  })
})

describe('DeleteSkill', () => {
  const ENDED = 'Your session has ended: reload the page to delete the skill.'
  const NOT_DELETED = 'The skill could not be deleted.'

  async function deleted(status: number, body: unknown) {
    const emitted: string[] = []
    const { said } = await sent(DeleteSkill, { onDeleted: (name: string) => emitted.push(name) }, ['refunds', 0, 7], 'Delete the skill', status, body)

    return { alert: said('alert'), emitted }
  }

  // Fails without: a skill deleted, by this press or another's, told to the page; or any success read as the 200 of a delete.
  it.each([
    [200, { deleted: true }],
    [202, { deleted: true }],
    [404, null],
    [409, { message: REFUSED.filesSkill }],
  ])('is deleted by a %i, %j', async (status, body) => {
    expect(await deleted(status, body)).toEqual({ alert: null, emitted: ['refunds'] })
  })

  // Fails without: a success that says nothing of the delete said as one that may have been made, or a refusal in its own words.
  it.each<Row>([
    [200, {}, DELETE_UNANSWERED],
    [200, null, DELETE_UNANSWERED],
    [201, {}, DELETE_UNANSWERED],
    [200, HTML, DELETE_UNANSWERED],
    [401, null, ENDED],
    [419, MESSAGE, ENDED],
    [403, MESSAGE, 'You may not write a skill.'],
    [409, MESSAGE, 'As the server says it.'],
    [409, null, NOT_DELETED],
    [413, MESSAGE, NOT_DELETED],
    [422, MESSAGE, 'As the server says it.'],
    [422, null, NOT_DELETED],
    [429, MESSAGE, NOT_DELETED],
    ...NO_ANSWERS.map(([status, body]) => [status, body, DELETE_UNANSWERED] as const),
  ])('says of a %i, %j why it is not deleted', async (status, body, alert) => {
    expect(await deleted(status, body)).toEqual({ alert, emitted: [] })
  })
})

const NOT_ALLOWED = 'You may not write the library of knowledge.'

describe('UploadFiles', () => {
  const LOST = 'No answer came: the documents may have been added. Look at the knowledge base before adding them again.'
  const UNREAD = 'The answer could not be read: the documents may be added. Read the knowledge base again before you add them again.'
  const NOT_ADDED = 'The documents could not be added.'
  const ENDED = 'Your session has ended: reload the page to save.'

  async function added(status: number, body: unknown) {
    const emitted: number[] = []
    const { root, said } = await sent(UploadFiles, { onAdded: (count: number) => emitted.push(count) }, [{ name: 'harbour', held: [] }], 'Add 2 documents', status, body, async (form) => {
      const picker = form.querySelector<HTMLInputElement>('input[type="file"]')!
      Object.defineProperty(picker, 'files', { configurable: true, value: [new File(['One.'], 'One.md'), new File(['Two.'], 'Two.md')] })
      picker.dispatchEvent(new Event('change'))
      await flush()
      await settle()
    })

    return { alert: said('alert'), refused: [...root.querySelectorAll('li > span')].map((line) => words(line)), emitted }
  }

  // Fails without: any success read as documents added, whatever 2xx it came with and whatever its body.
  it.each([
    [200, {}],
    [201, { written: {} }],
    [201, null],
    [202, {}],
  ])('has added the files after a %i, %j', async (status, body) => {
    expect(await added(status, body)).toEqual({ alert: null, refused: [], emitted: [2] })
  })

  // Fails without: an answer that could not be read, no answer or a refusal, each in its own words.
  it.each<Row>([
    [200, HTML, UNREAD],
    [201, HTML, UNREAD],
    [201, '', UNREAD],
    [401, null, ENDED],
    [419, MESSAGE, ENDED],
    [403, MESSAGE, NOT_ALLOWED],
    [404, MESSAGE, 'This knowledge base has been deleted since you opened it: nothing is added.'],
    [409, MESSAGE, 'As the server says it.'],
    [409, null, NOT_ADDED],
    [413, HTML, 'The files are too large together for one request: nothing is added. Choose fewer at a time.'],
    [422, MESSAGE, 'As the server says it.'],
    [422, null, NOT_ADDED],
    ...NO_ANSWERS.map(([status, body]) => [status, body, LOST] as const),
  ])('says of a %i, %j why nothing is added', async (status, body, alert) => {
    expect(await added(status, body)).toEqual({ alert, refused: [], emitted: [] })
  })

  // Fails without: a problem of a file said under the file its place names.
  it('says what the server refused of a file under that file', async () => {
    const problems = { 1: { text: ['text must not be blank'] } }

    expect(await added(422, { ...MESSAGE, problems })).toMatchObject({ refused: [FILE_REFUSALS.empty], emitted: [] })
  })
})

describe('RenameKnowledge', () => {
  const STALE = 'This knowledge base has been changed since you opened it: read it again before you save.'
  const NOT_RENAMED = 'It could not be renamed.'
  const ENDED = 'Your session has ended: reload the page to rename.'

  async function renamed(status: number, body: unknown) {
    const emitted: string[] = []
    const { root, said } = await sent(RenameKnowledge, { onRenamed: (_old: string, now: string) => emitted.push(now) }, [{ id: 4, name: 'Pricing & FAQ', stamp: 7 }], 'Rename the knowledge base', status, body, (form) => type(control(form, 'Name'), 'pricing-faq'))

    return { alert: said('alert'), again: button(root, 'Read it again') !== undefined, emitted }
  }

  // Fails without: any success read as a rename, under the name the server wrote or else the one typed.
  it.each([
    [200, { written: { name: 'pricing' } }, 'pricing'],
    [201, { written: { name: 'pricing' } }, 'pricing'],
    [200, {}, 'pricing-faq'],
    [200, null, 'pricing-faq'],
  ])('is renamed by a %i, %j', async (status, body, now) => {
    expect(await renamed(status, body)).toEqual({ alert: null, again: false, emitted: [now] })
  })

  // Fails without: an answer that could not be read, no answer or a refusal, each in its own words and with its own way on.
  it.each<readonly [number, unknown, string, boolean]>([
    [200, HTML, 'The answer could not be read: it may be renamed.', true],
    [201, '', 'The answer could not be read: it may be renamed.', true],
    [401, null, ENDED, false],
    [403, MESSAGE, NOT_ALLOWED, false],
    [404, null, 'This knowledge base has been deleted since you opened it: nothing is renamed.', true],
    [409, { message: STALE }, STALE, true],
    [409, MESSAGE, 'As the server says it.', false],
    [409, null, NOT_RENAMED, false],
    [413, MESSAGE, NOT_RENAMED, false],
    [422, MESSAGE, 'As the server says it.', false],
    [422, null, NOT_RENAMED, false],
    ...NO_ANSWERS.map(([status, body]) => [status, body, 'No answer came: it may have been renamed. Look at the knowledge bases before renaming it again.', false] as const),
  ])('says of a %i, %j why it is not renamed', async (status, body, alert, again) => {
    expect(await renamed(status, body)).toEqual({ alert, again, emitted: [] })
  })
})

describe('DeleteKnowledge', () => {
  const STALE = 'This knowledge base has been changed since you opened it: read it again before you delete it.'
  const NOT_DELETED = 'It could not be deleted.'

  async function deleted(status: number, body: unknown) {
    const emitted: string[] = []
    const target = { kind: 'base', name: 'harbour', documents: 0, versions: 0, stamp: 7 }
    const { root, said } = await sent(DeleteKnowledge, { onDeleted: (gone: { name: string }) => emitted.push(gone.name) }, [target], 'Delete the knowledge base', status, body)

    return { alert: said('alert'), again: button(root, 'Read it again') !== undefined, emitted }
  }

  // Fails without: a base deleted, by this press or another's, told to the page; or any success read as the 200 of a delete.
  it.each([
    [200, { deleted: true }],
    [202, { deleted: true }],
    [404, null],
  ])('is deleted by a %i, %j', async (status, body) => {
    expect(await deleted(status, body)).toEqual({ alert: null, again: false, emitted: ['harbour'] })
  })

  // Fails without: an answer that could not be read, no answer or a refusal, each in its own words and with its own way on.
  it.each<readonly [number, unknown, string, boolean]>([
    [200, HTML, 'The answer could not be read: it may be deleted.', true],
    [200, '', 'The answer could not be read: it may be deleted.', true],
    [200, {}, DELETE_UNANSWERED, false],
    [200, null, DELETE_UNANSWERED, false],
    [401, null, 'Your session has ended: reload the page to delete.', false],
    [403, MESSAGE, NOT_ALLOWED, false],
    [409, { message: STALE }, STALE, true],
    [409, MESSAGE, 'As the server says it.', false],
    [409, null, NOT_DELETED, false],
    [422, MESSAGE, 'As the server says it.', false],
    [422, null, NOT_DELETED, false],
    ...NO_ANSWERS.map(([status, body]) => [status, body, DELETE_UNANSWERED, false] as const),
  ])('says of a %i, %j why it is not deleted', async (status, body, alert, again) => {
    expect(await deleted(status, body)).toEqual({ alert, again, emitted: [] })
  })
})
