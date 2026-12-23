import { count } from './format'
import type { FlowSummary } from './types'

/** The words a row of a list says where the table of the same facts has a column's heading. */
export const ROW = {
  by: 'by',
  endedAt: 'ended at',
  noCost: 'no cost',
  plays: (n: number) => count(n, 'play'),
  passed: 'passed',
} as const

/** The flows a list's filter offers; a slug that the address names and the list lacks stays selectable, so the form never lies. */
export function flowChoices(flows: Pick<FlowSummary, 'slug' | 'name'>[], chosen: string): { slug: string; name: string }[] {
  const options = flows.map((one) => ({ slug: one.slug, name: one.name }))

  return chosen !== '' && !options.some((one) => one.slug === chosen) ? [...options, { slug: chosen, name: chosen }] : options
}

/**
 * Bound to the box of a list drawn both as a table and as rows: where the width hides the drawing that held the focus, and
 * nothing else takes it, the box does. The box is no tab stop.
 */
export const keepsFocus = {
  tabindex: -1,
  class: 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink',
  onFocusout: ({ target, currentTarget }: FocusEvent): void => {
    const box = currentTarget as HTMLElement

    if ((target as Element).getClientRects().length > 0) {
      return
    }

    // A frame later: focused at once, the box would not be where Safari's next Tab goes on from.
    requestAnimationFrame(() => {
      if (document.activeElement === document.body) {
        box.focus({ preventScroll: true })
      }
    })
  },
}
