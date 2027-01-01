import { describe, expect, it } from 'vitest'
import { h, nextTick, ref } from 'vue'
import { provideOpenGroups, showTroubled, useOpenGroups, type OpenGroups } from './openGroups'
import { mountsApps } from '../testing'

const { mount } = mountsApps()

/** The groups a page holds from its load on. */
function page(): OpenGroups {
  let groups: OpenGroups

  mount({ setup: () => ((groups = provideOpenGroups()), () => h('div')) })

  return groups!
}

/** The set a piece gets, mounted alone or under a page that provides one. */
function used(provided: boolean): { piece: OpenGroups; page: OpenGroups | null } {
  let piece: OpenGroups
  let above: OpenGroups | null = null
  const Piece = { setup: () => ((piece = useOpenGroups()), () => h('div')) }

  mount(provided ? { setup: () => ((above = provideOpenGroups()), () => h(Piece)) } : Piece)

  return { piece: piece!, page: above }
}

describe('which groups are open', () => {
  // Fails without: a first group that is open before anything is pressed, the others closed.
  it('opens the first group alone before any press', () => {
    const groups = page()

    expect([groups.open('agent', 'asked', true), groups.open('agent', 'model', false)]).toEqual([true, false])
  })

  // Fails without: a press kept by the type of the step it was made on.
  it('remembers a press for its type and no other', () => {
    const groups = page()

    groups.press('agent', 'model', false)
    groups.press('agent', 'asked', true)

    expect([groups.open('agent', 'model', false), groups.open('agent', 'asked', true)]).toEqual([true, false])
    expect([groups.open('judge', 'model', false), groups.open('judge', 'asked', true)]).toEqual([false, true])
  })

  // Fails without: a group the page showed being forgotten at the next step, and a press staying.
  it('forgets what the page showed when another step is chosen', () => {
    const groups = page()

    groups.press('agent', 'knowledge', false)
    groups.show('model')

    expect(groups.open('agent', 'model', false)).toBe(true)

    groups.chose()

    expect([groups.open('agent', 'model', false), groups.open('agent', 'knowledge', false)]).toEqual([false, true])
  })

  // Fails without: a press that closes a group the page itself opened.
  it('closes at a press a group the page showed', () => {
    const groups = page()

    groups.show('model')

    expect(groups.open('agent', 'model', false)).toBe(true)

    groups.press('agent', 'model', false)

    expect(groups.open('agent', 'model', false)).toBe(false)
  })

  // Fails without: a press that closes a group the page showed being remembered, over the press that opened it.
  it('keeps a group closed as the person left it after the page showed it', () => {
    const groups = page()

    groups.press('agent', 'model', false)
    groups.show('model')
    groups.press('agent', 'model', false)
    groups.chose()

    expect(groups.open('agent', 'model', false)).toBe(false)
  })

  // Fails without: a group opened as its first problem comes, and left to the person while it has any.
  it('shows a group as its problems begin, and again on another step', async () => {
    const groups = page()
    const said = ref(['one'])
    const step = ref('one')
    const isOpen = (): boolean => groups.open('agent', 'model', false)
    const troubles = () => new Map([['model', said.value]])
    mount({ setup: () => (showTroubled(groups, troubles, () => step.value), () => h('div')) })
    expect(isOpen()).toBe(true)

    groups.press('agent', 'model', false)
    said.value = ['one', 'two']
    await nextTick()
    expect(isOpen()).toBe(false)

    step.value = 'two'
    await nextTick()
    expect(isOpen()).toBe(true)
  })

  // Fails without: the problems of the last answer kept while no check answers, and only the ones it had passed over.
  it.each([
    ['closed over the same problem', ['kept'], false],
    ['open for another', ['new'], true],
    ['open for one more', ['kept', 'new'], true],
  ])('leaves a group %s after a check that got no answer', async (_, next, open) => {
    const unanswered = ref(false)
    const said = ref(['kept', 'mended'])
    let groups: OpenGroups
    const troubles = () => new Map([['model', said.value]])
    mount({
      setup: () => ((groups = provideOpenGroups(() => unanswered.value)), showTroubled(groups, troubles), () => h('div')),
    })
    const answer = async (problems: string[], got: boolean): Promise<void> => {
      said.value = problems
      unanswered.value = !got
      await nextTick()
    }
    groups!.press('agent', 'model', false)

    await answer([], false)
    await answer(next, true)
    expect(groups!.open('agent', 'model', false)).toBe(open)

    groups!.chose()
    await answer([], true)
    await answer(['kept'], true)
    expect(groups!.open('agent', 'model', false)).toBe(true)
  })

  // Fails without: another step begun with nothing remembered of the one before, while no check answers.
  it('opens the group of another step for the problem the step before had', async () => {
    const unanswered = ref(false)
    const step = ref('one')
    const said = ref(['kept'])
    let groups: OpenGroups
    const troubles = () => new Map([['model', said.value]])
    const setup = () => {
      groups = provideOpenGroups(() => unanswered.value)
      showTroubled(groups, troubles, () => step.value)

      return () => h('div')
    }
    mount({ setup })
    said.value = []
    unanswered.value = true
    await nextTick()

    groups!.chose()
    step.value = 'two'
    await nextTick()
    said.value = ['kept']
    unanswered.value = false
    await nextTick()

    expect(groups!.open('agent', 'model', false)).toBe(true)
  })

  // Fails without: the sentence a page looks for held until a piece takes it.
  it('holds the sentence sought until it is taken', () => {
    const groups = page()

    expect(groups.sought.value).toBeNull()
    groups.seek('timeout must be a number')
    expect(groups.sought.value).toBe('timeout must be a number')
    groups.taken()
    expect(groups.sought.value).toBeNull()
  })

  // Fails without: a reload that starts with no press remembered.
  it('remembers nothing on a page loaded anew', () => {
    const first = page()

    first.press('agent', 'model', false)

    expect(first.open('agent', 'model', false)).toBe(true)
    expect(page().open('agent', 'model', false)).toBe(false)
  })

  // Fails without: a piece that reads the set of its page, and one mounted alone that has a set of its own.
  it('gives a piece the set of its page, or one of its own where no page gives one', () => {
    const under = used(true)
    const alone = used(false)

    expect(under.piece).toBe(under.page)

    alone.piece.press('agent', 'model', false)

    expect(alone.piece.open('agent', 'model', false)).toBe(true)
  })
})
