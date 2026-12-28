import { expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import type { EvaluateTarget } from '../evaluations/evaluate'
import type { EvaluationEstimate } from '../types'
import EvaluateVersion from './EvaluateVersion.vue'
import { ApiError } from '../api'
import { button, configuredAt, flush, mountsApps, settle, words } from '../testing'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post }))

const ESTIMATE: EvaluationEstimate = {
  plays: 4,
  cases: 4,
  runs: 1,
  estimate: null,
  elsewhere: '1.82',
  limit: { suggested: '2.00', spent: '0.00' },
  month: { usd: '3.90', evaluations: 2, reserved: '0.00', ceiling: null, left: null },
  worker: true,
  command: 'php artisan plexus:eval thanks 3',
  refusal: null,
  unpriced: [],
  calls: [{ node: 'note', flow: { slug: 'customer-note', name: 'Customer note' }, version: 5 }],
}

configuredAt()
const { router } = await import('../router')
const { mount } = mountsApps()

/** The sentences of the dialog opened on `at`, whose estimate is ESTIMATE changed as `over` says. */
async function said(at: EvaluateTarget, over: Partial<EvaluationEstimate> = {}): Promise<string[]> {
  get.mockReset().mockResolvedValue({ ...ESTIMATE, ...over })
  const dialog = ref<InstanceType<typeof EvaluateVersion> | null>(null)
  const { root } = mount(defineComponent({ setup: () => () => h(EvaluateVersion, { ref: dialog }) }))
  await dialog.value!.open(at)
  await settle()

  return [...root.querySelectorAll('dialog p')].map(words)
}

const VERSION: EvaluateTarget = { version: { id: 7, number: 3 }, flow: 'thanks' }
const REPLAY: EvaluateTarget = { evaluation: { id: 9 }, version: { number: 3 }, flow: 'thanks' }
const FOR_REAL =
  "Each play that reaches the node note plays Customer note, version 5, for real and outside its fences, unless its case says how that call ends. What that costs is part of this evaluation's cost and of its limit."

// Fails without: the called flows that play for real said before the start, after what the plays should cost.
it('says which called flows play for real in one paragraph after the estimate, and nothing where none is called', async () => {
  const lines = await said(VERSION)

  expect(lines[lines.findIndex((line) => line.startsWith('Played elsewhere')) + 1]).toBe(FOR_REAL)
  expect((await said(VERSION, { calls: [] })).join(' ')).not.toContain('for real')
})

// Fails without: the paragraph held back where a replay has no play missing and so plays nothing.
it('does not say it of a replay that plays nothing', async () => {
  expect(await said(REPLAY)).toContain(FOR_REAL)
  expect(await said(REPLAY, { plays: 0 })).not.toContain(FOR_REAL)
})

const UNANSWERED = 'No answer came: the evaluation may have been started. Look at the evaluations before starting it again.'

/** The dialog opened on version 3 of `thanks` and pressed, with what `started` heard. */
async function pressed(): Promise<{ root: HTMLElement; started: ReturnType<typeof vi.fn> }> {
  get.mockReset().mockResolvedValue(ESTIMATE)
  const started = vi.fn()
  const dialog = ref<InstanceType<typeof EvaluateVersion> | null>(null)
  const { root } = mount(defineComponent({ setup: () => () => h(EvaluateVersion, { ref: dialog, onStarted: started }) }), { before: (app) => app.use(router) })
  await dialog.value!.open(VERSION)
  await settle()
  root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush()
  await settle()

  return { root, started }
}

/** The one link of the alert, by its words and its address; null where the alert has none. */
const linkOf = (root: HTMLElement): { says: string; to: string | null } | null => {
  const link = root.querySelector('[role="alert"] a')

  return link === null ? null : { says: words(link), to: link.getAttribute('href') }
}

// Fails without: the link to the flow's evaluations under the sentence of a start that got no answer.
it.each([
  ['no answer', 0, null],
  ["a fault without the package's sentence", 500, { message: 'Server Error' }],
])('leads to the evaluations of the flow after %s, and the start can be pressed again', async (_, status, body) => {
  post.mockReset().mockRejectedValue(new ApiError(status, null, body))
  const { root } = await pressed()

  expect(words(root.querySelector('[role="alert"] p'))).toBe(UNANSWERED)
  expect(linkOf(root)).toEqual({ says: 'Open the evaluations', to: router.resolve('/evaluations?flow=thanks').href })
  expect(root.querySelector('button[type="submit"]')!.getAttribute('aria-disabled')).toBeNull()

  root.querySelector<HTMLElement>('[role="alert"] a')!.click()
  await settle()
  expect(root.querySelector('dialog form')).toBeNull()
})

// Fails without: the link held back where the server said what came of the start, or the 503's own link kept.
it.each([
  ['a refused limit', 422, { message: 'Write the limit as a number of USD with a point, such as 2.50.' }, null],
  ['a refusal', 409, { message: 'Refused.' }, null],
  ["the package's own 503", 503, { message: 'The queue is away.', evaluation: { id: 13 } }, { says: 'Open evaluation 13', to: router.resolve('/evaluations/13').href }],
])('does not lead to the evaluations after %s', async (_, status, body, link) => {
  post.mockReset().mockRejectedValue(new ApiError(status, null, body))
  const { root } = await pressed()

  expect(words(root.querySelector('[role="alert"]'))).toContain(body.message)
  expect(linkOf(root)).toEqual(link)
})

// Fails without: the evaluation's id looked at before the dialog counts as started; every button would stay inert.
it.each([[{}], [{ evaluation: {} }]])('says a success that names no evaluation (%j) as a start that may have been made, and can be pressed and closed again', async (answer) => {
  post.mockReset().mockResolvedValue(answer)
  const { root, started } = await pressed()

  expect(words(root.querySelector('[role="alert"] p'))).toBe(UNANSWERED)
  expect(linkOf(root)).toEqual({ says: 'Open the evaluations', to: router.resolve('/evaluations?flow=thanks').href })
  expect(started).not.toHaveBeenCalled()
  expect(root.querySelector('button[type="submit"]')!.getAttribute('aria-disabled')).toBeNull()
  button(root, 'Cancel').click()
  await settle()
  expect(root.querySelector('dialog form')).toBeNull()
})
