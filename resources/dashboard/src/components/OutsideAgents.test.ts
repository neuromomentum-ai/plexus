import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import { ApiError } from '../api'
import type { AgentsRead } from '../offers'
import { agentsOf, agentTokenOf } from '../offers/fixture'
import { boxes, button, configuredAt, control, describing, flush, mountsApps, PlaceStub, press, settle, type, words } from '../testing'
import { TOKEN } from '../tokens'
import OutsideAgents from './OutsideAgents.vue'

const { post, remove } = vi.hoisted(() => ({ post: vi.fn(), remove: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), post, remove }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const { mount } = mountsApps()
const SECRET = `plx_${'a'.repeat(40)}`
const NO_ADDRESS = 'No address answers on this host: its configuration names no path for outside agents.'
const NOTHING_OFFERED = 'No flow is offered yet. A flow is offered on its own page, in the box As a tool for outside agents.'
const FOOT = 'A token is shown once, when it is made. Deleting one shuts out whoever holds it, at once.'

let root: HTMLElement
let said: string[]
/** What the page reads next, and how often it has read. */
let next: AgentsRead
let reads: number
const agents = ref<AgentsRead>(agentsOf())
const may = ref(true)
const busy = ref(false)
/** What a read of the page waits for. */
let reading: Promise<void>

beforeEach(() => {
  configuredAt()
  post.mockReset().mockResolvedValue({ made: null, token: SECRET })
  remove.mockReset().mockResolvedValue({ deleted: true })
})

afterEach(() => {
  vi.unstubAllGlobals()
})

/** The box with what the page read, for one who may make a token. */
function box(read: AgentsRead = agentsOf(), allowed = true): void {
  agents.value = next = read
  may.value = allowed
  busy.value = false
  reading = Promise.resolve()
  said = []
  reads = 0
  const reread = async (): Promise<boolean> => {
    reads++
    await reading
    agents.value = next

    return true
  }
  const drawn = () => h(OutsideAgents, { agents: agents.value, may: may.value, busy: busy.value, reread, onSaid: (sentence: string) => said.push(sentence) })
  ;({ root } = mount({ render: drawn }, { before: (app) => app.component('RouterLink', PlaceStub) }))
}

/** Each row of the lists as its texts, one after another. */
const rows = () => [...root.querySelectorAll('li')].map((row) => [...row.querySelectorAll('h3, span, a, button, p')].filter((one) => one.children.length === 0).map((one) => words(one)).join(' '))
const names = () => [...root.querySelectorAll('button')].map((one) => one.getAttribute('aria-label') ?? words(one))
/** The sentences of the box that stand in no list. */
const lines = () => [...root.querySelectorAll('section p')].filter((line) => line.closest('li') === null).map((line) => words(line))
const dialog = () => root.querySelector<HTMLDialogElement>('dialog[open]')

async function submit(): Promise<void> {
  dialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
  await flush()
  await settle()
}

/** The window opened, with the name typed. */
async function naming(name = 'desk-agent'): Promise<void> {
  button(root, 'Make a token').focus()
  await press(root, 'Make a token')
  await type(control(root, 'Name'), name)
}

describe('the box of the outside agents', () => {
  // Fails without: the address, a row for each flow offered and each token, and the buttons of one who may.
  it('says where the flows are reached, which are offered and whose tokens there are', () => {
    box()

    expect(words(root.querySelector('h2'))).toBe('Outside agents')
    expect(lines()).toEqual([
      'The flows offered as tools are reached at one address, over MCP. An agent shows a token and sees only the flows its token may call.',
      'The address',
      'Copy the address',
      'Give it to the agent as the address of a remote MCP server, and a token as its bearer token.',
      'Flows offered',
      'Tokens',
      FOOT,
    ])
    expect(words(root.querySelector('code'))).toBe('https://shop.example/agents/mcp')
    expect(rows()).toEqual([
      'morning_stories Morning stories 14 calls in the last 24 hours',
      'send_invoice Invoices No call in the last 24 hours',
      'editor-assistant plx_…a1b2 Delete May call every flow that is offered. Made on 30 Dec 2026 by Ona. Last used 30 Dec 2026, 14:02 UTC.',
      'desk-agent plx_…9c3e Delete May call morning_stories. Made on 30 Dec 2026 by Ona. Never used.',
    ])
    expect([...root.querySelectorAll('a')].map((link) => link.getAttribute('href'))).toEqual(['/flows/morning-stories/versions', '/flows/invoices/versions'])
    expect(names()).toEqual(['Copy the address', 'Make a token', 'Delete the token editor-assistant', 'Delete the token desk-agent'])
  })

  // Fails without: the server's sentence in the place of the address, and no token made where none could be used.
  it('says why no address answers, and has no token made', () => {
    box(agentsOf({ address: null, off: NO_ADDRESS }))

    expect(lines().slice(1, 4)).toEqual(['The address', NO_ADDRESS, 'Flows offered'])
    expect(names()).toEqual(['Delete the token editor-assistant', 'Delete the token desk-agent'])
  })

  // Fails without: a sentence in the place of each empty list.
  it('says that no flow is offered and no token made', () => {
    box(agentsOf({ offered: [], tokens: [] }))

    expect(lines().slice(4)).toEqual(['Flows offered', NOTHING_OFFERED, 'Tokens', 'No token is made yet.', FOOT])
  })

  // Fails without: the warning in the row of a flow with no active version, and in no other.
  it('says which flow agents do not see now', () => {
    const [stories, invoice] = agentsOf().offered
    box(agentsOf({ offered: [{ ...stories!, calls: 1, shown: false }, invoice!], tokens: [] }))

    expect(rows()).toEqual([
      'morning_stories Morning stories 1 call in the last 24 hours Not shown to agents now: the flow has no active version.',
      'send_invoice Invoices No call in the last 24 hours',
    ])
  })

  // Fails without: the buttons kept from one the gate does not allow, and the sentence that says so.
  it('gives a reader the address and no other button', () => {
    box(agentsOf(), false)

    expect(names()).toEqual(['Copy the address'])
    expect(lines().at(-1)).toBe('A token is shown once, when it is made. You may read this; offering a flow and making or deleting a token are for one the triggerPlexus gate allows.')
  })

  // Fails without: the names of more flows than one joined, and a token whose flows are all no longer offered.
  it.each([
    [['a', 'b', 'c'], 'May call a, b and c.'],
    [[], 'May call no flow now: none of those chosen for it is offered.'],
  ])('says what a token for %j may call', (flows, says) => {
    box(agentsOf({ offered: [], tokens: [agentTokenOf({ flows })] }))

    expect(rows()[0]).toContain(`Delete ${says} Made on`)
  })
})

describe("the window of an outside agent's token", () => {
  // Fails without: every flow as the choice at the start, sent as null, with the words of this kind of token.
  it('makes a token for every flow and shows it once', async () => {
    box()
    await naming()
    expect(words(dialog()!.querySelector('h2'))).toBe('Make a token for an outside agent')
    expect(describing(root, control(root, 'Name'))).toBe('Whose token it is. A run it starts names it.')
    expect([...dialog()!.querySelectorAll('[role="radio"]')].map((one) => [words(one), one.getAttribute('aria-checked')])).toEqual([
      ['Every flow that is offered', 'true'],
      ['Only the flows chosen here', 'false'],
    ])
    await submit()

    expect(post.mock.calls).toEqual([['agent-tokens', { name: 'desk-agent', flows: null }]])
    expect([...dialog()!.querySelectorAll('h2, p, code')].map((one) => words(one)).filter((line) => line !== '')).toEqual([
      'The token desk-agent is made',
      'This is the only time it is shown. Copy it now and give it to the agent that will call the flows. Plexus keeps no copy it could show you again: a lost token is deleted and a new one made.',
      SECRET,
    ])

    next = agentsOf({ tokens: [agentTokenOf({ id: 3, name: 'desk-agent' })] })
    await press(root, TOKEN.close)
    expect([dialog(), root.textContent!.includes(SECRET), reads]).toEqual([null, false, 1])
    expect(rows().at(-1)).toContain('desk-agent')
    expect(document.activeElement).toBe(button(root, 'Make a token'))
  })

  // Fails without: Escape held while the token is shown, also once a read takes the right to make one away.
  it('is not closed by Escape while the token is shown, nor by a read', async () => {
    box()
    await naming()
    await submit()
    may.value = false
    await nextTick()
    const escape = new Event('cancel', { cancelable: true })
    dialog()!.dispatchEvent(escape)
    dialog()!.close()
    await settle()

    expect([escape.defaultPrevented, words(dialog()!.querySelector('code')), words(dialog()!.querySelector('[role="status"]'))]).toEqual([true, SECRET, TOKEN.onlyNow])
  })

  // Fails without: the focus given to the box as the window closes, where a read has taken the button that opened it.
  it.each([
    ['a refusal', new ApiError(403), 'Cancel'],
    ['the token shown', null, TOKEN.close],
  ])('leaves the focus in the box once the right went, closed after %s', async (_, refusal, closing) => {
    box()
    await naming()

    if (refusal !== null) {
      post.mockRejectedValueOnce(refusal)
    }

    await submit()
    may.value = false
    await nextTick()
    await press(root, closing)

    expect([dialog(), document.activeElement]).toEqual([null, root.querySelector('section')])
  })

  // Fails without: the flows ticked sent by their slugs, those that are offered no longer left out, under words said once.
  it('makes a token for the flows chosen', async () => {
    box()
    await naming()
    await press(root, 'Only the flows chosen here')
    expect(dialog()!.querySelector('legend')!.className).toBe('sr-only')
    expect(boxes(dialog()!).slice(1).map((one) => describing(root, one))).toEqual(['Morning stories', 'Invoices'])
    boxes(dialog()!)[1]!.click()
    boxes(dialog()!)[2]!.click()
    agents.value = agentsOf({ offered: agentsOf().offered.slice(1) })
    await nextTick()
    await submit()

    expect(post.mock.calls).toEqual([['agent-tokens', { name: 'desk-agent', flows: ['invoices'] }]])
  })

  // Fails without: the server's sentence under the flows and heard of each, the focus on the first, the page read again.
  it('says what is wrong with the flows chosen', async () => {
    box()
    await naming()
    await press(root, 'Only the flows chosen here')
    post.mockRejectedValueOnce(new ApiError(422, null, { message: 'Choose at least one flow.', problems: { flows: ['Choose at least one flow.'] } }))
    await submit()

    expect(post.mock.calls[0]![1].flows).toEqual([])
    const first = boxes(dialog()!)[1]!
    expect(describing(root, first)).toContain('Choose at least one flow.')
    expect([document.activeElement, dialog()!.querySelector('[role="alert"]'), reads]).toEqual([first, null, 1])
  })

  // Fails without: the fault of the flows cleared as a flow is ticked and as the pair is turned.
  it.each([
    ['a flow is ticked', () => boxes(dialog()!)[1]!.click()],
    ['the pair is turned and turned back', async () => {
      await press(root, 'Every flow that is offered')
      await press(root, 'Only the flows chosen here')
    }],
  ])('takes the fault of the flows back once %s', async (_, mend) => {
    box()
    await naming()
    await press(root, 'Only the flows chosen here')
    post.mockRejectedValueOnce(new ApiError(422, null, { problems: { flows: ['Choose at least one flow.'] } }))
    await submit()
    await mend()
    await nextTick()

    expect(words(dialog())).not.toContain('Choose at least one flow.')
  })

  // Fails without: the name, the side and the flows ticked forgotten as the window opens again.
  it('begins anew at each opening', async () => {
    box()
    await naming()
    await press(root, 'Only the flows chosen here')
    boxes(dialog()!)[1]!.click()
    await press(root, 'Cancel')
    await press(root, 'Make a token')

    expect([control(root, 'Name').value, words(dialog()!.querySelector('[aria-checked="true"]'))]).toEqual(['', 'Every flow that is offered'])
    await press(root, 'Only the flows chosen here')
    expect(boxes(dialog()!).slice(1).map((one) => one.checked)).toEqual([false, false])
  })

  // Fails without: the sentence in the place of a list with no row, which takes the focus and is described by the fault.
  it('says that no flow is offered to choose from', async () => {
    box(agentsOf({ offered: [] }))
    await naming()
    await press(root, 'Only the flows chosen here')
    post.mockRejectedValueOnce(new ApiError(422, null, { problems: { flows: ['Choose at least one flow.'] } }))
    await submit()

    expect([words(document.activeElement), describing(root, document.activeElement!)]).toEqual([NOTHING_OFFERED, 'Choose at least one flow.'])
  })

  // Fails without: a taken name under the name, the gate's refusal in this token's words, and the list read after each.
  it.each([
    [new ApiError(422, null, { problems: { name: ["An outside agent's token is already named desk-agent, whatever the case of its letters."] } }), "An outside agent's token is already named desk-agent, whatever the case of its letters."],
    [new ApiError(403), 'You may not make or delete the tokens of outside agents.'],
    [new ApiError(502), 'No answer came: the token may have been made. Look at the list before making it again.'],
  ])('reads the list again after a refusal', async (error, says) => {
    box()
    await naming()
    post.mockRejectedValueOnce(error)
    await submit()

    expect(words(dialog())).toContain(says)
    expect(reads).toBe(1)
  })

  // Fails without: the refusal kept until the list is read again, so that the flows it is said under are those offered now.
  it('says the refusal once the list is read', async () => {
    box()
    await naming()
    post.mockRejectedValueOnce(new ApiError(403))
    let answer = (): void => {}
    reading = new Promise((resolve) => (answer = resolve))
    await submit()
    expect([reads, dialog()!.querySelector('[role="alert"]')]).toEqual([1, null])

    answer()
    await flush()
    expect(words(dialog()!.querySelector('[role="alert"]'))).toBe('You may not make or delete the tokens of outside agents.')
  })

  // Fails without: the name as the server stored it, over the token.
  it('shows the token under the name the server gave it', async () => {
    box()
    await naming(' desk-agent ')
    post.mockResolvedValueOnce({ made: agentTokenOf({ name: 'desk' }), token: SECRET })
    await submit()

    expect(words(dialog()!.querySelector('h2'))).toBe('The token desk is made')
  })
})

describe("deleting an outside agent's token", () => {
  // Fails without: the question first, the token's own address, and what is said, read and focused after.
  it('asks first', async () => {
    box()
    button(root, 'Delete').click()
    await settle()
    expect([...dialog()!.querySelectorAll('h2, p')].map((one) => words(one)).filter((line) => line !== '')).toEqual([
      'Delete the token editor-assistant?',
      'Whoever sends with it is refused from now on. This cannot be undone.',
    ])
    expect(remove).not.toHaveBeenCalled()

    next = agentsOf({ tokens: [] })
    await submit()
    expect(remove.mock.calls).toEqual([['agent-tokens/1']])
    expect([dialog(), said, reads, document.activeElement]).toEqual([null, ['editor-assistant is deleted.'], 1, button(root, 'Make a token')])
  })

  // Fails without: the delete held while a write of the page is on its way.
  it('waits for a write of the page', async () => {
    box()
    busy.value = true
    await nextTick()
    button(root, 'Delete').click()
    await settle()

    expect([button(root, 'Delete').getAttribute('aria-disabled'), dialog()]).toEqual(['true', null])
  })

  // Fails without: the gate's refusal in this token's words, in the question.
  it('says a refusal in the question', async () => {
    box()
    button(root, 'Delete').click()
    await settle()
    remove.mockRejectedValueOnce(new ApiError(403))
    await submit()

    expect([words(dialog()!.querySelector('[role="alert"]')), said]).toEqual(['You may not make or delete the tokens of outside agents.', []])
  })
})
