import { describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref } from 'vue'
import AskFirst, { type AskSend, type AskWords } from './AskFirst.vue'
import { mountsApps } from '../testing'

const ask = ref<InstanceType<typeof AskFirst> | null>(null)
/** How often the question said that it is done. */
let done = 0

const { mount, unmount } = mountsApps()

/** Opens the question of `ask` with `words` and what it sends; gives the dialog's element. */
async function asked(words: AskWords, send: AskSend = async () => ({ done: true, alert: null })): Promise<HTMLDialogElement> {
  done = 0
  const { root } = mount({ render: () => h(AskFirst, { ref: ask, onDone: () => done++ }) })
  await ask.value!.open(words, send)
  await nextTick()

  return root.querySelector('dialog')!
}

const plain: AskWords = { heading: 'Delete it?', text: 'It runs no more.', button: 'Delete', keep: 'Keep it' }

describe('AskFirst', () => {
  it('draws a part with code in the mono face, between the words around it', async () => {
    // Fails without: the text of AskWords taking parts, one of them code.
    const dialog = await asked({ ...plain, text: ['From now on each event of ', { code: 'orders' }, ' starts a run.'] })
    const text = dialog.querySelector('p')!

    expect(text.textContent).toBe('From now on each event of orders starts a run.')
    expect(Array.from(text.querySelectorAll('code')).map((code) => code.textContent)).toEqual(['orders'])
  })

  it('draws the act in ink where the question says primary, and in the red of a delete otherwise', async () => {
    // Fails without: the `tone` of AskWords.
    const primary = await asked({ ...plain, tone: 'primary' })
    const act = (dialog: HTMLDialogElement) => dialog.querySelector<HTMLButtonElement>('button[type=submit]')!

    expect(act(primary).classList.contains('primary-action')).toBe(true)
    expect(act(primary).classList.contains('bg-fail')).toBe(false)

    unmount()
    document.body.innerHTML = ''
    const red = await asked(plain)

    expect(act(red).classList.contains('bg-fail')).toBe(true)
    expect(act(red).classList.contains('primary-action')).toBe(false)
  })

  it('keeps the focus on the keep button, which stands before the act', async () => {
    // Fails without: the keep button standing before the act and taking the first focus, as a tone must not change.
    const dialog = await asked({ ...plain, tone: 'primary' })
    const buttons = Array.from(dialog.querySelectorAll('button')).map((button) => button.textContent?.trim())

    expect(buttons).toEqual(['Keep it', 'Delete'])
    expect(document.activeElement?.textContent?.trim()).toBe('Keep it')
  })

  // Fails without: `closed` run after the dialog's closing, and kept back where the question stays open with a refusal.
  it('runs what the send leaves for after it once the dialog has closed, and not while a refusal keeps it open', async () => {
    const closed: boolean[] = []
    const answers = [{ done: false, alert: 'Not now.' }, { done: true, alert: null }]
    const dialog = await asked(plain, async () => ({ ...answers.shift()!, closed: () => void closed.push(dialog.hasAttribute('open')) }))

    for (const seen of [[], [false]]) {
      dialog.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
      await new Promise((resolve) => setTimeout(resolve))
      expect(closed).toEqual(seen)
    }
  })

  // Fails without: the sentence its send tells of, drawn in a live region where the alert comes afterwards.
  it('says between its text and its buttons that its send reads again, with the focus left alone, and then the alert there', async () => {
    let tell: (sentence: string | null) => void = () => {}
    let answer: (outcome: Awaited<ReturnType<AskSend>>) => void = () => {}
    const dialog = await asked(plain, (says) => new Promise((resolve) => ([tell, answer] = [says!, resolve])))
    const parts = () => [...dialog.querySelector('form')!.children].map((part) => `${part.getAttribute('role') ?? part.tagName}: ${part.textContent?.trim()}`)
    const buttons = parts().at(-1)!
    const line = dialog.querySelector('[role="status"]')!
    const focused = document.activeElement
    expect(line.className).toBe('sr-only')

    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    tell('Reading it again…')
    await nextTick()
    expect(parts()).toEqual(['H2: Delete it?', 'P: It runs no more.', 'status: Reading it again…', buttons])
    expect(line.className).toContain('text-muted')
    expect(line.querySelector('svg.plexus-wait')).not.toBeNull()
    expect(document.activeElement).toBe(focused)

    tell(null)
    answer({ done: false, alert: 'It is still there.' })
    await new Promise((resolve) => setTimeout(resolve))
    expect(parts()).toEqual(['H2: Delete it?', 'P: It runs no more.', 'status: ', 'alert: It is still there.', buttons])
  })

  // Fails without: the sentence dropped with the question that is left, and by one opened since.
  it('says nothing of the reading of a question that was left', async () => {
    let tell: (sentence: string | null) => void = () => {}
    const dialog = await asked(plain, (says) => new Promise(() => (tell = says!)))
    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    tell('Reading it again…')
    ask.value!.leave()
    await ask.value!.open(plain, async () => ({ done: true, alert: null }))
    tell('Reading it again…')
    await nextTick()

    expect(dialog.querySelector('[role="status"]')!.textContent).toBe('')
  })

  // Fails without: `leave()`, which closes it also over its send, and the answer that comes after it held from the page and from a question opened since.
  it('is closed by the page that leaves it, also while it sends, and what its answer left to say is dropped', async () => {
    const closed = vi.fn()
    let answer: (outcome: Awaited<ReturnType<AskSend>>) => void = () => {}
    const dialog = await asked(plain, () => new Promise((resolve) => (answer = resolve)))
    dialog.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    ask.value!.leave()
    await nextTick()
    expect([dialog.hasAttribute('open'), ask.value!.isOpen]).toEqual([false, false])

    await ask.value!.open(plain, async () => ({ done: true, alert: null }))
    answer({ done: true, alert: null, closed })
    await new Promise((resolve) => setTimeout(resolve))
    expect([dialog.hasAttribute('open'), done, closed.mock.calls]).toEqual([true, 0, []])
  })
})
