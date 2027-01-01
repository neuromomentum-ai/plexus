import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { FENCE_WORDS, FENCES_SHAPE } from '../fences/form'
import { FENCES } from '../fences/page'
import { read as draftRead, write } from '../drafts/store'
import { drawn, keepsItsEdits, line, opensPage, pressed, save, typeIn } from '../drafts/testing'
import { control, labelled } from '../testing'
import FencesForm from './FencesForm.vue'

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, put }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const read = (stamp: string, tag: string, fences = true) => ({
  flow: { slug: 'news', name: 'News' },
  can: { fences },
  fences: { stamp, settings: { limits: [{ name: 'callers', by: 'caller', tag, max: 5, per_hours: 1, host: { a: 1 } }], budget: { day: 1, month: 9, currency: 'USD', usd_rate: 1 }, refused: { rate: 'Later.' } }, spend: null, changes: [] as unknown[] },
})

beforeEach(() => {
  get.mockReset().mockResolvedValue(read('a', 'one'))
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'c' })
})

describe('the fences keep their edits', () => {
  keepsItsEdits({
    place: 'fences',
    id: 'news',
    shape: FENCES_SHAPE,
    open: opensPage(FencesForm, { slug: 'news' }),
    box: (root) => labelled(root, FENCES.tag)[0],
    sends: put,
    savedSince: () => get.mockResolvedValue(read('b', 'two')),
    boxed: { heading: 'The fences were not saved', unanswered: "No answer came: the fences may have been saved. Look at the flow's page before saving them again." },
    denied: () => get.mockResolvedValue(read('a', 'one', false)),
    question: FENCES.leaveQuestion,
    since: 'These fences have',
    gone: { now: () => get.mockRejectedValue(new ApiError(404)), says: FENCE_WORDS.gone },
  })

  const open = opensPage(FencesForm, { slug: 'news' })
  const chainBox = (root: HTMLElement) => control(root, FENCES.chainBudget)
  const bounded = () => {
    const shown = read('a', 'one')

    return { ...shown, fences: { ...shown.fences, chain_default: 2, settings: { ...shown.fences.settings, chain_budget: 0.5 } } }
  }

  // Fails without: the field, its value as read, its help with the default, or an emptied field sent as null.
  it('shows the chain budget, and sends null once it is emptied', async () => {
    get.mockResolvedValue(bounded())
    const root = await open()

    expect(chainBox(root).value).toBe('0.5')
    expect(root.textContent).toContain(FENCES.chainHelp(2))

    await typeIn(chainBox(root), '')
    await save(root)

    expect(put.mock.calls[0]![1].fences).toHaveProperty('chain_budget', null)
  })

  // Fails without: the server's sentence of the chain budget under its field.
  it("says the server's sentence under the chain budget", async () => {
    put.mockRejectedValueOnce(new ApiError(422, null, { message: 'The fences have problems.', problems: { chain_budget: ['settings.chain_budget must be a number above 0'] } }))
    const root = await open()

    await typeIn(chainBox(root), '0')
    await save(root)

    expect(chainBox(root).getAttribute('aria-invalid')).toBe('true')
    expect(root.textContent).toContain('Must be a number above 0.')
  })

  // Fails without: a typed chain budget that is not kept, not put back by Continue, or left by Discard.
  it.each(['Continue', 'Discard'])('keeps a typed chain budget, and answers %s', async (answer) => {
    get.mockResolvedValue(bounded())
    await typeIn(chainBox(await open()), '7')
    await vi.advanceTimersByTimeAsync(2000)
    const again = await open()
    vi.spyOn(window, 'confirm').mockReturnValue(true)

    await pressed(again, answer)

    expect(chainBox(again).value).toBe(answer === 'Continue' ? '7' : '0.5')
    expect(draftRead('fences', 'news') === null).toBe(answer === 'Discard')
  })

  // Fails without: edits kept before the field was added, put into the form with no chain budget of theirs.
  it('does not open a draft of the shape before the chain budget', async () => {
    await typeIn(labelled(await open(), FENCES.tag)[0]!, 'typed')
    await vi.advanceTimersByTimeAsync(2000)
    write({ ...draftRead('fences', 'news')!, shape: 1 })

    const again = await open()
    await drawn()

    expect(line(again)).toContain('cannot be continued here')
  })
})

describe('the fences beside their form', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    localStorage.clear()
  })

  afterEach(() => {
    vi.useRealTimers()
    localStorage.clear()
  })

  const open = opensPage(FencesForm, { slug: 'news' })
  const column = (root: HTMLElement): HTMLElement =>
    [...root.querySelectorAll('h2')].find((one) => one.textContent === 'Its last changes')!.closest('section')!

  // Fails without: the column's block of the flow's last changes, with the sentence of none.
  it('says that no change of its settings is recorded', async () => {
    const last = column(await open())

    expect(last.textContent).toContain(FENCES.noChange)
    expect(last.querySelector('a')!.textContent).toBe(FENCES.all)
    expect(last.querySelector('form')).toBeNull()
  })

  // Fails without: a line in the column for each change of the flow's settings.
  it('lists a line for each change of its settings', async () => {
    const shown = read('a', 'one')
    const change = { id: 4, at: '2026-12-05T10:12:00Z', actor: 'ada@example.com', via: 'dashboard', changes: [] }
    get.mockResolvedValue({ ...shown, fences: { ...shown.fences, changes: [change, { ...change, id: 3 }] } })

    expect(column(await open()).querySelectorAll('li')).toHaveLength(2)
  })

  // Fails without: the column kept from one who may not change the fences.
  it('draws no column for one who may not change them', async () => {
    get.mockResolvedValue(read('a', 'one', false))

    expect([...(await open()).querySelectorAll('h2')].map((one) => one.textContent)).not.toContain('Its last changes')
  })
})
