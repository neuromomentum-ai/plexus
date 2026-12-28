import { beforeEach, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { ApiError } from '../api'
import { button, flush, mountsApps, NO_ANSWERS, settle, words } from '../testing'
import StopEvaluation from './StopEvaluation.vue'

const { post } = vi.hoisted(() => ({ post: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), post }))

const UNANSWERED = 'No answer came: the evaluation may have been stopped. This page reads it again.'

const { mount } = mountsApps()

beforeEach(() => {
  post.mockReset()
})

/** The dialog opened on evaluation 9 and its stop pressed: what it says, whether it stands, and what it emitted. */
async function pressed(): Promise<{ said: string | null; stands: boolean; emitted: string[] }> {
  const dialog = ref<InstanceType<typeof StopEvaluation> | null>(null)
  const emitted: string[] = []
  const heard = { onStopped: () => emitted.push('stopped'), onRefused: () => emitted.push('refused') }
  const { root } = mount(defineComponent({ setup: () => () => h(StopEvaluation, { ref: dialog, ...heard }) }))
  await dialog.value!.open(9)
  await settle()
  button(root, 'Stop the evaluation').form!.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush()
  await settle()
  const alert = root.querySelector('[role="alert"]')

  return { said: alert === null ? null : words(alert), stands: root.querySelector('dialog form') !== null, emitted }
}

// Fails without: a lost answer, before the thirty seconds are over, read as a stop that may have been made.
it.each(NO_ANSWERS)('says that the evaluation may have been stopped where no answer came (%i, %j)', async (status, body) => {
  post.mockRejectedValueOnce(status === 0 ? new TypeError('Failed to fetch') : new ApiError(status, null, body))

  expect(await pressed()).toEqual({ said: UNANSWERED, stands: true, emitted: ['refused'] })
})

// Fails without: the reason read before the dialog closes; the sentence would be said in a dialog that is gone.
it('says the same, in the open dialog, of a success that names no evaluation', async () => {
  post.mockResolvedValueOnce({})

  expect(await pressed()).toEqual({ said: UNANSWERED, stands: true, emitted: ['refused'] })
})

const NOT_STOPPED = 'The evaluation could not be stopped.'
const ENDED = 'Your session has ended: reload the page to stop the evaluation.'

// Fails without: a refusal that has no words of its own kept apart from a lost answer, or a refusal said in another's words.
it.each([
  [401, null, ENDED],
  [419, { message: 'CSRF token mismatch.' }, ENDED],
  [403, { message: 'This action is unauthorized.' }, 'You may not stop an evaluation.'],
  [404, null, NOT_STOPPED],
  [404, { message: 'Not found.' }, NOT_STOPPED],
  [409, { message: 'Evaluation 9 is no longer being played.' }, 'Evaluation 9 is no longer being played.'],
  [409, { message: '' }, NOT_STOPPED],
  [409, null, NOT_STOPPED],
  [413, { message: 'Too large.' }, NOT_STOPPED],
  [422, { message: 'Invalid.' }, NOT_STOPPED],
  [429, { message: 'Too Many Attempts.' }, NOT_STOPPED],
])('says a refusal with %i, %j as a stop that was not made', async (status, body, said) => {
  post.mockRejectedValueOnce(new ApiError(status, null, body))

  expect(await pressed()).toEqual({ said, stands: true, emitted: ['refused'] })
})
