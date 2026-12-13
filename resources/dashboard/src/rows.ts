import { count } from './format'

/** The words a row of a list says where the table of the same facts has a column's heading. */
export const ROW = {
  by: 'by',
  endedAt: 'ended at',
  noCost: 'no cost',
  plays: (n: number) => count(n, 'play', 'plays'),
  passed: 'passed',
} as const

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
