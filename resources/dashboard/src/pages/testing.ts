import type { Mock } from 'vitest'
import type { ScheduleEntry } from '../types'
import { words } from '../testing'

export function buttonNamed(root: ParentNode, name: string): HTMLButtonElement {
  const found = [...root.querySelectorAll('button')].find((one) => (one.getAttribute('aria-label') ?? words(one)) === name)

  if (found === undefined) {
    throw new Error(`no button ${name}`)
  }

  return found
}

/** Presses a button as a person does, with the focus on it, and lets the page settle. */
export const pressing =
  (buttonOf: (name: string) => HTMLButtonElement, settled: () => Promise<unknown>) =>
  async (name: string): Promise<void> => {
    const button = buttonOf(name)
    button.focus()
    button.click()
    await settled()
  }

/** Submits the form, the page's own or the open dialog's, and lets the page settle. */
export const submitting =
  (formOf: () => Element, settled: () => Promise<unknown>) =>
  async (): Promise<void> => {
    formOf().dispatchEvent(new Event('submit', { cancelable: true }))
    await settled()
  }

/** The addresses a page has read, in their order. */
export const requestsOf =
  (get: Mock) =>
  (): string[] =>
    get.mock.calls.map(([path]) => path)

/** The line under a history of changes. */
export const foot = (root: ParentNode) => root.querySelector('main > div > p:last-child')?.textContent

/** The time as a page sends it, from the entry the page draws it with. */
export const storedOf =
  (entry: (name: string, change?: Partial<ScheduleEntry>) => ScheduleEntry) =>
  (name: string, change: Partial<ScheduleEntry> = {}) => {
    const { cron, timezone, input, on } = entry(name, change)

    return { name, cron, timezone, input, on }
  }
