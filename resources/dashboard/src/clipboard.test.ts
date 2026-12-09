import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { copyText } from './clipboard'

const SECRET = 'plx_0123456789abcdefghijklmnopqrstuvwxyzABCD'

let element: HTMLElement
let spies: { mock: unknown }[]

function setSecure(value: boolean): void {
  Object.defineProperty(window, 'isSecureContext', { value, configurable: true })
}

function setClipboard(writeText: ((text: string) => Promise<void>) | null): void {
  Object.defineProperty(navigator, 'clipboard', { value: writeText === null ? undefined : { writeText }, configurable: true })
}

function setExec(exec: ((command: string) => boolean) | null): void {
  Object.defineProperty(document, 'execCommand', { value: exec ?? undefined, configurable: true, writable: true })
}

beforeEach(() => {
  element = document.createElement('code')
  element.textContent = SECRET
  document.body.append(element)
  spies = (['log', 'info', 'warn', 'error', 'debug'] as const).map((method) => vi.spyOn(console, method).mockImplementation(() => undefined))
})

afterEach(() => {
  element.remove()
  window.getSelection()?.removeAllRanges()
  // None of the console's methods was called in any test: a token is never printed.
  for (const spy of spies) {
    expect(spy).not.toHaveBeenCalled()
  }
  vi.restoreAllMocks()
})

describe('copyText', () => {
  it('gives the text to the clipboard in a secure context, and says it is copied', async () => {
    setSecure(true)
    const writeText = vi.fn(() => Promise.resolve())
    setClipboard(writeText)

    await expect(copyText(SECRET, element)).resolves.toBe(true)
    expect(writeText).toHaveBeenCalledWith(SECRET)
  })

  it('falls back to the selection and the copy command when the clipboard refuses', async () => {
    setSecure(true)
    setClipboard(() => Promise.reject(new Error('denied')))
    let selected = ''
    setExec(() => {
      selected = window.getSelection()?.toString() ?? ''

      return true
    })

    await expect(copyText(SECRET, element)).resolves.toBe(true)
    expect(selected).toBe(SECRET)
    expect(window.getSelection()?.rangeCount).toBe(0)
  })

  it('selects the element and copies by the command where there is no clipboard, the selection cleared after', async () => {
    setSecure(false)
    setClipboard(null)
    const exec = vi.fn((command: string) => command === 'copy' && (window.getSelection()?.toString() ?? '') === SECRET)
    setExec(exec)

    await expect(copyText(SECRET, element)).resolves.toBe(true)
    expect(exec).toHaveBeenCalledWith('copy')
    expect(window.getSelection()?.rangeCount).toBe(0)
  })

  it("answers the command's own result", async () => {
    setSecure(false)
    setClipboard(null)
    setExec(() => false)

    await expect(copyText(SECRET, element)).resolves.toBe(false)
    expect(window.getSelection()?.rangeCount).toBe(0)
  })

  it('is false, with the selection cleared, when the command throws', async () => {
    setSecure(false)
    setClipboard(null)
    setExec(() => {
      throw new Error('no')
    })

    await expect(copyText(SECRET, element)).resolves.toBe(false)
    expect(window.getSelection()?.rangeCount).toBe(0)
  })

  it('is false with no element to select and no clipboard', async () => {
    setSecure(false)
    setClipboard(null)
    setExec(() => true)

    await expect(copyText(SECRET, null)).resolves.toBe(false)
  })
})
