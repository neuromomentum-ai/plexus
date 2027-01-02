import { computed, nextTick, onBeforeUnmount, ref, type ComputedRef, type Ref } from 'vue'
import { has, removedAt } from './plain'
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
  tools: 'Tools',
  components: 'Components',
  settings: 'Settings',
  unsaved: 'Unsaved edits',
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
 * True when the reader stays where they are: another play of one evaluation, another pair of versions of one flow, or
 * another search of Flows (only the query changes). Nothing scrolls and focus stays where it is.
 */
export function inPlace(to: Place, from: Place): boolean {
  const sameVersions = to.name === 'versions' && from.name === 'versions' && one(to.params.slug) === one(from.params.slug)

  return onlyPlayChanged(to, from) || sameVersions || (to.name === 'flows' && from.name === 'flows')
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

const CONTROLS = ':is(input, textarea, select, button)'

/**
 * The control a fault's link or a new row moves to: the place itself where it is one, else the first inside it that is
 * not shut, else the place. A place that is a shut control takes no focus: what frames it stands for it.
 */
export function controlIn(place: HTMLElement | null): HTMLElement | null {
  if (place === null || place.matches(`${CONTROLS}:not(:disabled)`)) {
    return place
  }

  return place.matches(CONTROLS)
    ? controlIn(place.parentElement)
    : (place.querySelector<HTMLElement>(`${CONTROLS}:not(:disabled)`) ?? place)
}

/** An element, or a component that exposes `focus`. */
type Focusable = { focus: () => void }

/**
 * The first control inside `root` that says it is faulty, or removes a text no field shows, else `fallback`. Those at
 * the places the server refused, by the ids of these, come last, since such a one may be sent again as it is: of them,
 * first a box whose own check fails or a kept text.
 */
export function firstInvalid<Fallback extends Focusable>(
  root: ParentNode | null,
  fallback: Fallback | null,
  refused: readonly string[] = [],
): HTMLElement | Fallback | null {
  const faulty = [...(root?.querySelectorAll<HTMLElement>('[aria-invalid="true"]:not(:disabled), [data-kept-texts] button') ?? [])]
  const places = refused.map((id) => document.getElementById(id))

  return faulty.find((control) => !places.some((place) => place?.contains(control))) ?? faulty.find((control) => control.matches(':invalid, [data-kept-texts] button')) ?? faulty[0] ?? fallback
}

/** Where a save that is held goes: what `firstInvalid` finds. */
export const focusFirstInvalid = (root: ParentNode | null, fallback: Focusable | null, refused?: readonly string[]): void => firstInvalid(root, fallback, refused)?.focus()

/** The arrows, Home and End move between the buttons of a toolbar, round past either end; any other key is the page's. */
export function walkToolbar(toolbar: ParentNode | null, event: KeyboardEvent): void {
  const buttons = [...(toolbar?.querySelectorAll('button') ?? [])]
  const here = buttons.findIndex((button) => button === document.activeElement)
  const to = { ArrowRight: here + 1, ArrowLeft: here - 1, Home: 0, End: buttons.length - 1 }[event.key]

  if (here < 0 || to === undefined) {
    return
  }

  event.preventDefault()
  buttons[(to + buttons.length) % buttons.length]?.focus()
}

/** The box of a text with values, which has no id of its own, by the id of its label. */
export const textBoxOf = (label: string): HTMLElement | null =>
  document.querySelector<HTMLElement>(`[aria-labelledby="${label}"]`)

/** The elements this one is described by, the first of them last. */
const describing = (element: Element | null): HTMLElement[] =>
  (element?.getAttribute('aria-describedby') ?? '')
    .split(' ')
    .reverse()
    .flatMap((id) => document.getElementById(id) ?? [])

/**
 * Brings the control of this place into view with the focus on it: the first at fault inside it, else its first, else
 * the place itself. A text with values is found by its label. What is said of the control is brought into view too;
 * where there is no room for all of it, the control is seen, then its problem, which is named first.
 */
export function showControl(id: string, block: ScrollLogicalPosition = 'nearest'): void {
  const place = document.getElementById(id)
  const control = place === null ? textBoxOf(`${id}-label`) : firstInvalid(place, controlIn(place))

  if (place !== null && control !== null && control.tabIndex < 0) {
    control.setAttribute('tabindex', '-1')
  }

  const said = [...new Set([...describing(place), ...describing(control)])]

  control?.scrollIntoView?.({ block })
  for (const one of said) {
    one.scrollIntoView?.({ block: 'nearest' })
  }
  if (said.length > 0) {
    control?.scrollIntoView?.({ block: 'nearest' })
  }
  control?.focus()
}

/**
 * The id `showControl` finds a row by, in the field at `id`: the row of this number, from 1, or of this name; the
 * field's own where no such row is drawn, or for '', no name.
 */
export function rowPlace(id: string, row: number | string): string {
  const place = document.getElementById(id)
  const boxes = [...(place?.querySelectorAll<HTMLElement>(':scope > fieldset') ?? [])]
  const labels = [...(place?.querySelectorAll('[id$="-label"]') ?? [])]
  const named = (one: Element | null): boolean => row !== '' && one?.textContent?.trim() === row
  const box = typeof row === 'number' ? boxes[row - 1] : boxes.find((one) => named(one.querySelector('legend')))
  const control = box === undefined ? null : firstInvalid(box, controlIn(box))

  return control?.id || labels.find(named)?.id.replace(/-label$/, '') || id
}

/** Focuses what the ref holds once the next tick has drawn it. */
export async function focusDrawn(box: { value: Focusable | null }): Promise<void> {
  await nextTick()
  box.value?.focus()
}

/** Focuses the element of this id once the next tick has drawn it. */
export async function focusDrawnId(id: string): Promise<void> {
  await nextTick()
  document.getElementById(id)?.focus()
}

/** After a refused save: the focus on the first field in `fields` that has a problem, or on `fallback`, the alert, when none has. */
export function focusFirstProblem<Field extends string>(
  fields: readonly Field[],
  problems: Record<Field, string[]>,
  targets: Record<Field, () => Focusable | null | undefined>,
  fallback: Focusable | null | undefined,
): void {
  const first = fields.find((field) => problems[field].length > 0)
  ;(first === undefined ? fallback : targets[first]())?.focus()
}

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

/** The focus has fallen out of the page with the element that held it. */
export const focusFell = (): boolean => document.activeElement === null || document.activeElement === document.body

/** How the browser is asked a media query; undefined where it cannot be asked. */
export const browserMedia = (): typeof window.matchMedia | undefined =>
  typeof window.matchMedia === 'function' ? (query) => window.matchMedia(query) : undefined

/** Whether the browser asks for reduced motion; false where it cannot be asked. */
export function prefersStill(matchMedia: ((query: string) => { matches: boolean }) | undefined): boolean {
  return matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false
}

/** Whether a media query holds, kept current while the component is mounted; false where the browser has no media queries. */
export function useMedia(query: string): Ref<boolean> {
  const list = browserMedia()?.(query) ?? null
  const holds = ref(list?.matches ?? false)
  const follow = (event: MediaQueryListEvent): void => {
    holds.value = event.matches
  }

  list?.addEventListener('change', follow)
  onBeforeUnmount(() => list?.removeEventListener('change', follow))

  return holds
}

/** The canvas of one version of a flow. */
export const canvasPlace = (slug: string, number: number | string): { name: 'canvas'; params: { slug: string; number: string } } => ({ name: 'canvas', params: { slug, number: String(number) } })

/** The list of evaluations, of one flow where a slug is given. */
export const evaluationsPlace = (slug: string): { name: 'evaluations'; query: Record<string, string> } => ({ name: 'evaluations', query: slug === '' ? {} : { flow: slug } })

export const evaluationPlace = (id: number): { name: 'evaluation'; params: { id: string } } => ({ name: 'evaluation', params: { id: String(id) } })

/** A row removed from the list itself, which the page holds: `moved` tells the page, and the focus goes to the button that adds a row (a ref or its id), once it is drawn. */
export async function removeRowInPlace(rows: unknown[], index: number, moved: () => void, addButton: { value: Focusable | null } | string): Promise<void> {
  rows.splice(index, 1)
  moved()
  await (typeof addButton === 'string' ? focusDrawnId(addButton) : focusDrawn(addButton))
}

/** A row removed: the rows without it are given to `edit`, and the focus goes to the button that adds a row. */
export function removeRow<T>(rows: readonly T[], index: number, edit: (rows: T[]) => void, addId: string): void {
  edit(removedAt(rows, index))
  focusAfter(addId)
}

export const typedValue = (event: Event): string => (event.target as HTMLInputElement).value
