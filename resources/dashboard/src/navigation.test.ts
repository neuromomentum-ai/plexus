import { createApp, defineComponent, nextTick, ref, type Ref } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import { controlIn, flowPageTitle, focusAfter, focusControlAfter, focusFirstInvalid, firstInvalid, focusHeading, frameOf, inPlace, leaveQuestion, markOf, onlyPlayChanged, pageTitle, pagesAround, pageTo, prefersStill, readAgainAfterStale, scrollFor, showControl, focusDrawn, focusDrawnId, focusFirstProblem, walkToolbar, useMedia, evaluationsPlace } from './navigation'

describe('leaveQuestion', () => {
  it("asks, with the version's number, when something is edited and the page is not going on by its own", () => {
    expect(leaveQuestion({ edited: true, own: false, number: 3 })).toBe('Leave without saving? Your edits to version 3 are not stored.')
  })

  it('does not ask when nothing is edited, or when the page moves itself after a save', () => {
    expect(leaveQuestion({ edited: false, own: false, number: 3 })).toBeNull()
    expect(leaveQuestion({ edited: true, own: true, number: 3 })).toBeNull()
    expect(leaveQuestion({ edited: false, own: true, number: 3 })).toBeNull()
  })
})

const at = (name: string, params: Record<string, string> = {}) => ({ name, params })

describe('flowPageTitle', () => {
  it("titles a flow's own page by the flow's name, as its heading says it", () => {
    expect(flowPageTitle('fences', 'Fenced')).toBe('The fences of Fenced · Plexus')
    expect(flowPageTitle('settings-changes', 'Fenced')).toBe('Changes of the settings of Fenced · Plexus')
    expect(flowPageTitle('cases', 'Cased')).toBe('The cases of Cased · Plexus')
    expect(flowPageTitle('case-set', 'Cased')).toBe("Runs, groups and judge of Cased's cases · Plexus")
    expect(flowPageTitle('case-changes', 'Cased')).toBe('Changes of the cases of Cased · Plexus')
    expect(flowPageTitle('conversations', 'Assistant')).toBe('The conversations of Assistant · Plexus')
  })
})

describe('pageTitle', () => {
  it.each([
    [at('flows'), 'Flows · Plexus'],
    [at('versions', { slug: 'decide' }), 'Versions · Plexus'],
    [at('canvas', { slug: 'decide', number: '2' }), 'Version 2 · Plexus'],
    [at('fences', { slug: 'decide' }), 'The fences of decide · Plexus'],
    [at('settings-changes', { slug: 'decide' }), 'Changes of the settings of decide · Plexus'],
    [at('cases', { slug: 'decide' }), 'The cases of decide · Plexus'],
    [at('case-set', { slug: 'decide' }), "Runs, groups and judge of decide's cases · Plexus"],
    [at('case-changes', { slug: 'decide' }), 'Changes of the cases of decide · Plexus'],
    [at('case', { slug: 'decide', id: 'answering-2' }), 'The case answering-2 · Plexus'],
    [at('case-new', { slug: 'decide' }), 'A new case · Plexus'],
    [at('conversations', { slug: 'assistant' }), 'The conversations of assistant · Plexus'],
    [at('conversation', { id: '8f3cb2aa-0000-4000-8000-000000000a91' }), 'A conversation · Plexus'],
    [at('runs'), 'Runs · Plexus'],
    [at('schedules'), 'Schedules · Plexus'],
    [at('triggers'), 'Triggers · Plexus'],
    [at('run', { id: '12' }), 'Run 12 · Plexus'],
    [at('evaluations'), 'Evaluations · Plexus'],
    [at('evaluation', { id: '3' }), 'Evaluation 3 · Plexus'],
    [at('play', { id: '3', result: '40' }), 'Evaluation 3 · Plexus'],
    [at('skills'), 'Skills · Plexus'],
    [at('skill', { name: 'draft-message' }), 'draft-message · Plexus'],
    [at('skill-new'), 'New skill · Plexus'],
    [at('skill-edit', { name: 'draft-message' }), 'Edit draft-message · Plexus'],
    [at('knowledge'), 'Knowledge · Plexus'],
    [at('knowledge-base', { name: 'harbour-office' }), 'harbour-office · Plexus'],
    [at('knowledge-new'), 'New knowledge base · Plexus'],
    [at('knowledge-edit', { name: 'harbour-office' }), 'Edit harbour-office · Plexus'],
    [at('knowledge-document-new', { name: 'harbour-office' }), 'New document · Plexus'],
    [at('knowledge-document-edit', { name: 'harbour-office', id: '7' }), 'Edit a document · Plexus'],
    [at('components'), 'Components · Plexus'],
    [at('settings'), 'Settings · Plexus'],
    [at('settings-history'), 'Changes of the settings · Plexus'],
    [at('not-found', { pathMatch: 'no' }), 'Not found · Plexus'],
  ])('titles %o as %s', (route, title) => {
    expect(pageTitle(route)).toBe(title)
  })

  it('titles a route it does not know as not found', () => {
    expect(pageTitle({ name: undefined, params: {} })).toBe('Not found · Plexus')
  })
})

describe('markOf', () => {
  it('marks a section as the page on its own page, and as the place on a page under it', () => {
    expect(markOf('/runs', '/runs')).toBe('page')
    expect(markOf('/runs/12', '/runs')).toBe('true')
    expect(markOf('/runsx', '/runs')).toBeUndefined()
    expect(markOf('/flows/assistant/conversations', '/flows')).toBe('true')
  })

  it("marks Flows on a conversation's page, a page of a flow's", () => {
    expect(markOf('/conversations/8f3cb2aa-0000-4000-8000-000000000a91', '/flows')).toBe('true')
    expect(markOf('/conversations/8f3cb2aa-0000-4000-8000-000000000a91', '/runs')).toBeUndefined()
  })
})

describe('frameOf', () => {
  it('gives the whole window to a route whose meta asks for it', () => {
    expect(frameOf({ frame: 'full' })).toBe('full')
  })

  it('gives every other route the bounded frame', () => {
    expect(frameOf({})).toBe('bounded')
    expect(frameOf({ frame: 'wide' })).toBe('bounded')
    expect(frameOf({ frame: ['full'] })).toBe('bounded')
  })
})

describe('onlyPlayChanged', () => {
  it('is true when the play changes within one evaluation', () => {
    expect(onlyPlayChanged(at('play', { id: '3', result: '41' }), at('play', { id: '3', result: '40' }))).toBe(true)
    expect(onlyPlayChanged(at('play', { id: '3', result: '41' }), at('evaluation', { id: '3' }))).toBe(true)
  })

  it('is false for another evaluation or another page', () => {
    expect(onlyPlayChanged(at('play', { id: '4', result: '41' }), at('play', { id: '3', result: '40' }))).toBe(false)
    expect(onlyPlayChanged(at('run', { id: '3' }), at('play', { id: '3', result: '40' }))).toBe(false)
    expect(onlyPlayChanged(at('evaluation', { id: '3' }), at('evaluations'))).toBe(false)
  })
})

describe('inPlace', () => {
  it('is true when only the play of one evaluation changes', () => {
    expect(inPlace(at('play', { id: '3', result: '41' }), at('evaluation', { id: '3' }))).toBe(true)
  })

  it('is true when the versions page of one flow changes only its query, the pair compared', () => {
    expect(inPlace(at('versions', { slug: 'support' }), at('versions', { slug: 'support' }))).toBe(true)
  })

  // Fails without: typing on Flows leaving the focus and the scroll where they are.
  it('is true when only the query of Flows changes: what was typed and chosen', () => {
    expect(inPlace(at('flows'), at('flows'))).toBe(true)
    expect(inPlace(at('flows'), at('runs'))).toBe(false)
  })

  it('is false when only the query of Runs changes: another filter or page of runs starts at the top', () => {
    expect(inPlace(at('runs'), at('runs'))).toBe(false)
  })

  it('is false when only the query of Evaluations changes', () => {
    expect(inPlace(at('evaluations'), at('evaluations'))).toBe(false)
  })

  it('is false for the versions page of another flow, or another page', () => {
    expect(inPlace(at('versions', { slug: 'support' }), at('versions', { slug: 'sketch' }))).toBe(false)
    expect(inPlace(at('versions', { slug: 'support' }), at('canvas', { slug: 'support', number: '2' }))).toBe(false)
    expect(inPlace(at('canvas', { slug: 'support', number: '2' }), at('versions', { slug: 'support' }))).toBe(false)
  })
})

describe('scrollFor', () => {
  it('keeps the position when only the pair of versions compared changes', () => {
    expect(scrollFor(at('versions', { slug: 'support' }), at('versions', { slug: 'support' }), null)).toBe(false)
  })

  it('goes back to the saved position on back and forward on the versions page too', () => {
    expect(scrollFor(at('versions', { slug: 'support' }), at('versions', { slug: 'support' }), { left: 0, top: 900 })).toEqual({ left: 0, top: 900 })
  })

  it('goes to the top for the versions page of another flow', () => {
    expect(scrollFor(at('versions', { slug: 'support' }), at('versions', { slug: 'sketch' }), null)).toEqual({ top: 0 })
  })

  it('goes back to the saved position on back and forward', () => {
    expect(scrollFor(at('runs'), at('run', { id: '1' }), { left: 0, top: 640 })).toEqual({ left: 0, top: 640 })
  })

  it('keeps the position when only the play changes', () => {
    expect(scrollFor(at('play', { id: '3', result: '41' }), at('play', { id: '3', result: '40' }), null)).toBe(false)
  })

  it('goes to the top otherwise', () => {
    expect(scrollFor(at('run', { id: '9' }), at('play', { id: '3', result: '40' }), null)).toEqual({ top: 0 })
  })
})

describe('focusHeading', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('focuses the page heading, which a click or a tab does not reach', async () => {
    document.body.innerHTML = '<main><h1>Runs</h1></main>'

    await focusHeading(document.querySelector('main')!)

    const heading = document.querySelector('h1')!
    expect(document.activeElement).toBe(heading)
    expect(heading.getAttribute('tabindex')).toBe('-1')
  })

  it('focuses a heading that appears later, when it appears', async () => {
    document.body.innerHTML = '<main><p>Reading…</p></main>'
    const main = document.querySelector('main')!

    const done = focusHeading(main)
    main.insertAdjacentHTML('beforeend', '<h1>Run 4</h1>')
    await done

    expect(document.activeElement).toBe(document.querySelector('h1'))
  })

  it('gives up on a heading when the reader has gone on', async () => {
    document.body.innerHTML = '<main><p>Reading…</p></main>'
    const main = document.querySelector('main')!

    const first = focusHeading(main)
    const second = focusHeading(main)
    main.insertAdjacentHTML('beforeend', '<h1>Flows</h1>')
    await Promise.all([first, second])

    expect(document.activeElement).toBe(document.querySelector('h1'))
  })

  // Fails without: focusHeading() throws on a missing root, and the page's main is not the default.
  it('focuses the heading of the page\'s main when it is given no root', async () => {
    document.body.innerHTML = '<main><h1>Runs</h1></main>'

    await focusHeading()

    expect(document.activeElement).toBe(document.querySelector('h1'))
  })

  // Fails without: a page with no main throws, instead of resolving with focus where it was.
  it('resolves at once and moves nothing when there is no main', async () => {
    document.body.innerHTML = '<button id="b">b</button>'
    document.getElementById('b')!.focus()

    await focusHeading()

    expect(document.activeElement).toBe(document.getElementById('b'))
  })

  // Fails without: a null root gives up on the heading another call waits for.
  it('leaves a heading another call waits for waiting when the root is null', async () => {
    document.body.innerHTML = '<div id="other"><p>Reading…</p></div>'
    const other = document.getElementById('other')!

    const done = focusHeading(other)
    await focusHeading(null)
    other.insertAdjacentHTML('beforeend', '<h1>Late</h1>')
    await done

    expect(document.activeElement).toBe(other.querySelector('h1'))
  })
})

describe('focusAfter', () => {
  // Fails without: focusAfter does not exist, or focuses before the next tick draws the element.
  it('focuses the element with the id once the next tick has drawn it', async () => {
    document.body.innerHTML = '<div id="row"></div>'

    focusAfter('later')
    document.getElementById('row')!.insertAdjacentHTML('afterend', '<button id="later">b</button>')
    await nextTick()

    expect(document.activeElement).toBe(document.getElementById('later'))
  })

  // Fails without: an id nothing carries throws instead of leaving focus where it was.
  it('leaves focus where it is when no element has the id', async () => {
    document.body.innerHTML = '<button id="b">b</button>'
    document.getElementById('b')!.focus()

    focusAfter('missing')
    await nextTick()

    expect(document.activeElement).toBe(document.getElementById('b'))
  })
})

describe('focusControlAfter', () => {
  // Fails without: focus lands on the wrapping element, or nowhere, instead of its first control.
  it('focuses the first control inside the element, or the element when it holds none', async () => {
    document.body.innerHTML = '<div id="with" tabindex="-1"><span>x</span><input id="inner"></div><div id="bare" tabindex="-1"></div>'

    focusControlAfter('with')
    await nextTick()
    expect(document.activeElement).toBe(document.getElementById('inner'))

    focusControlAfter('bare')
    await nextTick()
    expect(document.activeElement).toBe(document.getElementById('bare'))
  })
})

describe('controlIn', () => {
  // Fails without: a control is searched for inside itself, or a place with no control gives null.
  it('is the place when it is a control, else its first control, else the place', () => {
    document.body.innerHTML = '<input id="own"><div id="box"><textarea id="area"></textarea></div><div id="none"></div>'

    expect(controlIn(document.getElementById('own'))).toBe(document.getElementById('own'))
    expect(controlIn(document.getElementById('box'))).toBe(document.getElementById('area'))
    expect(controlIn(document.getElementById('none'))).toBe(document.getElementById('none'))
    expect(controlIn(null)).toBeNull()
  })
})

describe('focusFirstInvalid', () => {
  // Fails without: a held save would leave focus where it was, or take it to the last faulty control or the fallback while one is faulty.
  it('focuses the first faulty control inside the root, else the fallback', () => {
    document.body.innerHTML = '<form id="root"><input id="fine"><input id="one" aria-invalid="true"><input id="two" aria-invalid="true"></form><button id="save">Save</button>'
    const root = document.getElementById('root')
    const save = document.getElementById('save')

    expect(firstInvalid(root, save)).toBe(document.getElementById('one'))
    focusFirstInvalid(root, save)
    expect(document.activeElement).toBe(document.getElementById('one'))

    document.getElementById('one')!.removeAttribute('aria-invalid')
    document.getElementById('two')!.removeAttribute('aria-invalid')
    focusFirstInvalid(root, save)
    expect(document.activeElement).toBe(save)

    expect(firstInvalid(null, save)).toBe(save)
    expect(() => focusFirstInvalid(null, null)).not.toThrow()
  })

  // Fails without: a held save taking the person to a field refused last time, or to the fallback where the refused field itself holds it.
  it('passes over the refused places while another control is faulty', () => {
    document.body.innerHTML = '<form id="root"><input id="own" aria-invalid="true"><div id="box"><input aria-invalid="true"></div><input id="holds" aria-invalid="true"></form>'
    const root = document.getElementById('root')
    const holds = document.getElementById('holds')!

    expect(firstInvalid(root, null, ['own', 'box', 'gone'])).toBe(holds)
    holds.remove()
    expect(firstInvalid(root, null, ['own', 'box'])).toBe(document.getElementById('own'))
  })

  // Fails without: a held save taking the person to the first refused field where a later one, refused as well, holds it by its number or its kept text.
  it.each([
    ['a number its box refuses', '<input id="holds" type="number" max="1" value="5" aria-invalid="true">'],
    ['a kept text', '<div data-kept-texts><button id="holds">Remove</button></div>'],
  ])('goes to %s where every faulty control was refused', (_name, holding) => {
    document.body.innerHTML = `<form id="root"><input id="own" aria-invalid="true"><div id="box">${holding}</div></form>`

    expect(firstInvalid(document.getElementById('root'), null, ['own', 'box'])).toBe(document.getElementById('holds'))
  })
})

describe('readAgainAfterStale', () => {
  const after = (outcome: { alert: string }, read: boolean) => (read ? null : { alert: `${outcome.alert} again` })

  // Fails without: a read that came through leaves the refusal on the page, or leaves focus where it was.
  it('clears the refusal and focuses the heading when the read changed the data', async () => {
    document.body.innerHTML = '<main><h1>Fences</h1></main>'
    const data = ref<unknown>('old')
    const outcome = ref<{ alert: string } | null>({ alert: 'Stale' })

    await readAgainAfterStale(data, async () => { data.value = 'new' }, outcome, after)

    expect(outcome.value).toBeNull()
    expect(document.activeElement).toBe(document.querySelector('h1'))
  })

  // Fails without: a read that failed drops the refusal and its button, or moves focus away from them.
  it('keeps the refusal as the words say and leaves focus where it is when the data did not change', async () => {
    document.body.innerHTML = '<main><h1>Fences</h1></main><button id="b">b</button>'
    document.getElementById('b')!.focus()
    const data = ref<unknown>('old')
    const outcome = ref<{ alert: string } | null>({ alert: 'Stale' })

    await readAgainAfterStale(data, async () => undefined, outcome, after)

    expect(outcome.value).toEqual({ alert: 'Stale again' })
    expect(document.activeElement).toBe(document.getElementById('b'))
  })

  // Fails without: a page with no refusal on show throws on the missing outcome.
  it('reads again and sets no outcome when there is none', async () => {
    document.body.innerHTML = '<main><h1>Fences</h1></main>'
    const outcome = ref<{ alert: string } | null>(null)

    await readAgainAfterStale(ref<unknown>('old'), async () => undefined, outcome, after)

    expect(outcome.value).toBeNull()
  })
})

describe('pageTo', () => {
  // Fails without: the first page carries a page number, or a later page loses the filters of the list.
  it('names the page only after the first, and keeps the filters and the params', () => {
    expect(pageTo('runs', undefined, 3, { thread: 't1' })).toEqual({ name: 'runs', query: { thread: 't1', page: '3' } })
    expect(pageTo('runs', undefined, 1, { thread: 't1' })).toEqual({ name: 'runs', query: { thread: 't1' } })
    expect(pageTo('cases', { slug: 'news' }, 2)).toEqual({ name: 'cases', params: { slug: 'news' }, query: { page: '2' } })
  })
})

describe('pagesAround', () => {
  // Fails without: previous points past the last page of a hand-written address, or a page that does not exist is offered.
  it('offers the page before, never past the last one, and the page after, none at the ends', () => {
    const data = ref<{ page: number; pages: number } | null>(null)
    const { previous, next } = pagesAround(data, (page) => page)

    expect([previous.value, next.value]).toEqual([null, null])

    data.value = { page: 1, pages: 3 }
    expect([previous.value, next.value]).toEqual([null, 2])

    data.value = { page: 3, pages: 3 }
    expect([previous.value, next.value]).toEqual([2, null])

    data.value = { page: 9, pages: 3 }
    expect([previous.value, next.value]).toEqual([3, null])
  })
})

describe('walkToolbar', () => {
  const toolbar = (): { bar: HTMLElement; buttons: HTMLButtonElement[] } => {
    const bar = document.createElement('div')
    bar.innerHTML = '<button>a</button><button>b</button><button>c</button>'
    document.body.append(bar)

    return { bar, buttons: [...bar.querySelectorAll('button')] }
  }
  const press = (bar: HTMLElement, key: string): KeyboardEvent => {
    const event = new KeyboardEvent('keydown', { key, cancelable: true })
    walkToolbar(bar, event)

    return event
  }

  afterEach(() => document.body.replaceChildren())

  // Fails without: the arrows stop at the ends in place of going round, or Home and End go nowhere.
  it('moves between the buttons, round past either end, and to the first and the last', () => {
    const { bar, buttons } = toolbar()
    buttons[2]!.focus()

    expect(press(bar, 'ArrowRight').defaultPrevented).toBe(true)
    expect(document.activeElement).toBe(buttons[0])
    press(bar, 'ArrowLeft')
    expect(document.activeElement).toBe(buttons[2])
    press(bar, 'Home')
    expect(document.activeElement).toBe(buttons[0])
    press(bar, 'End')
    expect(document.activeElement).toBe(buttons[2])
  })

  // Fails without: a key the toolbar does not walk by, or one pressed while no button of it has the focus, is taken from the page.
  it('leaves another key, and a key pressed outside its buttons, to the page', () => {
    const { bar, buttons } = toolbar()
    buttons[1]!.focus()

    expect(press(bar, 'ArrowDown').defaultPrevented).toBe(false)
    expect(document.activeElement).toBe(buttons[1])

    buttons[1]!.blur()
    expect(press(bar, 'ArrowRight').defaultPrevented).toBe(false)
    expect(document.activeElement).toBe(document.body)
  })
})

describe('showControl', () => {
  afterEach(() => document.body.replaceChildren())

  // Fails without: a fault's link scrolls to its field but leaves the focus where it was, or focuses the field's box.
  it('brings the control in the place of this id to the middle and focuses it', () => {
    document.body.innerHTML = '<div id="field" tabindex="-1"><label>Id <input></label></div>'
    const control = document.querySelector('input')!
    const scrolled: ScrollIntoViewOptions[] = []
    control.scrollIntoView = (options) => void scrolled.push(options as ScrollIntoViewOptions)

    showControl('field', 'center')

    expect(scrolled).toEqual([{ block: 'center' }])
    expect(document.activeElement).toBe(control)
  })

  // Fails without: the focus going past a control that is shut, and to the place itself where no control of it is open.
  it.each([
    ['<input type="checkbox" disabled><input type="checkbox" class="to">', '.to'],
    ['<input type="checkbox" aria-invalid="true" disabled><button class="to">Add</button>', '.to'],
    ['<input type="checkbox" disabled>', '#field'],
    ['<p>This tool takes no arguments.</p>', '#field'],
  ])('focuses what can take the focus in %s', (inside, to) => {
    document.body.innerHTML = `<div id="field">${inside}</div>`

    showControl('field')

    expect(document.activeElement).toBe(document.querySelector(to))
  })

  // Fails without: a field that is itself a shut control leading to what stands around it, since it takes no focus.
  it('goes to what frames a control that is shut itself', () => {
    document.body.innerHTML = '<div id="frame"><input id="field" disabled></div>'

    showControl('field')

    expect(document.activeElement).toBe(document.getElementById('frame'))
  })

  // Fails without: what the control and its place are described by seen, the first named last, then the control again.
  it('brings what is said of the control into view, and the control after it', () => {
    document.body.innerHTML =
      '<div id="field" aria-describedby="all"><input aria-describedby="problem help"></div>' +
      '<p id="problem"></p><p id="help"></p><p id="all"></p>'
    const scrolled: string[] = []
    for (const one of document.querySelectorAll('p, input')) {
      one.scrollIntoView = () => void scrolled.push(one.id || one.localName)
    }

    showControl('field')

    expect(scrolled).toEqual(['input', 'all', 'help', 'problem', 'input'])
  })
})

describe('focusDrawn', () => {
  afterEach(() => document.body.replaceChildren())

  // Fails without: the focus goes to a box before the tick that draws it, while the ref still holds nothing.
  it('focuses what the ref holds once the next tick has drawn it', async () => {
    const box = ref<HTMLElement | null>(null)
    const focusing = focusDrawn(box)
    const drawn = document.createElement('div')
    drawn.tabIndex = -1
    document.body.append(drawn)
    box.value = drawn

    await focusing

    expect(document.activeElement).toBe(drawn)
  })
})

describe('focusDrawnId', () => {
  afterEach(() => document.body.replaceChildren())

  // Fails without: the focus goes to the element before the tick that draws it, when it is not yet in the page.
  it('focuses the element of the id once the next tick has drawn it', async () => {
    const focusing = focusDrawnId('drawn-later')
    const drawn = document.createElement('div')
    drawn.id = 'drawn-later'
    drawn.tabIndex = -1
    document.body.append(drawn)

    await focusing

    expect(document.activeElement).toBe(drawn)
  })
})

describe('focusFirstProblem', () => {
  const box = () => {
    const focused: string[] = []
    const of = (name: string) => ({ focus: () => void focused.push(name) })

    return { focused, of }
  }

  // Fails without: a refused save focuses a field later in the form, or the alert, while an earlier field has a problem.
  it('focuses the first field in the order given that has a problem, and the fallback when none has', () => {
    const { focused, of } = box()
    const targets = { name: () => of('name'), text: () => of('text') }

    focusFirstProblem(['name', 'text'], { name: [], text: ['Required.'] }, targets, of('alert'))
    focusFirstProblem(['name', 'text'], { name: ['Taken.'], text: ['Required.'] }, targets, of('alert'))
    focusFirstProblem(['name', 'text'], { name: [], text: [] }, targets, of('alert'))

    expect(focused).toEqual(['text', 'name', 'alert'])
  })

  // Fails without: a field not drawn yet throws, or a missing alert box does.
  it('moves nothing where the target or the fallback is not drawn', () => {
    expect(() => focusFirstProblem(['name'], { name: ['Taken.'] }, { name: () => null }, null)).not.toThrow()
    expect(() => focusFirstProblem(['name'], { name: [] }, { name: () => undefined }, null)).not.toThrow()
  })
})

describe('useMedia', () => {
  // Fails without: the page keeping the width it first had, or still listening after it is gone.
  it('follows the query while mounted and stops when unmounted', async () => {
    const listeners = new Set<(event: MediaQueryListEvent) => void>()
    const original = window.matchMedia
    window.matchMedia = ((query: string) => ({
      matches: query === '(min-width: 10rem)',
      addEventListener: (_: string, listener: (event: MediaQueryListEvent) => void) => listeners.add(listener),
      removeEventListener: (_: string, listener: (event: MediaQueryListEvent) => void) => listeners.delete(listener),
    })) as unknown as typeof window.matchMedia
    let holds: Ref<boolean> | null = null
    const app = createApp(defineComponent({ setup: () => { holds = useMedia('(min-width: 10rem)') }, render: () => null }))

    app.mount(document.createElement('div'))

    expect(holds!.value).toBe(true)

    for (const listener of listeners) {
      listener({ matches: false } as MediaQueryListEvent)
    }

    expect(holds!.value).toBe(false)

    app.unmount()

    expect(listeners.size).toBe(0)

    window.matchMedia = original
  })
})

// Fails without: the query left out where no flow is chosen, which would ask for the evaluations of a flow with no name.
it('leads to the evaluations of one flow, or to all of them where none is given', () => {
  expect(evaluationsPlace('thanks')).toEqual({ name: 'evaluations', query: { flow: 'thanks' } })
  expect(evaluationsPlace('')).toEqual({ name: 'evaluations', query: {} })
})

describe('prefersStill', () => {
  // Fails without: the browser asked whether it wants nothing to move.
  it('is true where the browser asks for reduced motion, and false where it cannot be asked', () => {
    const media = (asks: boolean) => (query: string) => ({ matches: asks && query === '(prefers-reduced-motion: reduce)' })

    expect([prefersStill(media(true)), prefersStill(media(false)), prefersStill(undefined)]).toEqual([true, false, false])
  })
})
