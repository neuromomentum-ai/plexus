import { computed, nextTick, type ComputedRef } from 'vue'
import { has } from './plain'
/** What a change of page does besides showing it: its title, where it scrolls to, and where focus goes. */

interface Place {
  name?: string | symbol | null
  params: Record<string, string | string[] | undefined>
}

const PAGES: Record<string, string> = {
  flows: 'Flows',
  versions: 'Versions',
  runs: 'Runs',
  schedules: 'Schedules',
  triggers: 'Triggers',
  evaluations: 'Evaluations',
  skills: 'Skills',
  knowledge: 'Knowledge',
  components: 'Components',
  settings: 'Settings',
  'settings-history': 'Changes of the settings',
  // A conversation's page, titled by its thread and flow once it has read them.
  conversation: 'A conversation',
}

const one = (value: string | string[] | undefined) => (Array.isArray(value) ? value.join('/') : (value ?? ''))

/** The pages of a flow's own, titled by its slug until the page has read the flow's name, and then by that name. */
const OF_FLOW = {
  fences: (name: string) => `The fences of ${name}`,
  'settings-changes': (name: string) => `Changes of the settings of ${name}`,
  cases: (name: string) => `The cases of ${name}`,
  'case-set': (name: string) => `Runs, groups and judge of ${name}'s cases`,
  'case-changes': (name: string) => `Changes of the cases of ${name}`,
  conversations: (name: string) => `The conversations of ${name}`,
}

/** The title of a flow's own page, by the flow's name, as its heading says it: the page sets it once it has read the flow. */
export function flowPageTitle(page: keyof typeof OF_FLOW, name: string): string {
  return `${OF_FLOW[page](name)} · Plexus`
}

export function pageTitle(route: Place): string {
  const name = typeof route.name === 'string' ? route.name : ''

  if (has(OF_FLOW, name)) {
    return flowPageTitle(name as keyof typeof OF_FLOW, one(route.params.slug))
  }

  const page =
    name === 'run'
      ? `Run ${one(route.params.id)}`
      : name === 'canvas'
        ? `Version ${one(route.params.number)}`
        : name === 'case'
          ? `The case ${one(route.params.id)}`
          : name === 'case-new'
            ? 'A new case'
            : name === 'evaluation' || name === 'play'
              ? `Evaluation ${one(route.params.id)}`
              : name === 'skill' || name === 'knowledge-base'
                ? one(route.params.name)
                : name === 'skill-new'
                  ? 'New skill'
                  : name === 'skill-edit' || name === 'knowledge-edit'
                    ? `Edit ${one(route.params.name)}`
                    : name === 'knowledge-new'
                      ? 'New knowledge base'
                      : name === 'knowledge-document-new'
                        ? 'New document'
                        : name === 'knowledge-document-edit'
                          ? 'Edit a document'
                          : (PAGES[name] ?? 'Not found')

  return `${page} · Plexus`
}

/** The pages under a section that do not stand under its address: a conversation is a page of a flow's. */
const UNDER: Record<string, string[]> = { '/flows': ['/conversations/'] }

/**
 * How a section of the head is marked on a page: as the current page on its own page, as the current place on every
 * page under it (a run, a skill, a version's canvas, a flow's conversation), and not at all elsewhere.
 */
export function markOf(path: string, section: string): 'page' | 'true' | undefined {
  if (path === section) {
    return 'page'
  }

  return path.startsWith(`${section}/`) || (UNDER[section] ?? []).some((prefix) => path.startsWith(prefix)) ? 'true' : undefined
}

/**
 * How much of the window a page's frame takes: the whole of it when its route's meta asks (`frame: 'full'`, the
 * canvas), else the bounded frame every other page shares.
 */
export function frameOf(meta: Record<PropertyKey, unknown>): 'full' | 'bounded' {
  return meta.frame === 'full' ? 'full' : 'bounded'
}

const EVALUATION = ['evaluation', 'play']

/** True when the reader chose another play of the same evaluation: the page stays where it is. */
export function onlyPlayChanged(to: Place, from: Place): boolean {
  return (
    typeof to.name === 'string' &&
    typeof from.name === 'string' &&
    EVALUATION.includes(to.name) &&
    EVALUATION.includes(from.name) &&
    one(to.params.id) === one(from.params.id)
  )
}

/**
 * True when the reader stays where they are: another play of the same evaluation, or another pair of versions compared
 * on the versions page of the same flow (only its query changes). Nothing scrolls and focus stays where it is.
 */
export function inPlace(to: Place, from: Place): boolean {
  return onlyPlayChanged(to, from) || (to.name === 'versions' && from.name === 'versions' && one(to.params.slug) === one(from.params.slug))
}

/** The saved position on back and forward; none when the reader stays in place; else the top. */
export function scrollFor<T>(to: Place, from: Place, saved: T | null): T | { top: number } | false {
  if (saved !== null) {
    return saved
  }

  return inPlace(to, from) ? false : { top: 0 }
}

/**
 * What the reader is asked on leaving a version with unsaved edits; null when nothing is asked: nothing is edited, or the
 * page itself goes on (to the version it has just saved).
 */
export function leaveQuestion(leaving: { edited: boolean; own: boolean; number: number }): string | null {
  return leaving.edited && !leaving.own ? `Leave without saving? Your edits to version ${leaving.number} are not stored.` : null
}

let waiting: { observer: MutationObserver; done: () => void } | null = null

/**
 * Moves focus to the page's heading, now or as soon as it appears, so a reader of a screen starts at the new page.
 * It is a target for focus only, out of the tab order. A later call gives up on an earlier one. By default the root is the
 * page's `main`; a null root (a page with no `main`) resolves at once and leaves a waiting call as it is.
 */
export function focusHeading(root: (ParentNode & Node) | null = document.querySelector('main')): Promise<void> {
  if (root === null) {
    return Promise.resolve()
  }

  if (waiting !== null) {
    waiting.observer.disconnect()
    waiting.done()
    waiting = null
  }

  const focus = (): boolean => {
    const heading = root.querySelector('h1')

    if (!(heading instanceof HTMLElement)) {
      return false
    }

    heading.setAttribute('tabindex', '-1')
    heading.focus({ preventScroll: true })

    return true
  }

  if (focus()) {
    return Promise.resolve()
  }

  return new Promise((resolve) => {
    const observer = new MutationObserver(() => {
      if (focus()) {
        observer.disconnect()
        waiting = null
        resolve()
      }
    })

    waiting = { observer, done: resolve }
    observer.observe(root, { childList: true, subtree: true })
  })
}

/** Moves focus to the element with this id once the next tick has drawn it; nothing moves when no element has it. */
export function focusAfter(id: string): void {
  void nextTick(() => document.getElementById(id)?.focus())
}

/** The control a fault's link or a new row moves to: the place itself where it is one, else the first control inside it. */
export const controlIn = (place: HTMLElement | null): HTMLElement | null =>
  place === null || place.matches('input, textarea, select, button') ? place : (place.querySelector<HTMLElement>('input, textarea, select, button') ?? place)

/** An element, or a component that exposes `focus`. */
type Focusable = { focus: () => void }

/** The first control inside `root` that says it is faulty, else `fallback`. */
export const firstInvalid = (root: ParentNode | null, fallback: Focusable | null): Focusable | null => root?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? fallback

/** Where a save that is held goes: the first faulty control inside `root`, else `fallback`. */
export const focusFirstInvalid = (root: ParentNode | null, fallback: Focusable | null): void => firstInvalid(root, fallback)?.focus()

/** Like focusAfter, but to the first control inside the element with this id, or to the element itself when it holds none. */
export function focusControlAfter(id: string): void {
  void nextTick(() => controlIn(document.getElementById(id))?.focus())
}

/**
 * After a stale save on a form page: reads the page again, then lets `after` say what the refusal becomes (nothing once the
 * data changed), and focuses the heading when it did. A read that changed nothing keeps the refusal and focus.
 */
export async function readAgainAfterStale<Outcome>(
  data: { value: unknown },
  reload: (quiet: boolean) => Promise<unknown>,
  outcome: { value: Outcome | null },
  after: (outcome: Outcome, read: boolean) => Outcome | null,
): Promise<void> {
  const before = data.value
  await reload(true)
  const read = data.value !== before

  if (outcome.value !== null) {
    outcome.value = after(outcome.value, read)
  }

  if (read) {
    await focusHeading()
  }
}

/** The router location of a page of a list: the first names no page, a later one does, and the list's filters stay. */
export function pageTo(
  name: string,
  params: Record<string, string> | undefined,
  page: number,
  filters: Record<string, string> = {},
): { name: string; params?: Record<string, string>; query: Record<string, string> } {
  return { name, ...(params === undefined ? {} : { params }), query: page > 1 ? { ...filters, page: String(page) } : filters }
}

/** The pages before and after the one shown, none at the ends; the one before never lies past the last page, whatever address was typed. */
export function pagesAround<Place>(
  data: { value: { page: number; pages: number } | null | undefined },
  to: (page: number) => Place,
): { previous: ComputedRef<Place | null>; next: ComputedRef<Place | null> } {
  return {
    previous: computed(() => (data.value && data.value.page > 1 ? to(Math.min(data.value.page - 1, data.value.pages)) : null)),
    next: computed(() => (data.value && data.value.page < data.value.pages ? to(data.value.page + 1) : null)),
  }
}
