import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue'
import { onResize } from '../resized'

/**
 * The section in sight: of the tops at or over the line the lowest on the page, of two level the `focused` one, else the
 * first. Where the page is `ended`, it is the `focused` one if that stands no higher than this, else the last.
 */
export function sectionInSight(tops: readonly number[], line: number, focused = -1, ended = false): number {
  const lower = (top: number, found: number, at: number): boolean => found < 0 || top > tops[found]! || (top === tops[found] && at === focused)
  const passed = Math.max(tops.reduce((found, top, at) => (top <= line && lower(top, found, at) ? at : found), -1), 0)

  if (!ended) {
    return passed
  }

  return focused >= 0 && tops[focused]! >= tops[passed]! ? focused : tops.length - 1
}

/** The place of the section in sight among the sections headed by these ids, followed by the window, the page and the focus. */
export function useSectionInSight(ids: () => readonly string[], line: () => number): Readonly<Ref<number>> {
  const current = ref(0)
  const page = ref<HTMLElement | null>(null)
  const read = (): void => {
    const headings = ids().map((id) => document.getElementById(id))
    const focused = headings.findIndex((heading) => heading?.closest('section')?.contains(document.activeElement))
    const { scrollHeight, clientHeight } = document.documentElement
    // A page that fits its window is ended too, but only the focus moves its mark.
    const ended = window.scrollY + clientHeight >= scrollHeight - 1 && (window.scrollY > 0 || focused > 0)

    current.value = sectionInSight(headings.map((heading) => heading?.getBoundingClientRect().top ?? Infinity), line(), focused, ended)
  }

  onResize(page, read)
  onMounted(() => {
    page.value = document.documentElement
    window.addEventListener('scroll', read, { passive: true })
    window.addEventListener('resize', read, { passive: true })
    document.addEventListener('focusin', read)
  })
  onBeforeUnmount(() => {
    window.removeEventListener('scroll', read)
    window.removeEventListener('resize', read)
    document.removeEventListener('focusin', read)
  })

  return current
}
