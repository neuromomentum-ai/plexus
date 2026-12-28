import { expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { ApiError } from '../api'
import { flush, mountsApps, settle, words } from '../testing'
import ImportFlow from './ImportFlow.vue'

const { postRaw } = vi.hoisted(() => ({ postRaw: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), postRaw }))
vi.mock('vue-router', async () => ({ RouterLink: (await import('../testing')).AnchorStub }))

const { mount } = mountsApps()

/** The dialog opened with a file chosen and sent, refused as given: what it says, and how often it had the list read again. */
async function refused(error: unknown): Promise<{ said: string; unread: number }> {
  postRaw.mockReset().mockRejectedValueOnce(error)
  const dialog = ref<InstanceType<typeof ImportFlow> | null>(null)
  let unread = 0
  const { root } = mount(defineComponent({ setup: () => () => h(ImportFlow, { ref: dialog, onUnread: () => unread++ }) }))
  await dialog.value!.open()
  await settle()
  const field = root.querySelector<HTMLInputElement>('input[type="file"]')!
  Object.defineProperty(field, 'files', { value: { item: () => new File(['{}'], 'flow.json') } })
  root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush()
  await settle()

  return { said: words(root.querySelector('[role="alert"]')), unread }
}

// Fails without: the list of flows read again where a fault leaves the import open, and only there.
it('has the list read again after a fault of the server, and not after a refusal', async () => {
  expect(await refused(new ApiError(502, null, null))).toEqual({
    said: 'No answer came: the flow may have been imported. Look at the flows before importing it again.',
    unread: 1,
  })
  expect(await refused(new ApiError(422, null, { message: 'The file must be a JSON object.' }))).toEqual({ said: 'The file must be a JSON object.', unread: 0 })
})
