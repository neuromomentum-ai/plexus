import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../api'
import { drawn, keepsItsEdits, leaves, line, opensPage, pressed, save, typeIn, writtenElsewhere } from '../drafts/testing'
import { read } from '../drafts/store'
import { SETTINGS as WORDS, SETTINGS_SHAPE } from '../settings/page'
import { configuredAt } from '../testing'
import type { PlexusSettings, SettingKey, SettingShown } from '../types'
import Settings from './Settings.vue'

const { get, post, put, patch, remove } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), remove: vi.fn() }))

vi.mock('../api', async (original) => ({ ...(await original<typeof import('../api')>()), get, post, put, patch, remove }))
vi.mock('vue-router', async () => (await import('../drafts/testing')).routerStub)

const shown = (value: unknown, from: SettingShown['from'] = 'config', config = value): SettingShown => ({ value, config, from, at: null, actor: null })
const settings = (stamp: string, values: Partial<Record<SettingKey, SettingShown>> = {}, configure = true): PlexusSettings => ({
  stamp,
  migrated: true,
  can: { configure },
  values: {
    max_prompt_bytes: shown(1000),
    max_steps: shown(20),
    'evaluations.monthly_limit_usd': shown(null),
    retention_days: shown(30, 'here', 90),
    abandoned_minutes: shown(60),
    'digest.to': shown([]),
    'waits.to': shown([]),
    'waits.shown_characters': shown(20000),
    'failures.to': shown([]),
    ...values,
  } as Record<SettingKey, SettingShown>,
  models: [{ model: 'one', provider: 'anthropic', prices: null, from: 'config', under: null, added: false, off: true, default: false, at: null, actor: null, used_by: 0, temperature: null, temperature_here: null, temperature_by_sdk: false } as never],
  providers: [{ name: 'anthropic', set: true, last4: 'wxyz', default: true } as never],
  wiring: { path: null, connection: null, queue: { connection: null, name: null }, hooks: { path: null, max_bytes: 0 } },
})

const open = opensPage(Settings, {})
const box = (root: ParentNode, key: SettingKey): HTMLInputElement => root.querySelector(`input[id$="-${key.replaceAll('.', '-')}"]`)!
const addressBox = (root: ParentNode): HTMLInputElement => root.querySelector('input[inputmode="email"]')!
const draft = () => read('settings', 'settings')
const keepingFields = (root: ParentNode): HTMLCollection =>
  [...root.querySelectorAll('section')].find((one) => one.querySelector('h2')!.textContent === 'Keeping and mail')!.querySelector('h2 + div')!.children

beforeEach(() => {
  get.mockReset().mockResolvedValue(settings('a'))
  put.mockReset().mockResolvedValue({ saved: true, stamp: 'c' })
  patch.mockReset().mockResolvedValue({})
  post.mockReset()
})

describe('the settings', () => {
  keepsItsEdits({
    place: 'settings',
    id: 'settings',
    shape: SETTINGS_SHAPE,
    open,
    box: (root) => box(root, 'max_steps') ?? undefined,
    sends: put,
    savedSince: () => get.mockResolvedValue(settings('b')),
    denied: () => get.mockResolvedValue(settings('a', {}, false)),
    question: WORDS.leaveQuestion,
    since: 'The settings have',
    wentOn: (root) => root.textContent!.includes(WORDS.saved),
    noCancel: true,
  })

  // Fails without: a value nobody typed, a key's last characters, or anything else the page read, is written to the browser's storage.
  it('holds the values that were typed, which are set back and the addresses left half typed, and nothing else', async () => {
    const root = await open()
    await typeIn(box(root, 'max_steps'), '2x')
    await pressed(root, 'Back to config (90)')
    await pressed(root, 'Add an address')
    await typeIn(addressBox(root), 'half')
    await vi.advanceTimersByTimeAsync(2000)

    expect(draft()!.held).toEqual({
      form: {
        values: { max_steps: '2x', 'digest.to': 'half' },
        back: ['retention_days'],
      },
      unsent: [['digest-to', '[{"text":"half","read":false,"added":true}]']],
    })
    expect(Object.values(localStorage).join()).not.toContain('wxyz')

    const again = await open()
    await pressed(again, 'Continue')
    expect(addressBox(again).value).toBe('half')
    expect(addressBox(again).getAttribute('aria-invalid')).toBe('true')
    expect(again.textContent).toContain(WORDS.backOnSave)
  })

  // Fails without: the edits laid over the values read now; "Continue" would show an older value as edited, and the save would write it.
  it.each([
    ['the config', 'a', shown(75), shown(30, 'here', 120)],
    ['another person', 'b', shown(75, 'here', 60), shown(40, 'here', 120)],
  ])('shows and sends nothing of a value that %s has changed since', async (_, stamp, abandoned, retention) => {
    const first = await open()
    await typeIn(box(first, 'max_steps'), '25')
    await pressed(first, 'Back to config (90)')
    await vi.advanceTimersByTimeAsync(2000)
    get.mockResolvedValue(settings(stamp, { abandoned_minutes: abandoned, retention_days: retention }))

    const root = await open()
    await pressed(root, 'Continue')
    expect([box(root, 'max_steps').value, box(root, 'abandoned_minutes').value, box(root, 'retention_days').value]).toEqual(['25', '75', '120'])

    await save(root)
    expect(put).toHaveBeenCalledWith('settings', { stamp, values: { max_steps: 25, retention_days: null } })
  })

  // Fails without: a draft that says what is stored by now let go; it would be offered again though nothing differs.
  it('keeps nothing once "Continue" shows only what is stored by now', async () => {
    await typeIn(box(await open(), 'max_steps'), '25')
    get.mockResolvedValue(settings('b', { max_steps: shown(25, 'here', 20) }))

    await pressed(await open(), 'Continue')
    expect(draft()).toBeNull()
  })

  // Fails without: the catalog is changed, and the stamp with it, over edits that wait for an answer.
  it('is drawn as for one who may not change it until the line is answered', async () => {
    await typeIn(box(await open(), 'max_steps'), '25')
    const root = await open()

    expect([...root.querySelectorAll('button')].map((one) => one.textContent!.trim())).toEqual(['Continue', 'Discard'])
  })

  // Fails without: the key in KEEPING, or its arm of helpOf().
  it("draws the most a wait's mail shows, with its help line and the config as its source", async () => {
    const root = await open()
    const input = box(root, 'waits.shown_characters')
    const field = [...keepingFields(root)].find((one) => one.contains(input))!

    expect(input.value).toBe('20000')
    expect(root.querySelector(`#${input.getAttribute('aria-describedby')}`)!.textContent).toBe(WORDS.shownHelp)
    expect([...field.querySelectorAll('span')].map((one) => one.textContent!.trim())).toContain('config')
    expect(field.textContent).not.toContain(WORDS.offInConfig)
  })

  // Fails without: failures.to in KEEPING, or the waits' help drawn for it.
  it('draws where a failed run is mailed as the last field of its section, with its own label and help', async () => {
    const root = await open()
    const field = [...keepingFields(root)].at(-1)!

    expect(field.querySelector('span > span')!.textContent).toBe('A run that fails is mailed to')
    expect(field.querySelector('[id$="-failures-to-help"]')!.textContent).toBe(WORDS.failuresHelp)
  })

  describe('after a save', () => {
    /** Saves one value, and edits while the save is on its way. */
    const savedWhileEditing = async (edits: (root: HTMLElement) => Promise<void>): Promise<HTMLElement> => {
      const root = await open()
      await typeIn(box(root, 'max_steps'), '25')
      let answered!: (saved: object) => void
      put.mockReturnValueOnce(new Promise((resolve) => (answered = resolve)))
      await save(root)
      await edits(root)
      get.mockResolvedValue(settings('c', { max_steps: shown(26, 'here'), abandoned_minutes: shown(61) }))
      answered({ saved: true, stamp: 'c' })
      await drawn()

      return root
    }

    // Fails without: what is typed while a save is on its way goes as the settings are read again, or what was sent is sent once more.
    it('leaves what was typed since in its fields, the others as they are read, and sends the later edits alone', async () => {
      const root = await savedWhileEditing(async (page) => {
        await typeIn(box(page, 'retention_days'), '45')
        await pressed(page, 'Add an address')
        await typeIn(addressBox(page), 'half')
      })

      expect(box(root, 'retention_days').value).toBe('45')
      expect(addressBox(root).value).toBe('half')
      expect(box(root, 'max_steps').value).toBe('26')
      expect(box(root, 'abandoned_minutes').value).toBe('61')

      await typeIn(addressBox(root), 'whole@example.com')
      await save(root)
      expect(put.mock.calls.at(-1)).toEqual(['settings', { stamp: 'c', values: { retention_days: 45, 'digest.to': 'whole@example.com' } }])
    })

    // Fails without: leaving after a save says nothing of later edits that are kept nowhere.
    it('asks on leaving with later edits where they are not kept, and asks nothing with none', async () => {
      configuredAt('/plexus', null)
      const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
      const root = await savedWhileEditing((page) => typeIn(box(page, 'retention_days'), '45'))

      expect(leaves.map((leave) => leave())).toContain(false)
      expect(confirm).toHaveBeenCalledTimes(1)

      await save(root)
      await typeIn(box(root, 'max_steps'), '26')
      expect(leaves.map((leave) => leave())).not.toContain(false)
    })

    // Fails without: a value set back in the save that went is set back again by the next one.
    it('no longer sets back what the save set back', async () => {
      const root = await open()
      await pressed(root, 'Back to config (90)')
      get.mockResolvedValue(settings('c', { retention_days: shown(90) }))
      await save(root)
      await typeIn(box(root, 'max_steps'), '25')
      await save(root)

      expect(put.mock.calls.map(([, body]) => body.values)).toEqual([{ retention_days: null }, { max_steps: 25 }])
    })

    // Fails without: the form drawn anew after a save takes the focus out of the page.
    it('keeps the focus on the page where an address was being typed', async () => {
      const root = await open()
      await pressed(root, 'Add an address')
      await typeIn(addressBox(root), 'a@example.com')
      addressBox(root).focus()
      get.mockResolvedValue(settings('c', { 'digest.to': shown(['a@example.com'], 'here') }))
      await save(root)

      expect(root.contains(document.activeElement)).toBe(true)
      expect(document.activeElement).not.toBe(document.body)
    })
  })

  describe('what the kept edits stand on', () => {
    const SINCE = 'The settings have been saved since.'
    /** The stamp the server answers a write with, and the one it answers the reading after it with. */
    const answers = (written: string, readAfter: string): void => {
      put.mockResolvedValue({ saved: true, stamp: written })
      patch.mockResolvedValue({ saved: true, stamp: written })
      post.mockResolvedValue({ saved: true, stamp: written })
      get.mockResolvedValue(settings(readAfter))
    }
    const turnOn = async (root: ParentNode): Promise<void> => {
      root.querySelector<HTMLButtonElement>('button[aria-label="Turn on one"]')!.click()
      await drawn()
    }
    const saveAndTypeOn = async (root: HTMLElement): Promise<void> => {
      let answered!: () => void
      const answer = put()
      put.mockReturnValueOnce(new Promise((resolve) => (answered = () => resolve(answer))))
      await save(root)
      await typeIn(box(root, 'max_steps'), '26')
      answered()
      await drawn()
    }
    const addModel = async (root: HTMLElement): Promise<void> => {
      await pressed(root, 'Add a model')
      await typeIn(root.querySelector<HTMLInputElement>('dialog input')!, 'two')
      root.querySelector('dialog form')!.dispatchEvent(new Event('submit', { cancelable: true }))
      await drawn()
      expect(post).toHaveBeenCalled()
    }
    const WRITES = [
      ['a save with later edits', saveAndTypeOn],
      ['an action of the catalog', turnOn],
      ['a model added', addModel],
    ] as const

    // Fails without: the draft written again with the stamp of the person's own write; a reload would call it a save by somebody since.
    it.each(WRITES)('is the stamp %s was answered with', async (_, write) => {
      const root = await open()
      await typeIn(box(root, 'max_steps'), '25')
      await vi.advanceTimersByTimeAsync(2000)
      answers('b', 'b')
      await write(root)
      await vi.advanceTimersByTimeAsync(2000)

      expect(draft()).toMatchObject({ against: 'b' })
      expect(line(await open())).not.toContain(SINCE)
    })

    // Fails without: the stamp answered told from the one read after it; another person's save between the two would go unsaid.
    it.each(WRITES)('stays what it was where another person saved between %s and the reading after it', async (_, write) => {
      const root = await open()
      await typeIn(box(root, 'max_steps'), '25')
      await vi.advanceTimersByTimeAsync(2000)
      answers('b', 'c')
      await write(root)
      await typeIn(box(root, 'abandoned_minutes'), '61')
      answers('d', 'd')
      await turnOn(root)
      await vi.advanceTimersByTimeAsync(2000)

      expect(draft()).toMatchObject({ against: 'a' })
      expect(line(await open())).toContain(SINCE)
    })

    // Fails without: edits begun after a reading standing on that reading.
    it('is the reading they were begun on', async () => {
      const root = await open()
      answers('b', 'c')
      await turnOn(root)
      await typeIn(box(root, 'max_steps'), '25')
      await vi.advanceTimersByTimeAsync(2000)

      expect(draft()).toMatchObject({ against: 'c' })
    })

    // Fails without: the draft of another tab left as it is; this page's write would put its own stamp on it.
    it("is not changed in another tab's draft", async () => {
      const root = await open()
      await typeIn(box(root, 'max_steps'), '25')
      await vi.advanceTimersByTimeAsync(2000)
      writtenElsewhere('settings', 'settings', { form: { values: { max_steps: '99' }, back: [] }, unsent: [] })
      const theirs = draft()
      answers('b', 'b')
      await turnOn(root)
      await vi.advanceTimersByTimeAsync(2000)

      expect(draft()).toEqual(theirs)
    })
  })

  describe('beside the catalog', () => {
    // Fails without: a model turned on takes the edits of the values with it.
    it('keeps the edits over an action of the catalog', async () => {
      const root = await open()
      await typeIn(box(root, 'max_steps'), '25')
      get.mockResolvedValue(settings('b'))
      root.querySelector<HTMLButtonElement>('button[aria-label="Turn on one"]')!.click()
      await vi.advanceTimersByTimeAsync(2000)

      expect(patch).toHaveBeenCalledTimes(1)
      expect(box(root, 'max_steps').value).toBe('25')
      expect(draft()).not.toBeNull()
    })

    // Fails without: the other "Read them again", of an action of the catalog, gives the edits up.
    it('keeps and offers the edits on "Read them again" after an action refused as stale', async () => {
      const root = await open()
      await typeIn(box(root, 'max_steps'), '25')
      patch.mockRejectedValueOnce(new ApiError(409))
      root.querySelector<HTMLButtonElement>('button[aria-label="Turn on one"]')!.click()
      await drawn()
      get.mockResolvedValue(settings('b'))
      await pressed(root, 'Read them again')

      expect(box(root, 'max_steps').readOnly).toBe(true)
      await pressed(root, 'Continue')
      expect(box(root, 'max_steps').value).toBe('25')
    })
  })

  describe('what a save sends and says', () => {
    // Fails without: a call that throws before it answers leaves the save held as under way, with no word of it.
    it('says a save failed where its call throws', async () => {
      put.mockImplementationOnce(() => {
        throw new Error('broken')
      })
      const root = await open()
      await typeIn(box(root, 'max_steps'), '25')

      await save(root)

      expect(root.querySelector('[role="alert"]')?.textContent).toContain(WORDS.unanswered)
      expect(root.querySelector('button[type="submit"]')!.getAttribute('aria-disabled')).toBeNull()
    })

    // Fails without: an address list nobody touched is sent with the save, and the setting stops following the config.
    it('leaves an address list nobody touched out of what is saved', async () => {
      get.mockResolvedValue(settings('a', { 'digest.to': shown(['a@x.io', 'b@x.io']), 'waits.to': shown(['c@x.io'], 'here', []) }))
      const root = await open()
      await typeIn(box(root, 'max_steps'), '25')

      await save(root)

      expect(put.mock.calls.at(-1)).toEqual(['settings', { stamp: 'a', values: { max_steps: 25 } }])
    })
  })

  describe('a save that waits', () => {
    // Fails without: a held Save does nothing and focus stays where it was, instead of moving to the address that holds it.
    it('moves focus to the faulty address and sends nothing', async () => {
      const root = await open()
      await pressed(root, 'Add an address')
      await typeIn(addressBox(root), 'not an address')
      expect(addressBox(root).getAttribute('aria-invalid')).toBe('true')

      root.querySelector<HTMLButtonElement>('button[type="submit"]')!.focus()
      await save(root)

      expect(put).not.toHaveBeenCalled()
      expect(document.activeElement).toBe(addressBox(root))
    })

    // Fails without: Back to config drawing the rows anew where it sends the text they already send.
    it('leaves no empty address row after Back to config, and saves', async () => {
      get.mockResolvedValue(settings('a', { 'digest.to': shown(['a@x.io'], 'here') }))
      const root = await open()
      await pressed(root, 'Add an address')

      await pressed(root, 'Back to config (a@x.io)')

      expect([...root.querySelectorAll<HTMLInputElement>('input[inputmode="email"]')].map((input) => input.value)).toEqual(['a@x.io'])
      await save(root)
      expect(put).toHaveBeenCalled()
    })
  })

  // Fails without: the save button outside the form tied to it, so that a press of it saves.
  it('saves at a press of the save button', async () => {
    const root = await open()
    await typeIn(box(root, 'max_steps'), '25')

    await pressed(root, WORDS.save)

    expect(put).toHaveBeenCalledWith('settings', { stamp: 'a', values: { max_steps: 25 } })
  })

  // Fails without: the button under the layout naming the form of the side it sends.
  it('names the form of the side by its id on the save button', async () => {
    const root = await open()
    const save = root.querySelector<HTMLButtonElement>('button[type="submit"]')!
    const form = box(root, 'max_steps').closest('form')!

    expect(form.contains(save)).toBe(false)
    expect(form.id).not.toBe('')
    expect(save.getAttribute('form')).toBe(form.id)
  })

  // Fails without: a refused field of the side found and focused where the button stands outside the form.
  it('moves the focus to the first refused field, in the side, at a refused save', async () => {
    const root = await open()
    await pressed(root, 'Add an address')
    await typeIn(addressBox(root), 'not an address')

    root.querySelector<HTMLButtonElement>('button[type="submit"]')!.focus()
    await pressed(root, WORDS.save)

    expect(put).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(addressBox(root))
    expect(addressBox(root).closest('form')!.parentElement!.previousElementSibling!.textContent).toContain(WORDS.providers)
  })

  // Fails without: a link of the row leading to its section.
  it("puts the focus on a section's heading at a press of its link, and leaves the address", async () => {
    const root = await open()
    const address = location.href
    const link = [...root.querySelectorAll('nav a')].find((one) => one.textContent!.trim() === 'Limits') as HTMLAnchorElement

    link.click()

    expect(document.activeElement?.tagName).toBe('H2')
    expect(document.activeElement?.textContent).toBe('Limits')
    expect(location.href).toBe(address)
  })

  // Fails without: the page told that the row stands, and the line of sight read under what the row covers.
  it('marks a section whose heading stands just under the row', async () => {
    const root = await open()
    const limits = [...root.querySelectorAll('h2')].find((one) => one.textContent === 'Limits')!

    expect(root.querySelector('nav')!.hasAttribute('data-sticky-row')).toBe(true)

    for (const [at, heading] of [...root.querySelectorAll('h2')].entries()) {
      heading.style.scrollMarginTop = '21px'
      heading.getBoundingClientRect = () => ({ top: heading === limits ? 66 : at < 2 ? -200 : 900 }) as DOMRect
    }
    document.documentElement.style.scrollPaddingTop = '45px'
    Object.defineProperty(document.documentElement, 'scrollHeight', { configurable: true, value: 5000 })
    window.dispatchEvent(new Event('scroll'))
    await drawn()

    expect(root.querySelector('[aria-current="location"]')!.textContent!.trim()).toBe('Limits')

    document.documentElement.style.scrollPaddingTop = ''
    Reflect.deleteProperty(document.documentElement, 'scrollHeight')
  })

  /** A page with seventeen providers nobody can use beside two that are used, and a model of Plexus nobody touched. */
  const crowded = (): PlexusSettings => {
    const read = settings('a')
    const unused = Array.from({ length: 17 }, (_, at) => ({ name: `idle-${at}`, set: false, last4: null, default: false, models: 0 }))
    const brought = { ...read.models[0]!, model: 'brought', from: 'plexus', off: false } as PlexusSettings['models'][number]

    return { ...read, models: [...read.models, brought], providers: [...read.providers, { name: 'openai', set: false, last4: null, default: false, models: 1 }, ...unused] }
  }
  const rowsOf = (root: ParentNode, part: string): number =>
    [...root.querySelectorAll('section')].find((one) => one.querySelector('h2')!.textContent === part)!.querySelectorAll('tbody tr').length
  const buttonOf = (root: ParentNode, words: string): HTMLButtonElement | undefined =>
    [...root.querySelectorAll('button')].find((one) => one.textContent!.trim() === words)

  // Fails without: the providers nobody uses held back under one button, which shows them and takes them back.
  it('holds back the providers nobody uses until their button is pressed', async () => {
    get.mockResolvedValue(crowded())
    const root = await open()
    const button = buttonOf(root, 'Show the 17 providers with no key and no model')!

    expect(rowsOf(root, 'Providers')).toBe(2)
    expect(button.getAttribute('aria-expanded')).toBe('false')
    expect(document.getElementById(button.getAttribute('aria-controls')!)!.querySelector('table')).not.toBeNull()

    button.click()
    await drawn()

    expect(rowsOf(root, 'Providers')).toBe(19)
    expect([button.textContent!.trim(), button.getAttribute('aria-expanded')]).toEqual(['Show less', 'true'])
  })

  // Fails without: a button drawn only where a row is held.
  it('draws no button where every row is listed', async () => {
    const root = await open()

    expect([...root.querySelectorAll('button[aria-expanded]')]).toEqual([])
  })

  // Fails without: the page keeping a held model shown when an action reads it again.
  it('keeps a held model shown after an action reads the page again', async () => {
    get.mockResolvedValue(crowded())
    const root = await open()

    expect(rowsOf(root, 'Models')).toBe(1)

    await pressed(root, 'Show the 1 model Plexus brings that no node uses')
    await pressed(root, 'Turn on')

    expect(patch).toHaveBeenCalled()
    expect(get).toHaveBeenCalledTimes(2)
    expect(rowsOf(root, 'Models')).toBe(2)
  })

  /** The crowded page with something set here on Plexus's model, then read again with nothing set on it. */
  function setHereThenCleared(off: boolean): void {
    const with_ = (at: string | null, turnedOff: boolean): PlexusSettings => {
      const all = crowded()

      return { ...all, models: all.models.map((model) => (model.model === 'brought' ? { ...model, at, off: turnedOff } : model)) }
    }
    get.mockResolvedValueOnce(with_('2026-12-06T10:00:00Z', off)).mockResolvedValue(with_(null, false))
  }

  // Fails without: a model acted on staying listed after the read that would hold it back.
  it.each([
    ['Back to Plexus', false, '[aria-label="Back to Plexus: brought"]'],
    ['Turn on', true, '[aria-label="Turn on brought"]'],
  ])('keeps a model listed that %s was pressed for', async (_action, off, selector) => {
    setHereThenCleared(off)
    const root = await open()

    root.querySelector<HTMLButtonElement>(selector)!.click()
    await drawn()

    expect(patch).toHaveBeenCalled()
    expect(rowsOf(root, 'Models')).toBe(2)
    expect(buttonOf(root, 'Show the 1 model Plexus brings that no node uses')).toBeUndefined()
  })

  // Fails without: a model saved in its dialog staying listed after the read that would hold it back.
  it('keeps a model listed that was saved in its dialog', async () => {
    setHereThenCleared(false)
    const root = await open()

    root.querySelector<HTMLButtonElement>('[aria-label="Edit brought"]')!.click()
    await drawn()
    const dialog = document.querySelector('dialog')!
    const off = [...dialog.querySelectorAll('label')].find((label) => label.textContent!.includes(WORDS.turnItOff))!
    off.querySelector('input')!.click()
    dialog.querySelector('form')!.requestSubmit()
    await drawn()

    expect(patch).toHaveBeenCalled()
    expect(rowsOf(root, 'Models')).toBe(2)
  })

  // Fails without: a list whose every row is held drawn as nothing, not as a head over no rows.
  it('draws no table where every row of a list is held, and keeps the box its button names', async () => {
    const all = crowded()
    get.mockResolvedValue({ ...all, models: all.models.slice(1), providers: all.providers.slice(2) })
    const root = await open()
    const boxes = [...root.querySelectorAll('button[aria-controls]')].map((button) => document.getElementById(button.getAttribute('aria-controls')!)!)

    expect(boxes.map((one) => one.querySelectorAll('table, ul').length)).toEqual([0, 0])

    await pressed(root, 'Show the 17 providers with no key and no model')

    expect(boxes.map((one) => one.querySelectorAll('table, ul').length)).toEqual([2, 0])
  })
})
