import { describe, expect, it } from 'vitest'
import { h, nextTick, reactive } from 'vue'
import { failureFieldsOf } from '../registry'
import FailureSettings from './FailureSettings.vue'
import { choose, control, mountsApps, words } from '../testing'
import { REGISTRY } from './testing'

const { mount } = mountsApps()

async function drawn(config: Record<string, unknown>): Promise<{ root: HTMLElement; sent: [string, unknown][] }> {
  const held = reactive({ config })
  const sent: [string, unknown][] = []
  const { root } = mount({
    render: () =>
      h(FailureSettings, {
        fields: failureFieldsOf(REGISTRY, 'agent'),
        config: held.config,
        onSet: (key: string, value: unknown) => {
          sent.push([key, value])
          held.config = { ...held.config, [key]: value }
        },
      }),
  })
  await nextTick()

  return { root, sent }
}

const NEXT_STEP = 'The next step is given what failed: failure and error.'

describe('FailureSettings', () => {
  // Fails without: the words of a choice turned into the number stored, and Never into no key.
  it('stores a number of tries and removes the key at Never', async () => {
    const { root, sent } = await drawn({})

    await choose(control(root, 'Try again'), 'twice')
    await choose(control(root, 'Try again'), 'never')

    expect(sent).toEqual([['try_again', 2], ['try_again', undefined]])
  })

  // Fails without: the help under "Then" drawn only while the port is chosen.
  it('says what the next step is given only while the port is chosen', async () => {
    const { root } = await drawn({})

    expect(words(root)).not.toContain(NEXT_STEP)
    await choose(control(root, 'Then'), 'error')

    expect(words(root)).toContain(NEXT_STEP)
  })

  // Fails without: a stored value outside the stored ones handed to the choice as it is, which reads a word of an option as that option.
  it('shows a stored value that is none of the stored ones as stored', async () => {
    const { root, sent } = await drawn({ try_again: 'twice', on_failure: 'end' })

    expect(control<HTMLSelectElement>(root, 'Try again').selectedOptions[0]!.textContent).toBe('"twice" (not one of the choices)')
    expect(control<HTMLSelectElement>(root, 'Then').selectedOptions[0]!.textContent).toBe('"end" (not one of the choices)')
    expect(sent).toEqual([])
  })

  // Fails without: a stored value that is no string handed to the choice as JSON, as a number of tries is.
  it('says a stored port that is no string as none of the choices', async () => {
    const { root } = await drawn({ on_failure: 5 })

    expect(control<HTMLSelectElement>(root, 'Then').selectedOptions[0]!.textContent).toBe('5 (not one of the choices)')
  })
})
