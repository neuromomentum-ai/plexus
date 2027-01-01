import { afterEach, vi } from 'vitest'
import { createApp, defineComponent, h, nextTick, resolveComponent, type App, type Component } from 'vue'
import type { Router } from 'vue-router'
import { config, resetConfig } from './config'
import type { Gate } from './types'

// jsdom may lack the dialog's methods: a closing is heard as the browser says it, by a `close` event, and only of a dialog
// that is open.
HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
  this.setAttribute('open', '')
}
HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
  if (this.hasAttribute('open')) {
    this.removeAttribute('open')
    this.dispatchEvent(new Event('close'))
  }
}

/** Writes the config block a host puts into the page, with the dashboard's path and the key of whose page it is, if any. */
export function configuredAt(path = '/plexus', person: string | null = null, back?: { url: string; label: string }): void {
  resetConfig()
  document.body.innerHTML = `<script type="application/json" id="plexus-config">${JSON.stringify({ path, person, back })}</script>`
  // Read at once: a mount may take the block's place in the body.
  config()
}

/** A stub of the browser's observer of sizes, which tells of an element as it is watched, as a browser does; the function given back tells of every one watched that it changed. */
export function stubResizes(): () => void {
  const watched = new Set<() => void>()
  vi.stubGlobal(
    'ResizeObserver',
    class {
      constructor(private told: () => void) {}
      observe = () => {
        watched.add(this.told)
        queueMicrotask(this.told)
      }
      disconnect = () => watched.delete(this.told)
    },
  )

  return () => watched.forEach((told) => told())
}

export const settle = async (): Promise<void> => {
  await nextTick()
  await nextTick()
}

/** Lets timers and promises run, a tick after each, for what a mount reads and draws in turns. */
export const settleTimers = async (rounds = 8): Promise<void> => {
  for (let at = 0; at < rounds; at++) {
    await new Promise((resolve) => setTimeout(resolve, 0))
    await nextTick()
  }
}

export const settleSlowly = (): Promise<unknown> => new Promise((resolve) => setTimeout(resolve, 20))

export const buttons = (root: ParentNode, name: string): HTMLButtonElement[] =>
  [...root.querySelectorAll('button')].filter((one) => one.textContent?.trim() === name || one.getAttribute('aria-label') === name)

export const button = (root: ParentNode, name: string): HTMLButtonElement => buttons(root, name)[0]!

export const choose = async (select: HTMLElement, value: string): Promise<void> => {
  ;(select as HTMLSelectElement).value = value
  select.dispatchEvent(new Event('change'))
  await settle()
}

export const type = async (box: HTMLElement, text: string): Promise<void> => {
  ;(box as HTMLInputElement).value = text
  box.dispatchEvent(new Event('input'))
  await settle()
}

/** Types `12a` in a number box, which a browser reads as no number: its text is then empty. */
export const typeNoNumber = (box: HTMLInputElement): Promise<void> => type(Object.defineProperty(box, 'validity', { configurable: true, value: { badInput: true } }), '')

export const press = async (root: ParentNode, name: string): Promise<void> => {
  button(root, name).click()
  await settle()
}

export function setVisible(state: 'visible' | 'hidden'): void {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state })
  document.dispatchEvent(new Event('visibilitychange'))
}

export const invalidSentences = (root: ParentNode): (string | undefined)[] =>
  [...root.querySelectorAll('[aria-invalid="true"]')].map((control) => document.getElementById(control.getAttribute('aria-describedby') ?? '')?.textContent?.trim())

export const duplicateIds = (root: ParentNode): string[] => {
  const ids = [...root.querySelectorAll('[id]')].map((element) => element.id)

  return ids.filter((id, at) => ids.indexOf(id) !== at)
}

export const boxes = (root: ParentNode): HTMLInputElement[] => [...root.querySelectorAll('input')]

/** The controls of every label that says this, its spaces collapsed. */
export const labelled = <T extends HTMLElement = HTMLInputElement>(root: ParentNode, label: string): T[] =>
  [...root.querySelectorAll('label')]
    .filter((one) => (one.textContent ?? '').replace(/\s+/g, ' ').trim() === label)
    .map((one) => (root.querySelector<T>(`[id="${one.htmlFor}"]`) ?? document.getElementById(one.htmlFor)) as T)

export const control = <T extends HTMLElement = HTMLInputElement & HTMLSelectElement>(root: ParentNode, label: string): T => {
  const found = labelled<T>(root, label)[0]

  if (found === undefined) {
    throw new Error(`No control is labelled "${label}".`)
  }

  return found
}

/** The control of a field named by the code its label shows. */
export const controlNamed = (root: ParentNode, name: string): HTMLElement => {
  const label = [...root.querySelectorAll('label, span')].find((one) => one.querySelector('code')?.textContent === name)

  if (label === undefined) {
    throw new Error(`No label shows the code "${name}".`)
  }

  const found = root.querySelector<HTMLElement>(`[id="${label.getAttribute('for') ?? label.id.replace(/--label$/, '')}"]`)

  if (found === null) {
    throw new Error(`The label of "${name}" has no control.`)
  }

  return found
}

export const words = (of: Element | null | undefined): string => (of?.textContent ?? '').replace(/\s+/g, ' ').trim()

/** The text of each list item, its spaces collapsed. */
export const linesOf = (element: HTMLElement): string[] => [...element.querySelectorAll('li')].map((line) => line.textContent!.replace(/\s+/g, ' ').trim())

export const choicesOf = (select: HTMLElement): string[] =>
  [...(select as HTMLSelectElement).options].map((option) => [option.parentElement instanceof HTMLOptGroupElement ? option.parentElement.label : null, option.textContent?.trim()].filter((part) => part !== null).join(': '))

export const describedLines = (root: ParentNode, control: Element): string[] =>
  (control.getAttribute('aria-describedby') ?? '')
    .split(' ')
    .map((id) => root.querySelector(`[id="${id}"]`)?.textContent ?? '')

export const describing = (root: ParentNode, control: Element): string => describedLines(root, control).join(' ')

export const flush = (): Promise<unknown> => new Promise((resolve) => setTimeout(resolve, 0))

export const gate = (over: Partial<Gate> = {}): Gate => ({ passed: false, errors: 0, failed: 0, groups: [], ...over })

/** The answers that say nothing of what came of a write: none, and each fault of the server or of a proxy, with and without a message. */
export const NO_ANSWERS: readonly (readonly [number, unknown])[] = [
  [0, null],
  [500, null],
  [500, { message: 'Server Error' }],
  [502, '<html>Bad gateway</html>'],
  [503, { message: 'Service Unavailable' }],
  [504, null],
]
export const DELETE_UNANSWERED = 'No answer came: it may have been deleted. Press again to make sure.'
export const TRIGGER_QUEUE = 'The trigger cannot start a run on this host: its queue would play the run inside the request that raised the event.'
export const NO_TRIGGER_QUEUE = 'No trigger can start a run on this host: its queue would play the run inside the process that asked for it.'
export const TIMES_QUEUE = 'The times cannot run on this host: its queue would play a run inside the scheduler.'
export const STALE_TRIGGER = 'The trigger had been changed since the page read it. It is read again as it is now: nothing was changed.'
export const TRIGGER_UNANSWERED = 'No answer came: the trigger may have been set. This page reads it again.'
export const TRIGGER_READ_AGAIN = 'No answer came. Reading the trigger again…'
export const TRIGGER_UNSHOWN = 'No answer came, and the trigger read again does not show the change. Try it again.'
export const TRIGGER_UNREAD = 'No answer came: the trigger may have been set. Reload the page to see it.'
export const TIMES_READ_AGAIN = 'No answer came. Reading the times again…'
export const TIMES_UNSHOWN = 'No answer came, and the times read again do not show the change. Try it again.'
export const TIMES_UNREAD = 'No answer came: the times may have been changed. Reload the page to see them.'
export const TRIGGER_WAS_ON = "This version's trigger was turned on before: it starts runs as soon as the version is active."
export const SCHEDULE_NEVER_RAN = 'Nothing asks for these runs: php artisan plexus:schedule has not run on this host yet.'
export const MISFIT_WARNING = "Version 4, which runs now, does not take this: order is required. This time's runs are refused until version 5 is activated."
export const NO_FALLBACK = 'the withhold guard needs the option fallback'

/** A RouterLink for a mount without a router: a link to its `to`. */
export const LinkStub = defineComponent({ props: { to: { type: String, required: true } }, setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default?.()) })

/** A RouterLink for a mount without a router, where the test looks at where it leads: an anchor whose address is its `to`, one that is no path as JSON. */
export const PlaceStub = defineComponent({
  props: { to: { type: [String, Object], required: true } },
  setup: (props, { slots }) => () => h('a', { href: typeof props.to === 'string' ? props.to : JSON.stringify(props.to) }, slots.default?.()),
})

/** A RouterLink for a mount without a router: an anchor with no address, holding what the link holds. */
export const AnchorStub = defineComponent({ setup: (_, { slots }) => () => h('a', slots.default?.()) })

/** A RouterLink for a mount without a router, where the test looks at no link: it draws nothing. */
export const NoLinkStub = defineComponent({ render: () => null })

export type MountOptions = {
  tag?: 'div' | 'main'
  /** `append` adds the root to the body, `replace` makes it the body's only child, `false` leaves it out of the document. */
  attach?: 'append' | 'replace' | false
  /** Runs with the app before it is mounted, to install a router or a component. */
  before?: (app: App) => unknown
}

/** Registers the clean-up after each test and returns the function that mounts a component in a fresh root; `unmount` ends the app the last mount made. */
export function mountsApps(): { mount: (component: Component, options?: MountOptions) => { root: HTMLElement; app: App }; unmount: () => void } {
  let current: App | null = null

  const unmount = (): void => {
    current?.unmount()
    current = null
  }

  afterEach(() => {
    unmount()
    document.body.innerHTML = ''
  })

  const mount = (component: Component, { tag = 'div', attach = 'append', before }: MountOptions = {}): { root: HTMLElement; app: App } => {
    const root = document.createElement(tag)

    if (attach === 'append') {
      document.body.append(root)
    } else if (attach === 'replace') {
      document.body.replaceChildren(root)
    }

    const app = createApp(component)
    current = app
    before?.(app)
    app.mount(root)

    return { root, app }
  }

  return { mount, unmount }
}

/** Opens an address of the dashboard's own router in a `main`, as the frame draws a page, and waits for what it reads. */
export async function openPage(mount: ReturnType<typeof mountsApps>['mount'], router: Router, address: string): Promise<HTMLElement> {
  await router.push(address)
  const { root } = mount({ render: () => h(resolveComponent('RouterView')) }, { tag: 'main', before: (app) => app.use(router) })
  await settleTimers()

  return root
}

/** The HTML an element draws, without Vue's comments and with each tag that follows another on a line of its own. */
export const drawnHtml = (element: Element): string => {
  const copy = element.cloneNode(true) as Element
  const comments = document.createTreeWalker(copy, NodeFilter.SHOW_COMMENT)
  const found: Node[] = []

  while (comments.nextNode()) {
    found.push(comments.currentNode)
  }

  found.forEach((comment) => comment.parentNode!.removeChild(comment))

  return copy.innerHTML.replaceAll('><', '>\n<')
}
