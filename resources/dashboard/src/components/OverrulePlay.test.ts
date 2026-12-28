import { expect, it, vi } from 'vitest'
import { h } from 'vue'
import { PLAY_MARK } from '../evaluations/names'
import type { PlayDetail } from '../types'
import { button, flush, mountsApps, settle, type, words } from '../testing'
import OverrulePlay from './OverrulePlay.vue'

const { get, post, remove } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), remove: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post, remove }))

const PLAY = {
  id: 4,
  case_id: 'declining-2',
  run_index: 1,
  mark: PLAY_MARK.judge,
  overruled: { by: 'ada@example.com', at: null, note: 'Right.' },
  overrule_history: [],
} as unknown as PlayDetail

const { mount } = mountsApps()

// Fails without: the notes of the answer read before the dialog closes; the sentence would be said in a dialog that is gone.
it('says a withdrawal whose answer names nothing as one that may have been recorded, in the open dialog, and has the page read again', async () => {
  get.mockResolvedValue({ does: 'withdraw', refusal: null, by: 'bo@example.com', gate: null, evaluation: null, version: null })
  remove.mockResolvedValue({})
  const refused = vi.fn()
  const done = vi.fn()
  const { root } = mount({ render: () => h(OverrulePlay, { evaluation: 9, play: PLAY, may: true, onRefused: refused, onDone: done }) })
  await flush()
  button(root, 'Withdraw the overrule').click()
  await flush()
  await settle()
  root.querySelector('dialog form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush()
  await settle()

  expect(words(root.querySelector('dialog [role="alert"]'))).toBe('No answer came: the withdrawal may have been recorded. This page reads it again.')
  expect(refused).toHaveBeenCalledOnce()
  expect(done).not.toHaveBeenCalled()
})

// Fails without: the notes of the answer read before the overrule is said to be done.
it('says an overrule whose answer names nothing as one that may have been recorded, and has the page read again', async () => {
  get.mockResolvedValue({ does: 'overrule', refusal: null, by: 'bo@example.com', gate: null, evaluation: null, version: null })
  post.mockResolvedValue({})
  const refused = vi.fn()
  const done = vi.fn()
  const { root } = mount({ render: () => h(OverrulePlay, { evaluation: 9, play: { ...PLAY, overruled: null }, may: true, onRefused: refused, onDone: done }) })
  await flush()
  await type(root.querySelector('textarea')!, 'Right.')
  button(root, 'Overrule this play').click()
  await flush()
  await settle()

  expect(words(root.querySelector('[role="alert"]'))).toBe('No answer came: the overrule may have been recorded. This page reads it again.')
  expect(refused).toHaveBeenCalledOnce()
  expect(done).not.toHaveBeenCalled()
})
