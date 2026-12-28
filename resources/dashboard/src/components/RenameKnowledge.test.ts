import { beforeEach, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { RENAME } from '../knowledge/write'
import { control, describedLines, flush, mountsApps, settle, type } from '../testing'
import RenameKnowledge from './RenameKnowledge.vue'

const { put } = vi.hoisted(() => ({ put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), put }))

const { mount } = mountsApps()

beforeEach(() => {
  put.mockReset().mockResolvedValue({ written: { name: 'pricing-faq' } })
})

/** The dialog opened on a base whose name breaks the rule, and pressed with `name`. */
async function renamedTo(name: string): Promise<{ root: HTMLElement; box: HTMLInputElement; renamed: ReturnType<typeof vi.fn> }> {
  const renamed = vi.fn()
  const dialog = ref<InstanceType<typeof RenameKnowledge> | null>(null)
  const { root } = mount(defineComponent({ setup: () => () => h(RenameKnowledge, { ref: dialog, onRenamed: renamed }) }))
  await dialog.value!.open({ id: 4, name: 'Pricing & FAQ', stamp: 7 })
  await settle()
  const box = control<HTMLInputElement>(root, RENAME.nameLabel)
  await type(box, name)
  root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush()
  await settle()

  return { root, box, renamed }
}

// Fails without: the new name sent with the stamp of the row, and the dialog closed on it.
it('sends a good name, says it to the page and closes', async () => {
  const { root, renamed } = await renamedTo('pricing-faq')

  expect(put).toHaveBeenCalledExactlyOnceWith('knowledge-rows/4/name', { name: 'pricing-faq', stamp: 7 })
  expect(renamed).toHaveBeenCalledExactlyOnceWith('Pricing & FAQ', 'pricing-faq')
  expect(root.querySelector('dialog form')).toBeNull()
})

// Fails without: a name refused before it is sent: `new` by the address of the form, half of a character by the rule of names.
it.each([
  ['the name new', 'new', '"new" is the address of the form for a new knowledge base: choose another name.'],
  ['half of a character', `half${String.fromCharCode(0xd800)}`, 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'],
])('refuses %s under the name, and sends nothing', async (_, name, says) => {
  const { root, box } = await renamedTo(name)

  expect(describedLines(root, box).at(-1)!.trim()).toBe(says)
  expect(document.activeElement).toBe(box)
  expect(put).not.toHaveBeenCalled()
})
