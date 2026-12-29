import { describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import RunActions from './RunActions.vue'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

const goOn = { off: false }
const caseTo = '/flows/decide/cases/new?run=812'

async function drawn(props: InstanceType<typeof RunActions>['$props'], onGoOn = () => {}) {
  const actions = ref<InstanceType<typeof RunActions> | null>(null)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:all(.*)', component: { render: () => null } }] })
  const { root } = mount({ render: () => h(RunActions, { ...props, onGoOn, ref: actions }) }, { before: (app) => app.use(router) })
  await nextTick()

  return { root, actions: actions.value! }
}

describe('RunActions', () => {
  // Fails without: both in one wrapper at the right end, "Go on" first.
  it('draws Go on before the link in one wrapper', async () => {
    const { root } = await drawn({ goOn, caseTo })
    const wrapper = root.firstElementChild!

    expect(wrapper.className).toContain('ml-auto')
    expect([...wrapper.children].map((one) => one.textContent!.trim())).toEqual(['Go on', 'Save as a case'])
    expect(wrapper.querySelector('a')!.getAttribute('href')).toBe(caseTo)
  })

  // Fails without: the wrapper drawn for the link where the run offers no "Go on".
  it('draws the link alone', async () => {
    const { root } = await drawn({ goOn: null, caseTo })

    expect(root.querySelector('div > a')).not.toBeNull()
    expect(root.querySelector('button')).toBeNull()
  })

  // Fails without: an empty wrapper left out of the line.
  it('draws nothing where there is neither', async () => {
    const { root } = await drawn({ goOn: null, caseTo: null })

    expect(root.children).toHaveLength(0)
  })

  // Fails without: the press of the button handed to the page.
  it('says that Go on was pressed', async () => {
    const pressed = vi.fn()
    const { root } = await drawn({ goOn, caseTo: null }, pressed)
    root.querySelector('button')!.click()

    expect(pressed).toHaveBeenCalledOnce()
  })

  // Fails without: the page told whether the focus is on the button, which it moves on when the button leaves.
  it('tells whether Go on holds the focus', async () => {
    const { root, actions } = await drawn({ goOn, caseTo })
    root.querySelector('a')!.focus()
    expect(actions.holdsFocus()).toBe(false)

    root.querySelector('button')!.focus()
    expect(actions.holdsFocus()).toBe(true)
  })
})
