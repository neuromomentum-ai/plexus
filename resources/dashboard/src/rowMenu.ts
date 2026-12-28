import { computed, type ComputedRef, type Ref, shallowRef, watch } from 'vue'
import type { CloseHow } from './graph/menus'

/** The room between a row's "⋯" and the menu under it. */
const MENU_GAP = 4

/** What a row needs to have a menu: its key in the list and what can be done with it. */
export interface MenuRow {
  key: string
  actions: { action: string; act: () => void }[]
}

type Place = { x: number; y: number }

/** Gives the focus to the first that takes it: what the width hides takes none. */
export const focusOne = (of: (HTMLElement | null)[], how?: FocusOptions): boolean =>
  of.some((one) => {
    one?.focus(how)

    return one !== null && document.activeElement === one
  })

/** Gives the focus to the first button of a row, or to its link when it has none. `rows` is the row as it is drawn at each width. */
export const focusRow = (rows: HTMLElement[]): boolean => focusOne(rows.flatMap((row) => [...row.querySelectorAll<HTMLElement>(row.querySelector('button') === null ? 'a' : 'button')]))

/** The bottom right corner of an element in the page, wherever the page is scrolled to. */
function placeOf(element: HTMLElement): Place {
  const { right, bottom } = element.getBoundingClientRect()

  return { x: right + window.scrollX, y: bottom + window.scrollY }
}

/** What can be done with a row, as one string to compare. */
const offers = (row?: MenuRow): string => (row?.actions ?? []).map(({ action }) => action).join()

/** The one open menu of a list's rows, behind the "⋯" of its row. `box` is the list; while `busy` none opens. */
export function useRowMenu<R extends MenuRow>(box: Readonly<Ref<HTMLElement | null>>, rows: ComputedRef<R[]>, busy: () => boolean) {
  /**
   * The open menu: its row and what it offered, its place in the window, the "⋯" that opened it and where that stood.
   */
  const menu = shallowRef<{ key: string; offered: string; at: Place; opener: HTMLElement; stood: Place } | null>(null)
  /** The row of the open menu, while it is listed and something can be done with it. */
  const menuRow = computed(() => rows.value.find((row) => row.key === menu.value?.key && row.actions.length > 0) ?? null)

  /** A press outside keeps the focus it took. Else the menu's "⋯" gets it, or the list when that is gone or hidden. */
  function closeMenu(how: CloseHow): void {
    const was = menu.value
    menu.value = null

    if (was !== null && how !== 'outside') {
      focusOne([was.opener, box.value])
    }
  }

  function toggleMenu(key: string, opener: HTMLElement): void {
    if (menu.value?.opener === opener) {
      closeMenu('escape')
    } else if (!busy()) {
      const { right, bottom } = opener.getBoundingClientRect()
      menu.value = { key, offered: offers(rows.value.find((row) => row.key === key)), at: { x: right, y: bottom + MENU_GAP }, opener, stood: placeOf(opener) }
    }
  }

  /** Closed first, with the focus on its "⋯": the page gives the focus back to what held it when the act began. */
  function choose(action: string): void {
    const chosen = menuRow.value?.actions.find((one) => one.action === action)
    closeMenu('escape')
    chosen?.act()
  }

  /**
   * The menu is placed once: it closes when its row is gone or can do other things, or when its "⋯" has moved, by more
   * than a rounding.
   */
  function checkMenu(): void {
    const is = menu.value

    if (is === null) {
      return
    }

    const { x, y } = placeOf(is.opener)

    if (menuRow.value === null || offers(menuRow.value) !== is.offered || Math.abs(x - is.stood.x) > 1 || Math.abs(y - is.stood.y) > 1) {
      closeMenu('moved')
    }
  }

  watch(rows, checkMenu, { flush: 'post' })

  // The size of the list, and of the page around it: a line or a warning that comes or goes above moves the rows.
  watch(menu, (is, _, onCleanup) => {
    const list = box.value

    if (is === null || list === null || typeof ResizeObserver === 'undefined') {
      return
    }

    const observer = new ResizeObserver(checkMenu)
    observer.observe(list)
    observer.observe(list.parentElement!)
    onCleanup(() => observer.disconnect())
  })

  return { menu, menuRow, toggleMenu, closeMenu, choose }
}
