import { describe, expect, it } from 'vitest'
import { h, ref } from 'vue'
import PanelGroup from './PanelGroup.vue'
import { mountsApps, settle, type, words } from '../testing'

const { mount } = mountsApps()

type Props = { line?: string | null; open?: boolean; problems?: number; changed?: boolean }

/** A group whose head opens and closes it, as its owner does. */
function group(props: Props = {}) {
  const open = ref(props.open ?? true)
  const { root } = mount({
    render: () =>
      h(
        PanelGroup,
        {
          id: 'g',
          title: 'Model',
          says: 'Which model answers.',
          line: 'demo-model',
          ...props,
          open: open.value,
          onPress: () => (open.value = !open.value),
        },
        () => h('input', { id: 'typed' }),
      ),
  })
  const head = root.querySelector<HTMLButtonElement>('h3 > button')!

  return { root, head }
}

describe('a group of a panel', () => {
  // Fails without: a body that stays in the page while its group is closed.
  it('keeps what was typed while it is closed', async () => {
    const { root, head } = group()
    const typed = root.querySelector<HTMLInputElement>('#typed')!

    await type(typed, 'abc')
    head.click()
    await settle()

    expect(head.getAttribute('aria-expanded')).toBe('false')
    expect(typed.isConnected).toBe(true)
    expect(typed.value).toBe('abc')
    expect(typed.closest('[style*="display: none"]')).not.toBeNull()
    expect(words(root)).toContain('demo-model')
    expect(words(root)).not.toContain('Which model answers.')
  })

  // Fails without: a head that names its group and controls its body, and an open group that says its sentence.
  it('has on its open head the title alone, tied to the body, and its sentence under it', () => {
    const { root, head } = group()

    expect(words(head)).toBe('Model')
    expect(head.getAttribute('aria-controls')).toBe('g')
    expect(root.querySelector('#g input')).not.toBeNull()
    expect(words(root)).toContain('Which model answers.')
  })

  // Fails without: a closed group that holds a changed field saying so, with or without a line.
  it.each([
    ['demo-model', true, 'Model demo-model, changed'],
    [null, true, 'Model changed'],
    [null, false, 'Model'],
  ])('says on its closed head the line %s and whether it changed, %s', (line, changed, said) => {
    expect(words(group({ open: false, line, changed }).head)).toBe(said)
  })

  // Fails without: the head saying how many problems its group holds, open or closed.
  it.each([
    [2, true, 'Model 2 problems'],
    [1, false, 'Model demo-model 1 problem'],
    [0, true, 'Model'],
  ])('says %i problems on its head, open %s', (problems, open, said) => {
    const { head } = group({ problems, open })

    expect(words(head)).toBe(said)
  })
})
